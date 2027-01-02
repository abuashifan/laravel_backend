<?php

namespace App\Modules\Purchase\Services;

use App\Modules\Accounting\Support\SubsidiaryLines;
use App\Modules\Inventory\Services\InventoryPurchaseIntegrationService;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\Contact;
use App\Modules\MasterData\Models\Product;
use App\Modules\Purchase\Models\GoodsReceipt;
use App\Modules\Purchase\Models\GoodsReceiptLine;
use App\Modules\Purchase\Models\PurchaseOrder;
use App\Modules\Purchase\Models\PurchaseOrderLine;
use App\Modules\Purchase\Models\PurchaseReturn;
use App\Modules\Purchase\Models\VendorBill;
use App\Modules\Purchase\Models\VendorBillLine;
use App\Modules\Purchase\Models\VendorDeposit;
use App\Modules\Purchase\Models\VendorDepositAllocation;
use App\Modules\Purchase\Models\VendorPayment;
use App\Modules\Purchase\Models\VendorPaymentLine;
use App\Modules\Purchase\Services\Concerns\HandlesPurchaseDocuments;
use App\Modules\Settings\Services\TaxService;
use App\Shared\Api\AppliesListQuery;
use App\Shared\Audit\AuditLogService;
use App\Shared\DocumentNumbering\DocumentNumberService;
use App\Shared\DocumentNumbering\DocumentType;
use App\Shared\Exceptions\ApiException;
use App\Shared\SourceDocument\OrderMovementGuard;
use App\Shared\SourceDocument\SourceLineLinks;
use App\Shared\Tenant\TenantContext;
use App\Shared\TransactionLifecycle\DocumentLock;
use App\Shared\TransactionLifecycle\PaymentTermDueDateService;
use App\Shared\TransactionLifecycle\TracksDocumentHistory;
use App\Shared\TransactionLifecycle\TransactionDateGuardService;
use App\Shared\TransactionLifecycle\TransactionDependents;
use App\Shared\TransactionLifecycle\TransactionModule;
use App\Shared\TransactionLifecycle\TransactionPolicyService;
use App\Shared\TransactionLifecycle\TransactionVoidEffectService;
use App\Shared\Validation\BusinessReferenceValidator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class VendorBillService
{
    use AppliesListQuery;
    use HandlesPurchaseDocuments;
    use TracksDocumentHistory;

    /** `notes` ikut dicari (AP), simetris dengan SalesInvoiceService; `internal_notes` tidak. */
    protected array $listSearchable = ['bill_number', 'vendor_invoice_number', 'notes'];

    protected array $listSearchableRelations = ['vendor' => ['name', 'contact_code']];

    protected string $listDateColumn = 'bill_date';

    protected string $listStatusColumn = 'status';

    protected string $listAmountColumn = 'grand_total';

    protected array $listDefaultSort = ['bill_date' => 'desc', 'id' => 'desc'];

    protected array $listSortable = ['bill_number', 'bill_date', 'due_date', 'status', 'created_at'];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DocumentNumberService $documentNumberService,
        private readonly PurchaseCalculationService $calculationService,
        private readonly PaymentTermDueDateService $paymentTermDueDateService,
        private readonly TransactionDateGuardService $dateGuardService,
        private readonly VendorDepositService $depositService,
        private readonly InventoryPurchaseIntegrationService $inventoryIntegration,
        private readonly PurchaseAccountResolverService $accountResolver,
        private readonly TransactionVoidEffectService $voidEffectService,
        private readonly ?AuditLogService $auditLogService = null,
    ) {}

    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator|Collection<int,VendorBill>
     */
    public function list(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = VendorBill::query()->where('from_journal', false)->with('vendor', 'paymentTerm');

        if (! empty($filters['vendor_id'])) {
            $query->where('vendor_id', (int) $filters['vendor_id']);
        }

        return $this->applyListQuery($query, $filters);
    }

    public function find(int $id): VendorBill
    {
        return $this->withAvailableDepositSummary(VendorBill::query()->with('lines.product', 'lines.fixedAssetCategory', 'vendor', 'paymentTerm', 'purchaseOrder', 'goodsReceipt')->findOrFail($id));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{suppress_auto_post?: bool}  $options
     */
    public function create(array $data, array $options = []): VendorBill
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }
        $this->ensureVendorExists((int) $data['vendor_id']);
        app(BusinessReferenceValidator::class)->paymentTerm(isset($data['payment_term_id']) ? (int) $data['payment_term_id'] : null);
        $data = $this->paymentTermDueDateService->apply($data, 'bill_date', (int) $data['vendor_id']);
        OrderMovementGuard::assertCanBillFromOrder(OrderMovementGuard::PURCHASE, $data);

        return DB::connection('tenant')->transaction(function () use ($company, $data, $options) {
            $data = $this->withUniqueVendorInvoiceNumber($data, (int) $data['vendor_id'], null);
            $lines = $this->normalizePurchaseLines((array) $data['lines'], fn (array $line): array => [
                'purchase_order_line_id' => $line['purchase_order_line_id'] ?? null,
                'goods_receipt_line_id' => $line['goods_receipt_line_id'] ?? null,
                // Kolom khusus vendor_bill_lines (fitur fixed-asset). Hanya ditambahkan di sini,
                // bukan di normalizePurchaseLines bersama, agar tidak bocor ke tabel line lain
                // (PO/PR/GR) yang tak punya kolom ini.
                'line_classification' => $line['line_classification'] ?? null,
                'fixed_asset_category_id' => $line['fixed_asset_category_id'] ?? null,
                'capitalized_amount' => $line['capitalized_amount'] ?? 0,
            ]);
            $this->validateFixedAssetLines($lines);
            $lines = $this->withDraftPurchaseExpenseSnapshots($lines);
            $lines = app(TaxService::class)->applyToPurchaseLines($lines, (bool) ($data['is_taxable'] ?? false), $data['bill_date']);
            $totals = $this->calculationService->calculateDocument($lines, $data);
            $headerTotals = $totals;
            unset($headerTotals['lines']);
            $appliedDeposit = min((float) ($data['applied_vendor_deposit_amount'] ?? 0), (float) $headerTotals['grand_total']);

            $bill = VendorBill::query()->create(array_merge($this->guardedPurchaseHeader($data), $headerTotals, [
                'bill_number' => trim((string) ($data['bill_number'] ?? '')) !== ''
                    ? trim((string) $data['bill_number'])
                    : $this->documentNumberService->generate($company, DocumentType::VENDOR_BILL, (string) $data['bill_date']),
                'status' => 'draft',
                'applied_vendor_deposit_amount' => $appliedDeposit,
                'paid_amount' => 0,
                'balance_due' => (float) $headerTotals['grand_total'],
                'created_by' => auth()->id(),
                'updated_by' => auth()->id(),
            ]));
            $bill->lines()->createMany($totals['lines']);
            $bill = $bill->refresh()->load('lines', 'vendor', 'paymentTerm');
            $this->auditPurchase($this->auditLogService, 'vendor_bill.created', $bill, 'bill_number');
            // Fase 4 rencana impor data: importer selalu menghasilkan draft.
            if ($this->shouldAutoPostOnCreateAccountingWorkflow() && ! ($options['suppress_auto_post'] ?? false)) {
                return $this->post($bill);
            }

            return $this->withAvailableDepositSummary($bill);
        });
    }

    /**
     * Edit tagihan menurut mode lock/open (`TransactionPolicyService`).
     *
     * Draft diedit langsung. Di mode open, tagihan approved kembali ke draft;
     * yang sudah posted dibatalkan dulu efeknya (jurnal lama di-void sebagai
     * jejak audit, stok & alokasi deposit dari PO dikembalikan), lalu diedit
     * dan diposting ulang dengan nomor yang sama.
     */
    public function update(VendorBill $bill, array $data): VendorBill
    {
        SubsidiaryLines::assertOwnDocument($bill);

        return DocumentLock::run($bill, function () use ($bill, $data): VendorBill {
            return $this->withDocumentHistory($bill, fn (): VendorBill => $this->applyUpdate($bill, $data));
        });
    }

    private function applyUpdate(VendorBill $bill, array $data): VendorBill
    {
        // Nomor kosong berarti tidak diubah; nomor lama dipertahankan.
        if (trim((string) ($data['bill_number'] ?? '')) === '') {
            unset($data['bill_number']);
        }

        $this->changePolicy()->assertDocumentChange(
            TransactionPolicyService::CHANGE_EDIT,
            TransactionModule::PURCHASE,
            (string) $bill->status,
            $this->dependents($bill),
            $bill->bill_date?->toDateString(),
            TransactionPolicyService::UNPOSTED_STATUSES,
        );

        if ($bill->status === 'draft') {
            return $this->updateDraft($bill, $data);
        }

        return DB::connection('tenant')->transaction(function () use ($bill, $data) {
            $wasPosted = $bill->status !== 'approved';
            $this->reopenToDraft($bill, 'Diedit setelah '.($wasPosted ? 'posting' : 'approve').' (revisi '.((int) $bill->revision_no + 1).')');
            $bill = $this->updateDraft($bill->refresh(), $data);

            // Dimuat ulang: hasil updateDraft membawa atribut tampilan
            // (ringkasan deposit) yang bukan kolom dan akan ikut tersimpan.
            return $wasPosted ? $this->repost(VendorBill::query()->findOrFail($bill->id)) : $bill;
        });
    }

    /**
     * Hapus tagihan. Draft/approved belum berefek, jadi dihapus permanen; yang
     * sudah posted di-void lewat jalur void biasa lalu ditandai terhapus.
     */
    public function delete(VendorBill $bill, ?string $reason = null): void
    {
        SubsidiaryLines::assertOwnDocument($bill);

        DocumentLock::run($bill, function () use ($bill, $reason): void {
            $this->changePolicy()->assertDocumentChange(
                TransactionPolicyService::CHANGE_DELETE,
                TransactionModule::PURCHASE,
                (string) $bill->status,
                $this->dependents($bill),
                $bill->bill_date?->toDateString(),
                TransactionPolicyService::UNPOSTED_STATUSES,
            );

            $reason = trim((string) $reason);

            if (in_array($bill->status, ['draft', 'approved'], true)) {
                $this->auditPurchase($this->auditLogService, 'vendor_bill.deleted', $bill, 'bill_number', ['reason' => $reason, 'permanent' => true]);
                $bill->lines()->delete();
                $bill->forceDelete();

                return;
            }

            $voided = $this->void($bill, $reason !== '' ? $reason : 'Dihapus');
            $voided->deleted_by = auth()->id();
            $voided->delete_reason = $reason !== '' ? $reason : null;
            $voided->save();
            $voided->delete();
            $this->auditPurchase($this->auditLogService, 'vendor_bill.deleted', $voided, 'bill_number', ['reason' => $reason, 'permanent' => false]);
        });
    }

    /**
     * Transaksi lain yang masih bergantung pada tagihan ini.
     *
     * Deposit dari PO yang sama yang dialokasikan otomatis saat posting adalah
     * efek tagihan sendiri (ikut dibatalkan & dibuat ulang). Alokasi dari
     * deposit lain, atau yang melebihi jumlah deposit yang diterapkan
     * tagihan, berarti ada alokasi manual -- itu transaksi lain.
     *
     * @return list<string>
     */
    public function dependents(VendorBill $bill): array
    {
        $deps = app(TransactionDependents::class);

        $paymentIds = VendorPaymentLine::query()->where('vendor_bill_id', $bill->id)->pluck('vendor_payment_id')
            ->merge(VendorPayment::query()->where('vendor_bill_id', $bill->id)->pluck('id'))
            ->unique()->all();
        $payments = VendorPayment::query()->whereIn('id', $paymentIds)->where('status', '!=', 'void')->pluck('payment_number');
        $returns = PurchaseReturn::query()->where('vendor_bill_id', $bill->id)->where('status', '!=', 'void')->pluck('return_number');

        $allocations = VendorDepositAllocation::query()->where('vendor_bill_id', $bill->id)->where('status', 'posted')->get();
        $deposits = VendorDeposit::query()->whereIn('id', $allocations->pluck('vendor_deposit_id'))->get()->keyBy('id');
        $isOwn = fn (VendorDepositAllocation $a): bool => $bill->purchase_order_id
            && (int) ($deposits->get($a->vendor_deposit_id)?->purchase_order_id) === (int) $bill->purchase_order_id;
        $ownTotal = (float) $allocations->filter($isOwn)->sum('allocated_amount');
        $manual = $ownTotal - (float) $bill->applied_vendor_deposit_amount > 0.01
            ? $allocations
            : $allocations->reject($isOwn);
        $manualDeposits = $manual->map(fn (VendorDepositAllocation $a): ?string => $deposits->get($a->vendor_deposit_id)?->deposit_number);

        $capitalized = $bill->lines()->where('capitalized_amount', '>', 0)->exists()
            ? ['baris aset tetap yang sudah dikapitalisasi']
            : [];

        return array_merge(
            $deps->documents('pembayaran vendor', $payments),
            $deps->documents('retur pembelian', $returns),
            $deps->documents('alokasi deposit vendor', $manualDeposits),
            $capitalized,
            SubsidiaryLines::settlementNumbers('vendor_bill_id', [(int) $bill->id]),
        );
    }

    /**
     * Nomor faktur dari pemasok yang sama hanya boleh dicatat sekali, supaya satu
     * tagihan tidak menjadi dua hutang. Tagihan yang sudah void/dihapus tidak dihitung.
     *
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function withUniqueVendorInvoiceNumber(array $data, int $vendorId, ?int $exceptBillId): array
    {
        $number = trim((string) ($data['vendor_invoice_number'] ?? ''));
        $data['vendor_invoice_number'] = $number !== '' ? $number : null;
        if ($number === '') {
            return $data;
        }

        // Kunci pemasoknya: dua orang yang mencatat faktur yang sama bersamaan harus bergantian.
        Contact::query()->whereKey($vendorId)->lockForUpdate()->first();

        $existing = VendorBill::query()
            ->where('vendor_id', $vendorId)
            ->whereRaw('LOWER(TRIM(vendor_invoice_number)) = ?', [mb_strtolower($number)])
            ->whereNotIn('status', ['void', 'cancelled'])
            ->when($exceptBillId, fn ($query) => $query->whereKeyNot($exceptBillId))
            ->value('bill_number');

        if ($existing !== null) {
            $message = "Nomor faktur {$number} dari pemasok ini sudah dicatat di {$existing}.";
            throw ApiException::make('VENDOR_INVOICE_NUMBER_DUPLICATE', $message, 422, ['vendor_invoice_number' => [$message]]);
        }

        return $data;
    }

    private function updateDraft(VendorBill $bill, array $data): VendorBill
    {
        $data = $this->paymentTermDueDateService->apply(
            array_merge(['bill_date' => $bill->bill_date?->toDateString()], $data),
            'bill_date',
            (int) ($data['vendor_id'] ?? $bill->vendor_id)
        );
        app(BusinessReferenceValidator::class)->paymentTerm(isset($data['payment_term_id']) ? (int) $data['payment_term_id'] : null);

        return DB::connection('tenant')->transaction(function () use ($bill, $data) {
            $data = $this->withUniqueVendorInvoiceNumber(
                array_merge(['vendor_invoice_number' => $bill->vendor_invoice_number], $data),
                (int) ($data['vendor_id'] ?? $bill->vendor_id),
                (int) $bill->id,
            );
            $lines = $this->normalizePurchaseLines(isset($data['lines']) ? SourceLineLinks::keep((array) $data['lines'], $bill->lines()->get()) : $bill->lines()->get()->toArray(), fn (array $line): array => [
                'purchase_order_line_id' => $line['purchase_order_line_id'] ?? null,
                'goods_receipt_line_id' => $line['goods_receipt_line_id'] ?? null,
                // Kolom khusus vendor_bill_lines (fitur fixed-asset). Hanya ditambahkan di sini,
                // bukan di normalizePurchaseLines bersama, agar tidak bocor ke tabel line lain
                // (PO/PR/GR) yang tak punya kolom ini.
                'line_classification' => $line['line_classification'] ?? null,
                'fixed_asset_category_id' => $line['fixed_asset_category_id'] ?? null,
                'capitalized_amount' => $line['capitalized_amount'] ?? 0,
            ]);
            $this->validateFixedAssetLines($lines);
            $lines = $this->withDraftPurchaseExpenseSnapshots($lines);
            $lines = app(TaxService::class)->applyToPurchaseLines($lines, (bool) ($data['is_taxable'] ?? $bill->is_taxable), $data['bill_date'] ?? $bill->bill_date);
            $totals = $this->calculationService->calculateDocument($lines, array_merge($bill->toArray(), $data));
            $headerTotals = $totals;
            unset($headerTotals['lines']);
            $appliedDeposit = min((float) ($data['applied_vendor_deposit_amount'] ?? $bill->applied_vendor_deposit_amount), (float) $headerTotals['grand_total']);
            $bill->fill(array_merge($this->guardedPurchaseHeader($data), $headerTotals, [
                'applied_vendor_deposit_amount' => $appliedDeposit,
                'balance_due' => (float) $headerTotals['grand_total'],
                'updated_by' => auth()->id(),
                'revision_no' => (int) $bill->revision_no + 1,
            ]))->save();
            $bill->lines()->delete();
            $bill->lines()->createMany($totals['lines']);
            $bill = $bill->refresh()->load('lines', 'vendor', 'paymentTerm');
            $this->auditPurchase($this->auditLogService, 'vendor_bill.updated', $bill, 'bill_number');

            return $this->withAvailableDepositSummary($bill);
        });
    }

    public function createFromPurchaseOrder(PurchaseOrder $order, array $overrides = []): VendorBill
    {
        return DocumentLock::run($order, function () use ($order, $overrides): VendorBill {
            $this->guardConvertibleSource($order->status, 'purchase order');
            $order->loadMissing('lines');
            $lines = $this->purchaseOrderBillLines($order, (array) ($overrides['lines'] ?? []));
            $data = array_merge([
                'bill_date' => now()->toDateString(),
                'vendor_id' => $order->vendor_id,
                'purchase_order_id' => $order->id,
                'buyer_id' => $order->buyer_id,
                'currency_code' => $order->currency_code,
                'exchange_rate' => $order->exchange_rate,
                'is_taxable' => $order->is_taxable,
                'tax_included' => $order->tax_included,
                'header_discount_type' => $order->header_discount_type,
                'header_discount_value' => $order->header_discount_value,
                'source_type' => 'purchase_order',
                'source_id' => $order->id,
                'source_number' => $order->order_number,
                'source_revision' => $order->revision_no,
                'lines' => $lines,
            ], $overrides, ['lines' => $lines]);

            if (! array_key_exists('applied_vendor_deposit_amount', $data)) {
                $data['applied_vendor_deposit_amount'] = min($this->depositService->calculateAvailableForPurchaseOrder($order), $this->previewGrandTotal($data));
            }

            return $this->create($data);
        });
    }

    public function createFromGoodsReceipt(GoodsReceipt $goodsReceipt, array $overrides = []): VendorBill
    {
        return DocumentLock::run($goodsReceipt, function () use ($goodsReceipt, $overrides): VendorBill {
            if (! in_array($goodsReceipt->status, ['received', 'partially_billed'], true)) {
                throw ApiException::make('GOODS_RECEIPT_NOT_RECEIVED', 'Only received goods receipts can be billed.', 422);
            }
            $goodsReceipt->loadMissing('lines');
            $lines = $this->goodsReceiptBillLines($goodsReceipt, (array) ($overrides['lines'] ?? []));
            // Penerimaan tanpa Pesanan Pembelian tidak punya harga: baris ditagih dengan harga 0 dan
            // tagihan tetap draft (tidak auto-post) supaya harganya bisa diisi dulu.
            $hasUnpricedLine = collect($lines)->contains(fn (array $line): bool => empty($line['purchase_order_line_id']));
            $order = $goodsReceipt->purchase_order_id ? PurchaseOrder::query()->find($goodsReceipt->purchase_order_id) : null;

            return $this->create(array_merge([
                'bill_date' => now()->toDateString(),
                'vendor_id' => $goodsReceipt->vendor_id,
                'purchase_order_id' => $goodsReceipt->purchase_order_id,
                'goods_receipt_id' => $goodsReceipt->id,
                'is_taxable' => (bool) $order?->is_taxable,
                'tax_included' => (bool) $order?->tax_included,
                'source_type' => 'goods_receipt',
                'source_id' => $goodsReceipt->id,
                'source_number' => $goodsReceipt->receipt_number,
                'source_revision' => $goodsReceipt->revision_no,
                'lines' => $lines,
            ], $overrides, ['lines' => $lines]), ['suppress_auto_post' => $hasUnpricedLine]);
        });
    }

    public function approve(VendorBill $bill): VendorBill
    {
        SubsidiaryLines::assertOwnDocument($bill);

        return DocumentLock::run($bill, function () use ($bill): VendorBill {
            if ($bill->status !== 'draft') {
                throw ApiException::make('INVALID_VENDOR_BILL_STATUS', 'Invalid vendor bill status transition.', 422);
            }
            $this->guardDate((string) $bill->bill_date);

            $bill->status = 'approved';
            $bill->approved_by = auth()->id();
            $bill->approved_at = now();
            $bill->save();

            return $bill->refresh()->load('lines', 'vendor');
        });
    }

    public function post(VendorBill $bill, ?float $appliedVendorDepositAmount = null): VendorBill
    {
        SubsidiaryLines::assertOwnDocument($bill);

        return DocumentLock::run($bill, function () use ($bill, $appliedVendorDepositAmount): VendorBill {
            if (! in_array($bill->status, ['draft', 'approved'], true)) {
                throw ApiException::make('INVALID_VENDOR_BILL_STATUS', 'Vendor bill cannot be posted from current status.', 422);
            }
            $this->changePolicy()->assertApprovedBeforePost((string) $bill->status);
            $this->guardDate((string) $bill->bill_date);

            if ((float) $bill->tax_total > 0) {
                $this->assertMapping('purchase.tax_input');
            }

            $bill->load('lines.product', 'vendor');
            DocumentLock::source(GoodsReceipt::class, $bill->goods_receipt_id, 'Penerimaan barang');
            $this->validateSourceRemainingQuantities($bill);
            if (! $bill->goods_receipt_id) {
                OrderMovementGuard::assertNotMoved(OrderMovementGuard::PURCHASE, (int) $bill->id, $bill->lines);
                $this->validateStockWarehousesForPurchaseLines($bill->lines->toArray());
            }
            $requestedDepositAmount = min((float) ($appliedVendorDepositAmount ?? $bill->applied_vendor_deposit_amount), (float) $bill->grand_total);
            $journal = $this->createBillJournal($bill);
            $bill->journal_entry_id = $journal->id;
            $bill->applied_vendor_deposit_amount = 0;
            $bill->paid_amount = 0;
            $bill->balance_due = (float) $bill->grand_total;
            $bill->status = 'posted';
            $bill->posted_by = auth()->id();
            $bill->posted_at = now();
            $bill->save();
            $this->updateSourceProgress($bill);

            $this->inventoryIntegration->createPurchaseInFromVendorBill($bill);

            if ($requestedDepositAmount > 0) {
                $bill->applied_vendor_deposit_amount = $requestedDepositAmount;
                $this->applyAvailableVendorDeposit($bill);
            }

            $bill = $this->withAvailableDepositSummary($bill->refresh()->load('lines', 'vendor'));
            $this->auditPurchase($this->auditLogService, 'vendor_bill.posted', $bill, 'bill_number');

            return $bill;
        });
    }

    public function void(VendorBill $bill, ?string $reason = null): VendorBill
    {
        SubsidiaryLines::assertOwnDocument($bill);

        return DocumentLock::run($bill, function () use ($bill, $reason): VendorBill {
            if ($bill->status === 'void') {
                throw ApiException::make('VENDOR_BILL_ALREADY_VOID', 'Vendor bill already void.', 422);
            }
            $reason = $this->voidEffectService->requireReason($reason);
            if (! in_array($bill->status, TransactionPolicyService::UNPOSTED_STATUSES, true)) {
                $this->guardDate((string) $bill->bill_date, 'void');
            }
            $paymentIds = VendorPaymentLine::query()->where('vendor_bill_id', $bill->id)->select('vendor_payment_id');
            if (VendorPayment::query()->where('status', 'posted')->where(fn ($q) => $q->where('vendor_bill_id', $bill->id)->orWhereIn('id', $paymentIds))->exists()) {
                throw ApiException::make('VENDOR_BILL_HAS_PAYMENT', 'Void posted vendor payments before voiding this bill.', 422);
            }
            if (PurchaseReturn::query()->where('vendor_bill_id', $bill->id)->where('status', 'posted')->exists()) {
                throw ApiException::make('VENDOR_BILL_HAS_RETURN', 'Void posted purchase returns before voiding this bill.', 422);
            }
            if ($bill->lines()->where('capitalized_amount', '>', 0)->exists()) {
                throw ApiException::make('VENDOR_BILL_HAS_CAPITALIZED_FIXED_ASSET', 'Vendor bill has capitalized fixed asset lines and cannot be voided directly.', 422);
            }

            [$journalIds, $movementIds, $allocations] = $this->reversePostingEffects($bill, $reason);
            $bill->status = 'void';
            $bill->voided_by = auth()->id();
            $bill->voided_at = now();
            $bill->void_reason = $reason;
            $bill->save();
            $this->auditPurchase($this->auditLogService, 'vendor_bill.voided', $bill, 'bill_number', ['reason' => $reason, 'voided_journal_ids' => $journalIds, 'reversed_stock_movement_ids' => $movementIds, 'voided_allocation_ids' => $allocations->pluck('id')->all()]);

            return $bill->refresh()->load('lines', 'vendor');
        });
    }

    /**
     * Batalkan seluruh efek posting tagihan: jurnal (di-void, tetap tersimpan),
     * mutasi stok, alokasi deposit, dan progres dokumen sumber. Dipakai bersama
     * oleh void dan edit-setelah-posting.
     *
     * @return array{0: array<int>, 1: array<int>, 2: \Illuminate\Support\Collection<int, VendorDepositAllocation>}
     */
    private function reversePostingEffects(VendorBill $bill, string $reason): array
    {
        // Draft/approved belum pernah diposting: tidak ada jurnal, stok, alokasi, atau progres sumber yang perlu dibalik.
        if (in_array($bill->status, ['draft', 'approved'], true)) {
            return [[], [], collect()];
        }
        $bill->load('lines');
        $journalIds = $this->voidEffectService->voidJournalsForSource('vendor_bill', (int) $bill->id, $reason);
        $movementIds = $this->voidEffectService->voidStockMovementsForSource('vendor_bill', (int) $bill->id, $reason);
        $allocations = VendorDepositAllocation::query()->where('vendor_bill_id', $bill->id)->where('status', 'posted')->get();
        foreach ($allocations as $allocation) {
            $deposit = VendorDeposit::query()->lockForUpdate()->find($allocation->vendor_deposit_id);
            if ($deposit) {
                $deposit->allocated_amount = max(0, (float) $deposit->allocated_amount - (float) $allocation->allocated_amount);
                $deposit->remaining_amount = (float) $deposit->remaining_amount + (float) $allocation->allocated_amount;
                $deposit->status = $deposit->statusFromBalance();
                $deposit->save();
            }
            $this->voidEffectService->voidJournalById((int) $allocation->journal_entry_id, $reason);
            $allocation->status = 'void';
            $allocation->voided_by = auth()->id();
            $allocation->voided_at = now();
            $allocation->void_reason = $reason;
            $allocation->save();
        }
        foreach ($bill->lines as $line) {
            if ($line->purchase_order_line_id && ($orderLine = PurchaseOrderLine::query()->lockForUpdate()->find($line->purchase_order_line_id))) {
                $orderLine->billed_quantity = max(0, (float) $orderLine->billed_quantity - (float) $line->quantity);
                $orderLine->save();
            }
            if ($line->goods_receipt_line_id && ($receiptLine = GoodsReceiptLine::query()->lockForUpdate()->find($line->goods_receipt_line_id))) {
                $receiptLine->billed_quantity = max(0, (float) $receiptLine->billed_quantity - (float) $line->quantity);
                $receiptLine->save();
            }
        }
        $this->refreshBillingSourceStatuses($bill);

        return [$journalIds, $movementIds, $allocations];
    }

    /**
     * Kembalikan tagihan ke draft. Tagihan posted dibalik efeknya lebih dulu;
     * tagihan approved belum punya efek, jadi cukup statusnya.
     */
    private function reopenToDraft(VendorBill $bill, string $reason): void
    {
        if ($bill->status !== 'approved') {
            $this->guardDate((string) $bill->bill_date, 'void');
            $this->reversePostingEffects($bill, $reason);
            $bill->journal_entry_id = null;
            $bill->deposit_allocation_journal_entry_id = null;
            $bill->paid_amount = 0;
            $bill->balance_due = (float) $bill->grand_total;
            $bill->posted_by = null;
            $bill->posted_at = null;
        }

        $bill->status = 'draft';
        $bill->approved_by = null;
        $bill->approved_at = null;
        $bill->save();

        $this->auditPurchase($this->auditLogService, 'vendor_bill.reopened', $bill, 'bill_number', ['reason' => $reason]);
    }

    /** Posting ulang setelah diedit. Sudah pernah lolos approval, jadi tidak meminta approval lagi. */
    private function repost(VendorBill $bill): VendorBill
    {
        if ($this->changePolicy()->approvalRequired()) {
            $bill->status = 'approved';
            $bill->save();
        }

        return $this->post($bill);
    }

    private function changePolicy(): TransactionPolicyService
    {
        return app(TransactionPolicyService::class);
    }

    public function applyAvailableVendorDeposit(VendorBill $bill): VendorBill
    {
        if (! $bill->vendor_id || (float) $bill->applied_vendor_deposit_amount <= 0) {
            return $bill;
        }
        $remaining = (float) $bill->applied_vendor_deposit_amount;
        // Sama dengan daftar "uang muka tersedia" di form tagihan: semua uang muka pemasok yang masih bersisa,
        // yang terkait PO tagihan ini didahulukan. Dulu hanya yang terkait PO, sehingga uang muka tanpa PO
        // ditampilkan tersedia tetapi diam-diam tidak terpakai.
        $deposits = VendorDeposit::query()
            ->where('vendor_id', $bill->vendor_id)
            ->whereIn('status', ['posted', 'partially_allocated'])
            ->where('remaining_amount', '>', 0)
            ->when($bill->purchase_order_id, fn ($query) => $query->orderByRaw('case when purchase_order_id = ? then 0 else 1 end', [$bill->purchase_order_id]))
            ->orderBy('deposit_date')
            ->orderBy('id')
            ->get();
        foreach ($deposits as $deposit) {
            if ($remaining <= 0) {
                break;
            }
            $amount = min($remaining, (float) $deposit->remaining_amount, (float) $bill->balance_due);
            $this->depositService->allocateToBill($deposit, $bill->refresh(), $amount);
            $remaining -= $amount;
        }
        if ($remaining > 0.0001) {
            throw ApiException::make('VENDOR_DEPOSIT_INSUFFICIENT', 'Available vendor deposit is insufficient.', 422);
        }

        return $bill->refresh();
    }

    private function createBillJournal(VendorBill $bill): JournalEntry
    {
        $journal = $this->createJournal($bill, 'Vendor bill '.$bill->bill_number);
        $lines = $this->billDebitJournalLines($bill);
        if ((float) $bill->tax_total > 0) {
            $lines[] = ['account_id' => $this->requiredMapping('purchase.tax_input'), 'description' => 'Input Tax', 'debit' => $bill->tax_total, 'credit' => 0, 'line_order' => count($lines) + 1];
        }
        $lines[] = ['account_id' => $this->accountResolver->resolveBillPayableAccountId($bill), 'description' => 'Accounts Payable', 'debit' => 0, 'credit' => $bill->grand_total, 'line_order' => count($lines) + 1];
        $journal->lines()->createMany($lines);

        return $journal->refresh();
    }

    private function createJournal(VendorBill $bill, string $description): JournalEntry
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }

        return JournalEntry::query()->create([
            'journal_number' => $this->documentNumberService->generate($company, DocumentType::JOURNAL_ENTRY, (string) $bill->bill_date),
            'journal_date' => $bill->bill_date,
            'description' => $description,
            'status' => 'posted',
            'revision_no' => 1,
            'source_type' => 'vendor_bill',
            'source_id' => $bill->id,
            'source_number' => $bill->bill_number,
            'source_revision' => $bill->revision_no,
            'source_module' => 'purchase',
            'is_system_generated' => true,
            'created_by' => auth()->id(),
            'posted_by' => auth()->id(),
            'posted_at' => now(),
        ]);
    }

    private function updateSourceProgress(VendorBill $bill): void
    {
        foreach ($bill->lines as $line) {
            if ($line->purchase_order_line_id && ($orderLine = PurchaseOrderLine::query()->find($line->purchase_order_line_id))) {
                $orderLine->billed_quantity = (float) $orderLine->billed_quantity + (float) $line->quantity;
                $orderLine->save();
            }
            if ($line->goods_receipt_line_id && ($receiptLine = GoodsReceiptLine::query()->find($line->goods_receipt_line_id))) {
                $receiptLine->billed_quantity = (float) $receiptLine->billed_quantity + (float) $line->quantity;
                $receiptLine->save();
            }
        }
        $this->refreshBillingSourceStatuses($bill);
    }

    private function requiredMapping(string $key): int
    {
        return app(BusinessReferenceValidator::class)->accountMapping($key, $key === 'purchase.tax_input' ? ['asset'] : null);
    }

    private function assertMapping(string $key): void
    {
        $mapping = AccountMapping::query()->where('mapping_key', $key)->where('is_active', true)->first();
        if (! $mapping?->account_id) {
            throw ApiException::make(
                'MAPPING_REQUIRED',
                "Account mapping [{$key}] is required for this operation.",
                422,
                ['account_mapping' => ["{$key} is not configured"]]
            );
        }
    }

    private function withDraftPurchaseExpenseSnapshots(array $lines): array
    {
        return array_map(function (array $line): array {
            if (($line['line_classification'] ?? null) === 'fixed_asset') {
                $line['expense_account_id'] = null;

                return $line;
            }
            if (! $this->lineReceivesStock($line)) {
                throw ApiException::make('PURCHASE_BILL_LINE_CLASSIFICATION_REQUIRED', 'Purchase bill lines must be inventory stock lines or fixed asset lines. Record other expenses through Cash/Bank payments.', 422);
            }

            $line['line_classification'] = $line['line_classification'] ?? 'inventory';
            $line['expense_account_id'] = null;

            return $line;
        }, $lines);
    }

    private function validateFixedAssetLines(array $lines): void
    {
        foreach ($lines as $line) {
            if (($line['line_classification'] ?? null) !== 'fixed_asset') {
                continue;
            }
            if (empty($line['fixed_asset_category_id'])) {
                throw ApiException::make('FIXED_ASSET_CATEGORY_REQUIRED', 'Fixed asset purchase lines require fixed_asset_category_id.', 422);
            }
            if (! empty($line['product_id'])) {
                $product = Product::query()->find((int) $line['product_id']);
                if ($product && (bool) $product->is_stock_item) {
                    throw ApiException::make('FIXED_ASSET_PRODUCT_MUST_BE_NON_STOCK', 'Fixed asset purchase line product must be non-stock.', 422);
                }
            }
            if (! empty($line['warehouse_id'])) {
                throw ApiException::make('FIXED_ASSET_LINE_CANNOT_USE_WAREHOUSE', 'Fixed asset purchase lines must not create stock balances.', 422);
            }
        }
    }

    private function billDebitJournalLines(VendorBill $bill): array
    {
        $bill->loadMissing('lines.product');
        $sourceTotal = max(0.0, (float) $bill->lines->sum('subtotal_after_discount'));
        $targetTotal = (float) $bill->subtotal_after_discount;
        $grouped = [];
        $descriptions = [];

        foreach ($bill->lines as $line) {
            $amount = (float) $line->subtotal_after_discount;
            if ($amount <= 0) {
                continue;
            }

            if ((string) $line->line_classification === 'fixed_asset') {
                $accountId = $this->accountResolver->getFixedAssetClearingAccountId();
                $description = 'Fixed Asset Clearing';
            } elseif ($this->lineReceivesStock($line)) {
                if ($bill->goods_receipt_id || $line->goods_receipt_line_id) {
                    $accountId = $this->accountResolver->getInventoryInterimAccountIdForLine($line);
                    $description = 'Inventory Interim';
                } else {
                    $accountId = $this->accountResolver->getInventoryAccountIdForLine($line);
                    $description = 'Inventory';
                }
            } else {
                throw ApiException::make('PURCHASE_BILL_LINE_CLASSIFICATION_REQUIRED', 'Purchase bill lines must be inventory stock lines or fixed asset lines. Record other expenses through Cash/Bank payments.', 422);
            }

            $grouped[$accountId] = ($grouped[$accountId] ?? 0.0) + $amount;
            $descriptions[$accountId] ??= $description;
        }

        $lines = [];
        $running = 0.0;
        $accountIds = array_keys($grouped);
        foreach ($accountIds as $index => $accountId) {
            $amount = $sourceTotal > 0 ? round($grouped[$accountId] * ($targetTotal / $sourceTotal), 2) : 0.0;
            if ($index === array_key_last($accountIds)) {
                $amount = round($targetTotal - $running, 2);
            }
            $running += $amount;
            if ($amount <= 0) {
                continue;
            }
            $lines[] = [
                'account_id' => (int) $accountId,
                'description' => $descriptions[$accountId] ?? 'Purchase',
                'debit' => $amount,
                'credit' => 0,
                'line_order' => count($lines) + 1,
            ];
        }

        return $lines;
    }

    private function lineReceivesStock(array|VendorBillLine $line): bool
    {
        $warehouseId = is_array($line) ? ($line['warehouse_id'] ?? null) : $line->warehouse_id;

        return ! empty($warehouseId) && $this->accountResolver->lineIsStockItem($line);
    }

    private function guardDate(string $date, string $action = 'post'): void
    {
        $check = $this->dateGuardService->check($date, $action, 'purchase');
        if ($check->denied()) {
            $arr = $check->toArray();
            throw ApiException::make((string) $arr['code'], (string) $arr['message'], 422, (array) $arr['reasons'], (array) $arr['meta']);
        }
    }

    private function previewGrandTotal(array $data): float
    {
        $lines = $this->normalizePurchaseLines((array) $data['lines']);

        $lines = app(TaxService::class)->applyToPurchaseLines($lines, (bool) ($data['is_taxable'] ?? false), $data['bill_date']);

        return (float) $this->calculationService->calculateDocument($lines, $data)['grand_total'];
    }

    private function purchaseOrderBillLines(PurchaseOrder $order, array $requestedLines): array
    {
        $requested = collect($requestedLines)->keyBy(fn (array $line) => (string) ($line['purchase_order_line_id'] ?? $line['source_line_id'] ?? ''));
        $lines = $order->lines->map(function ($line) use ($requested, $requestedLines): ?array {
            $remaining = max(0, (float) $line->quantity - (float) $line->billed_quantity);
            if ($remaining <= 0 || ($requestedLines !== [] && ! $requested->has((string) $line->id))) {
                return null;
            }
            $quantity = $requestedLines === [] ? $remaining : (float) ($requested->get((string) $line->id)['quantity'] ?? 0);
            if ($quantity <= 0 || $quantity > $remaining) {
                throw ApiException::make('BILL_QUANTITY_EXCEEDS_REMAINING', 'Jumlah di faktur melebihi sisa pesanan pembelian yang belum ditagih.', 422);
            }

            return array_merge($line->only(['product_id', 'product_code', 'description', 'unit_id', 'unit_price', 'discount_type', 'discount_value', 'tax_id', 'tax_rate', 'warehouse_id', 'department_id', 'project_id', 'expense_account_id', 'sort_order', 'metadata']), [
                'quantity' => $quantity,
                'purchase_order_line_id' => $line->id,
                'source_line_type' => 'purchase_order_line',
                'source_line_id' => $line->id,
            ]);
        })->filter()->values()->toArray();

        if ($lines === []) {
            throw ApiException::make('PURCHASE_ORDER_ALREADY_BILLED', 'Purchase order has no remaining quantity to bill.', 422);
        }

        return $lines;
    }

    private function goodsReceiptBillLines(GoodsReceipt $goodsReceipt, array $requestedLines): array
    {
        $requested = collect($requestedLines)->keyBy(fn (array $line) => (string) ($line['goods_receipt_line_id'] ?? $line['source_line_id'] ?? ''));
        $lines = $goodsReceipt->lines->map(function ($line) use ($requested, $requestedLines): ?array {
            $remaining = max(0, (float) $line->quantity - (float) $line->billed_quantity);
            if ($remaining <= 0 || ($requestedLines !== [] && ! $requested->has((string) $line->id))) {
                return null;
            }
            $quantity = $requestedLines === [] ? $remaining : (float) ($requested->get((string) $line->id)['quantity'] ?? 0);
            if ($quantity <= 0 || $quantity > $remaining) {
                throw ApiException::make('BILL_QUANTITY_EXCEEDS_REMAINING', 'Jumlah di faktur melebihi sisa penerimaan barang yang belum ditagih.', 422);
            }
            $orderLine = $line->purchase_order_line_id ? PurchaseOrderLine::query()->find($line->purchase_order_line_id) : null;

            return [
                'purchase_order_line_id' => $orderLine?->id,
                'goods_receipt_line_id' => $line->id,
                'product_id' => $line->product_id,
                'product_code' => $line->product_code,
                'description' => $line->description,
                'quantity' => $quantity,
                'unit_id' => $line->unit_id,
                // Tanpa baris Pesanan Pembelian, harga diisi manual di tagihan (default 0).
                'unit_price' => $orderLine?->unit_price ?? 0,
                'discount_type' => $orderLine?->discount_type,
                'discount_value' => $orderLine?->discount_value,
                'tax_id' => $orderLine?->tax_id,
                'tax_rate' => $orderLine?->tax_rate ?? 0,
                'warehouse_id' => $line->warehouse_id,
                'department_id' => $line->department_id,
                'project_id' => $line->project_id,
                'expense_account_id' => $line->expense_account_id ?? $orderLine?->expense_account_id,
                'source_line_type' => 'goods_receipt_line',
                'source_line_id' => $line->id,
                'sort_order' => $line->sort_order,
            ];
        })->filter()->values()->toArray();

        if ($lines === []) {
            throw ApiException::make('GOODS_RECEIPT_ALREADY_BILLED', 'Goods receipt has no remaining quantity to bill.', 422);
        }

        return $lines;
    }

    private function validateSourceRemainingQuantities(VendorBill $bill): void
    {
        foreach ($bill->lines as $line) {
            if ($line->purchase_order_line_id) {
                $source = PurchaseOrderLine::query()->lockForUpdate()->findOrFail($line->purchase_order_line_id);
                if ((float) $line->quantity > (float) $source->quantity - (float) $source->billed_quantity) {
                    throw ApiException::make('BILL_QUANTITY_EXCEEDS_REMAINING', 'Jumlah di faktur melebihi sisa pesanan pembelian yang belum ditagih.', 422);
                }
            }
            if ($line->goods_receipt_line_id) {
                $source = GoodsReceiptLine::query()->lockForUpdate()->findOrFail($line->goods_receipt_line_id);
                if ((float) $line->quantity > (float) $source->quantity - (float) $source->billed_quantity) {
                    throw ApiException::make('BILL_QUANTITY_EXCEEDS_REMAINING', 'Jumlah di faktur melebihi sisa penerimaan barang yang belum ditagih.', 422);
                }
            }
        }
    }

    private function refreshBillingSourceStatuses(VendorBill $bill): void
    {
        if ($bill->purchase_order_id && ($order = PurchaseOrder::query()->with('lines')->find($bill->purchase_order_id))) {
            $total = (float) $order->lines->sum('quantity');
            $billed = (float) $order->lines->sum('billed_quantity');
            if ($billed > 0) {
                $order->status = $billed >= $total ? 'billed' : 'partially_billed';
                $order->billed_amount = $order->lines->sum(fn ($line) => min((float) $line->billed_quantity, (float) $line->quantity) * (float) $line->unit_price);
                $order->save();
            } elseif (in_array($order->status, ['billed', 'partially_billed'], true)) {
                $received = (float) $order->lines->sum('received_quantity');
                $order->status = $received > 0 ? ($received >= $total ? 'received' : 'partially_received') : 'confirmed';
                $order->billed_amount = 0;
                $order->save();
            }
        }
        if ($bill->goods_receipt_id && ($receipt = GoodsReceipt::query()->with('lines')->find($bill->goods_receipt_id))) {
            $total = (float) $receipt->lines->sum('quantity');
            $billed = (float) $receipt->lines->sum('billed_quantity');
            if ($billed > 0) {
                $receipt->status = $billed >= $total ? 'billed' : 'partially_billed';
                $receipt->save();
            } elseif (in_array($receipt->status, ['billed', 'partially_billed'], true)) {
                $receipt->status = 'received';
                $receipt->save();
            }
        }
    }

    private function guardConvertibleSource(string $status, string $source): void
    {
        if (in_array($status, ['cancelled', 'void', 'closed'], true)) {
            throw ApiException::make('SOURCE_NOT_CONVERTIBLE', ucfirst($source).' is not available for conversion.', 422);
        }
    }

    private function withAvailableDepositSummary(VendorBill $bill): VendorBill
    {
        if (! $bill->vendor_id) {
            return $bill;
        }

        $bill->setAttribute('available_deposit_summary', $this->depositService->availableForVendor((int) $bill->vendor_id, [
            'purchase_order_id' => $bill->purchase_order_id,
        ]));

        return $bill;
    }
}
