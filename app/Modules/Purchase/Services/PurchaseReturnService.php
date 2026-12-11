<?php

namespace App\Modules\Purchase\Services;

use App\Modules\Inventory\Services\InventoryPurchaseIntegrationService;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\Contact;
use App\Modules\Purchase\Models\GoodsReceipt;
use App\Modules\Purchase\Models\GoodsReceiptLine;
use App\Modules\Purchase\Models\PurchaseReturn;
use App\Modules\Purchase\Models\VendorBill;
use App\Modules\Purchase\Models\VendorBillLine;
use App\Modules\Purchase\Services\Concerns\HandlesPurchaseDocuments;
use App\Shared\Api\AppliesListQuery;
use App\Shared\Audit\AuditLogService;
use App\Shared\DocumentNumbering\DocumentNumberService;
use App\Shared\DocumentNumbering\DocumentType;
use App\Shared\Exceptions\ApiException;
use App\Shared\Tenant\TenantContext;
use App\Shared\TransactionLifecycle\ChangesTransactionDocuments;
use App\Shared\TransactionLifecycle\TracksDocumentHistory;
use App\Shared\TransactionLifecycle\TransactionDateGuardService;
use App\Shared\TransactionLifecycle\TransactionModule;
use App\Shared\TransactionLifecycle\TransactionPolicyService;
use App\Shared\TransactionLifecycle\TransactionVoidEffectService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class PurchaseReturnService
{
    use AppliesListQuery;
    use ChangesTransactionDocuments;
    use HandlesPurchaseDocuments;
    use TracksDocumentHistory;

    protected array $listSearchable = ['return_number'];

    protected array $listSearchableRelations = ['vendor' => ['name', 'contact_code']];

    protected string $listDateColumn = 'return_date';

    protected string $listStatusColumn = 'status';

    protected array $listDefaultSort = ['return_date' => 'desc', 'id' => 'desc'];

    protected array $listSortable = ['return_number', 'return_date', 'status', 'created_at'];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DocumentNumberService $documentNumberService,
        private readonly TransactionDateGuardService $dateGuardService,
        private readonly InventoryPurchaseIntegrationService $inventoryIntegration,
        private readonly PurchaseAccountResolverService $accountResolver,
        private readonly TransactionVoidEffectService $voidEffectService,
        private readonly ?AuditLogService $auditLogService = null,
    ) {}

    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator|Collection<int,PurchaseReturn>
     */
    public function list(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = PurchaseReturn::query()->with('vendor', 'vendorBill');

        if (! empty($filters['vendor_id'])) {
            $query->where('vendor_id', (int) $filters['vendor_id']);
        }

        return $this->applyListQuery($query, $filters);
    }

    public function find(int $id): PurchaseReturn
    {
        return PurchaseReturn::query()->with('lines.product', 'vendor', 'vendorBill', 'goodsReceipt')->findOrFail($id);
    }

    public function create(array $data): PurchaseReturn
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }
        [$data, $lines] = $this->resolveFromSource($data, (array) $data['lines']);
        $this->ensureVendorExists((int) $data['vendor_id']);
        $this->validateReturnedQuantities($lines);
        $totals = $this->totals($lines);

        return DB::connection('tenant')->transaction(function () use ($company, $data, $lines, $totals) {
            $return = PurchaseReturn::query()->create(array_merge($this->guardedPurchaseHeader($data), $totals, [
                'return_number' => $this->documentNumberService->generate($company, DocumentType::PURCHASE_RETURN, (string) $data['return_date']),
                'status' => 'draft',
                'created_by' => auth()->id(),
            ]));
            $return->lines()->createMany($lines);
            $return = $return->refresh()->load('lines.product', 'vendor', 'vendorBill', 'goodsReceipt');

            return $this->shouldAutoPostOnCreateAccountingWorkflow() ? $this->post($return) : $return;
        });
    }

    private function updateDraft(PurchaseReturn $return, array $data): PurchaseReturn
    {
        [$data, $lines] = $this->resolveFromSource(
            array_merge(['vendor_bill_id' => $return->vendor_bill_id, 'goods_receipt_id' => $return->goods_receipt_id], $data),
            (array) ($data['lines'] ?? $return->lines()->get()->toArray()),
        );
        $this->validateReturnedQuantities($lines, $return);

        return DB::connection('tenant')->transaction(function () use ($return, $data, $lines) {
            $return->fill(array_merge($this->guardedPurchaseHeader($data), $this->totals($lines), ['revision_no' => (int) $return->revision_no + 1]))->save();
            $return->lines()->delete();
            $return->lines()->createMany($lines);

            return $return->refresh()->load('lines.product', 'vendor', 'vendorBill', 'goodsReceipt');
        });
    }

    /**
     * Retur dari tagihan: tiap baris membawa sisa jumlah yang belum diretur. Harga, diskon, dan pajak
     * tidak dikirim dari sini; `create()` mengambilnya dari baris tagihan.
     */
    public function createFromVendorBill(VendorBill $bill, array $overrides = []): PurchaseReturn
    {
        $bill->loadMissing('lines');
        if ($bill->status === 'paid') {
            throw ApiException::make('PAID_BILL_RETURN_BLOCKED', 'Paid bill return is deferred for vendor credit workflow.', 422);
        }
        $this->guardReturnableBill($bill);
        $requested = collect((array) ($overrides['lines'] ?? []))->keyBy(fn (array $line) => (string) ($line['vendor_bill_line_id'] ?? $line['source_line_id'] ?? ''));
        $lines = $bill->lines->map(function (VendorBillLine $line) use ($requested): ?array {
            $remaining = max(0, (float) $line->quantity - (float) $line->returned_quantity);
            if ($remaining <= 0 || ($requested->isNotEmpty() && ! $requested->has((string) $line->id))) {
                return null;
            }
            $quantity = $requested->isEmpty() ? $remaining : (float) ($requested->get((string) $line->id)['quantity'] ?? 0);
            if ($quantity <= 0 || $quantity > $remaining) {
                throw ApiException::make('RETURN_QUANTITY_EXCEEDS_BILLED', 'Return quantity exceeds billed quantity.', 422);
            }

            return ['vendor_bill_line_id' => $line->id, 'quantity' => $quantity];
        })->filter()->values()->all();
        if ($lines === []) {
            throw ApiException::make('VENDOR_BILL_FULLY_RETURNED', 'Tagihan ini tidak punya sisa barang yang bisa diretur.', 422);
        }

        return $this->create(array_merge(['return_date' => now()->toDateString(), 'vendor_id' => $bill->vendor_id, 'vendor_bill_id' => $bill->id], $overrides, ['lines' => $lines]));
    }

    public function createFromGoodsReceipt(GoodsReceipt $receipt, array $overrides = []): PurchaseReturn
    {
        $this->guardReturnableReceipt($receipt);
        $receipt->loadMissing('lines');
        $requested = collect((array) ($overrides['lines'] ?? []))->keyBy(fn (array $line) => (string) ($line['goods_receipt_line_id'] ?? $line['source_line_id'] ?? ''));
        $lines = $receipt->lines->map(function (GoodsReceiptLine $line) use ($requested): ?array {
            $remaining = max(0, (float) $line->quantity - (float) $line->returned_quantity);
            if ($remaining <= 0 || ($requested->isNotEmpty() && ! $requested->has((string) $line->id))) {
                return null;
            }
            $quantity = $requested->isEmpty() ? $remaining : (float) ($requested->get((string) $line->id)['quantity'] ?? 0);
            if ($quantity <= 0 || $quantity > $remaining) {
                throw ApiException::make('RETURN_QUANTITY_EXCEEDS_RECEIVED', 'Return quantity exceeds received quantity.', 422);
            }

            return ['goods_receipt_line_id' => $line->id, 'quantity' => $quantity];
        })->filter()->values()->all();
        if ($lines === []) {
            throw ApiException::make('GOODS_RECEIPT_FULLY_RETURNED', 'Penerimaan ini tidak punya sisa barang yang bisa diretur.', 422);
        }

        return $this->create(array_merge(['return_date' => now()->toDateString(), 'vendor_id' => $receipt->vendor_id, 'goods_receipt_id' => $receipt->id], $overrides, ['lines' => $lines]));
    }

    /**
     * Edit retur pembelian menurut mode lock/open (`TransactionPolicyService`).
     * Draft diedit langsung; yang approved kembali ke draft; yang sudah posted dibalik efeknya (jurnal di-void, stok & saldo tagihan dikembalikan) lalu diposting ulang dengan nomor yang sama.
     */
    public function update(PurchaseReturn $return, array $data): PurchaseReturn
    {
        return $this->withDocumentHistory($return, fn (): PurchaseReturn => $this->applyUpdate($return, $data));
    }

    private function applyUpdate(PurchaseReturn $return, array $data): PurchaseReturn
    {
        $this->changePolicy()->assertDocumentChange(
            TransactionPolicyService::CHANGE_EDIT,
            TransactionModule::PURCHASE,
            (string) $return->status,
            $this->dependents($return),
            $return->return_date?->toDateString(),
        );

        if ($return->status === 'draft') {
            return $this->updateDraft($return, $data);
        }

        return DB::connection('tenant')->transaction(function () use ($return, $data) {
            if ($return->status === 'approved') {
                $return->status = 'draft';
                $return->approved_by = null;
                $return->approved_at = null;
                $return->save();

                return $this->updateDraft($return->refresh(), $data);
            }

            $this->reopenToDraft($return, 'Diedit setelah posting (revisi '.((int) ($return->revision_no ?? 0) + 1).')');
            $return = $this->updateDraft($return->refresh(), $data);

            return $this->post($return);
        });
    }

    /**
     * Hapus retur pembelian. Status tanpa efek dihapus permanen; yang sudah berefek
     * di-void lewat jalur void biasa lalu ditandai terhapus.
     */
    public function delete(PurchaseReturn $return, ?string $reason = null): void
    {
        $this->changePolicy()->assertDocumentChange(
            TransactionPolicyService::CHANGE_DELETE,
            TransactionModule::PURCHASE,
            (string) $return->status,
            $this->dependents($return),
            $return->return_date?->toDateString(),
        );

        $reason = trim((string) $reason);

        DB::connection('tenant')->transaction(function () use ($return, $reason): void {
            if (in_array($return->status, ['draft', 'approved'], true)) {
                $this->auditPurchase($this->auditLogService, 'purchase_return.deleted', $return, 'return_number', ['reason' => $reason, 'permanent' => true]);
                if (method_exists($return, 'lines')) {
                    $return->lines()->delete();
                }
                $return->forceDelete();

                return;
            }

            $voided = $this->void($return, $this->deleteVoidReason($reason));
            $this->markVoidedDocumentDeleted($voided, $reason);
            $this->auditPurchase($this->auditLogService, 'purchase_return.deleted', $voided, 'return_number', ['reason' => $reason, 'permanent' => false]);
        });
    }

    /**
     * Transaksi lain yang masih bergantung pada retur pembelian ini.
     *
     * @return list<string>
     */
    public function dependents(PurchaseReturn $return): array
    {
        return [];
    }

    private function reopenToDraft(PurchaseReturn $return, string $reason): void
    {
        $this->guardDate((string) $return->return_date, 'void');
        $this->reversePostingEffects($return, $reason);
        $return->status = 'draft';
        $return->journal_entry_id = null;
        $return->posted_by = null;
        $return->posted_at = null;
        $return->save();
        $this->auditPurchase($this->auditLogService, 'purchase_return.reopened', $return, 'return_number', ['reason' => $reason]);
    }

    /**
     * Efek posting retur: jurnal (di-void, tetap tersimpan), mutasi stok, dan
     * saldo tagihan/penerimaan sumber. Dipakai bersama void & edit-setelah-posting.
     *
     * @return array{0: array<int>, 1: array<int>}
     */
    private function reversePostingEffects(PurchaseReturn $return, string $reason): array
    {
        $return->load('lines');
        $journalIds = $this->voidEffectService->voidJournalsForSource('purchase_return', (int) $return->id, $reason);
        $movementIds = $this->voidEffectService->voidStockMovementsForSource('purchase_return', (int) $return->id, $reason);
        if ($return->status === 'posted') {
            $this->restoreSource($return);
        }

        return [$journalIds, $movementIds];
    }

    public function approve(PurchaseReturn $return): PurchaseReturn
    {
        if ($return->status !== 'draft') {
            throw ApiException::make('INVALID_PURCHASE_RETURN_STATUS', 'Invalid purchase return status transition.', 422);
        } $return->status = 'approved';
        $return->approved_by = auth()->id();
        $return->approved_at = now();
        $return->save();

        return $return->refresh()->load('lines');
    }

    public function post(PurchaseReturn $return): PurchaseReturn
    {
        if (! in_array($return->status, ['draft', 'approved'], true)) {
            throw ApiException::make('INVALID_PURCHASE_RETURN_STATUS', 'Purchase return cannot be posted.', 422);
        }
        $this->guardDate((string) $return->return_date);
        $this->assertMapping('purchase.return');

        return DB::connection('tenant')->transaction(function () use ($return) {
            $return->load('lines');
            // Dua draft retur dari tagihan yang sama bisa sama-sama lolos saat dibuat; cek lagi sebelum efeknya berlaku.
            $this->validateReturnedQuantities($return->lines->toArray());
            $journal = $this->journal($return);
            $return->journal_entry_id = $journal->id;
            $return->status = 'posted';
            $return->posted_by = auth()->id();
            $return->posted_at = now();
            $return->save();
            $this->inventoryIntegration->createPurchaseReturnOut($return);
            $this->updateBill($return);

            return $return->refresh()->load('lines.product', 'vendor', 'vendorBill', 'goodsReceipt');
        });
    }

    public function void(PurchaseReturn $return, ?string $reason = null): PurchaseReturn
    {
        if ($return->status === 'void') {
            throw ApiException::make('PURCHASE_RETURN_ALREADY_VOID', 'Purchase return already void.', 422);
        }
        $reason = $this->voidEffectService->requireReason($reason);
        $this->guardDate((string) $return->return_date, 'void');

        return DB::connection('tenant')->transaction(function () use ($return, $reason) {
            [$journalIds, $movementIds] = $this->reversePostingEffects($return, $reason);
            $return->status = 'void';
            $return->voided_by = auth()->id();
            $return->voided_at = now();
            $return->void_reason = $reason;
            $return->save();
            $this->auditPurchase($this->auditLogService, 'purchase_return.voided', $return, 'return_number', ['reason' => $reason, 'voided_journal_ids' => $journalIds, 'reversed_stock_movement_ids' => $movementIds]);

            return $return->refresh()->load('lines.product', 'vendor', 'vendorBill', 'goodsReceipt');
        });
    }

    /**
     * Retur selalu berasal dari satu tagihan pembelian atau satu penerimaan barang. Header (pemasok, dokumen
     * sumber) dan setiap baris (produk, satuan, gudang, akun, harga, diskon, pajak) diambil dari dokumen
     * sumber; yang boleh ditentukan pengguna hanya jumlah yang diretur. Harga dari klien diabaikan supaya
     * nilai retur tidak bisa berbeda dari tagihan.
     *
     * @param  array<string,mixed>  $data
     * @param  array<int,array<string,mixed>>  $lines
     * @return array{0: array<string,mixed>, 1: array<int,array<string,mixed>>}
     */
    private function resolveFromSource(array $data, array $lines): array
    {
        $bill = null;
        $receipt = null;
        $resolved = [];

        foreach (array_values($lines) as $i => $line) {
            $quantity = (float) ($line['quantity'] ?? 0);
            if ($quantity <= 0) {
                throw ApiException::make('RETURN_QUANTITY_REQUIRED', 'Jumlah retur harus lebih dari 0.', 422, ['lines.'.$i.'.quantity' => ['Jumlah retur harus lebih dari 0.']]);
            }
            $billLineId = (int) ($line['vendor_bill_line_id'] ?? 0);
            $receiptLineId = (int) ($line['goods_receipt_line_id'] ?? 0);
            if ($billLineId === 0 && $receiptLineId === 0) {
                throw ApiException::make('RETURN_SOURCE_REQUIRED', 'Retur harus dibuat dari tagihan pembelian atau penerimaan barang. Pilih dokumen sumbernya.', 422, ['lines.'.$i => ['Baris retur harus berasal dari dokumen sumber.']]);
            }

            if ($billLineId !== 0) {
                $source = VendorBillLine::query()->find($billLineId);
                if (! $source || $receipt !== null || ($bill !== null && $bill->id !== $source->vendor_bill_id)) {
                    throw ApiException::make('RETURN_SOURCE_MISMATCH', 'Semua baris retur harus berasal dari satu dokumen sumber yang sama.', 422, ['lines.'.$i => ['Baris bukan dari dokumen sumber yang sama.']]);
                }
                $bill ??= VendorBill::query()->findOrFail($source->vendor_bill_id);
                $factor = (float) $source->quantity > 0 ? $quantity / (float) $source->quantity : 0.0;
                $amounts = [
                    'unit_price' => (float) $source->unit_price,
                    'discount_amount' => round((float) $source->discount_amount * $factor, 2),
                    'tax_amount' => round((float) $source->tax_amount * $factor, 2),
                    'line_total' => round((float) $source->line_total * $factor, 2),
                ];
                $link = ['vendor_bill_line_id' => $source->id, 'goods_receipt_line_id' => null, 'source_line_type' => 'vendor_bill_line'];
            } else {
                $source = GoodsReceiptLine::query()->find($receiptLineId);
                if (! $source || $bill !== null || ($receipt !== null && $receipt->id !== $source->goods_receipt_id)) {
                    throw ApiException::make('RETURN_SOURCE_MISMATCH', 'Semua baris retur harus berasal dari satu dokumen sumber yang sama.', 422, ['lines.'.$i => ['Baris bukan dari dokumen sumber yang sama.']]);
                }
                $receipt ??= GoodsReceipt::query()->findOrFail($source->goods_receipt_id);
                // Penerimaan tidak membawa harga: retur dari penerimaan bernilai 0.
                $amounts = ['unit_price' => 0.0, 'discount_amount' => 0.0, 'tax_amount' => 0.0, 'line_total' => 0.0];
                $link = ['vendor_bill_line_id' => null, 'goods_receipt_line_id' => $source->id, 'source_line_type' => 'goods_receipt_line'];
            }

            $resolved[] = array_merge($amounts, $link, [
                'product_id' => $source->product_id,
                'product_code' => $source->product_code,
                'description' => $source->description,
                'quantity' => $quantity,
                'unit_id' => $source->unit_id,
                'warehouse_id' => $source->warehouse_id,
                'department_id' => $source->department_id,
                'project_id' => $source->project_id,
                'expense_account_id' => $source->expense_account_id ?? null,
                'source_line_id' => $source->id,
                'sort_order' => $line['sort_order'] ?? $source->sort_order ?? $i,
                'metadata' => $line['metadata'] ?? null,
            ]);
        }

        if ($resolved === []) {
            throw ApiException::make('RETURN_SOURCE_REQUIRED', 'Retur harus dibuat dari tagihan pembelian atau penerimaan barang. Pilih dokumen sumbernya.', 422);
        }

        if ($bill !== null) {
            $this->guardReturnableBill($bill);
            $data = array_merge($data, ['vendor_bill_id' => $bill->id, 'goods_receipt_id' => null, 'vendor_id' => $bill->vendor_id,
                'currency_code' => $bill->currency_code, 'exchange_rate' => $bill->exchange_rate,
                'source_type' => 'vendor_bill', 'source_id' => $bill->id, 'source_number' => $bill->bill_number, 'source_revision' => $bill->revision_no]);
        } else {
            $this->guardReturnableReceipt($receipt);
            $data = array_merge($data, ['vendor_bill_id' => null, 'goods_receipt_id' => $receipt->id, 'vendor_id' => $receipt->vendor_id,
                'source_type' => 'goods_receipt', 'source_id' => $receipt->id, 'source_number' => $receipt->receipt_number, 'source_revision' => $receipt->revision_no]);
        }

        return [$data, $resolved];
    }

    private function guardReturnableBill(VendorBill $bill): void
    {
        if (in_array((string) $bill->status, ['draft', 'approved', 'void', 'cancelled'], true)) {
            throw ApiException::make('RETURN_SOURCE_NOT_POSTED', 'Retur hanya bisa dibuat dari tagihan pembelian yang sudah diposting.', 422);
        }
    }

    private function guardReturnableReceipt(GoodsReceipt $receipt): void
    {
        if (! in_array((string) $receipt->status, ['received', 'partially_billed', 'billed'], true)) {
            throw ApiException::make('RETURN_SOURCE_NOT_POSTED', 'Retur hanya bisa dibuat dari penerimaan barang yang sudah diterima.', 422);
        }
    }

    private function validateReturnedQuantities(array $lines, ?PurchaseReturn $current = null): void
    {
        foreach ($lines as $i => $line) {
            if ($line['vendor_bill_line_id']) {
                $billLine = VendorBillLine::query()->findOrFail((int) $line['vendor_bill_line_id']);
                $currentQty = $current ? (float) $current->lines()->where('vendor_bill_line_id', $billLine->id)->sum('quantity') : 0.0;
                $remaining = max(0, (float) $billLine->quantity - (float) $billLine->returned_quantity + $currentQty);
                if ((float) $line['quantity'] > $remaining) {
                    throw ApiException::make('RETURN_QUANTITY_EXCEEDS_BILLED', 'Return quantity exceeds billed quantity.', 422, ['lines.'.$i.'.quantity' => ['Jumlah retur melebihi sisa yang bisa diretur (sisa '.rtrim(rtrim(number_format($remaining, 4, '.', ''), '0'), '.').').']]);
                }
            } if ($line['goods_receipt_line_id']) {
                $receiptLine = GoodsReceiptLine::query()->findOrFail((int) $line['goods_receipt_line_id']);
                $currentQty = $current ? (float) $current->lines()->where('goods_receipt_line_id', $receiptLine->id)->sum('quantity') : 0.0;
                $remaining = max(0, (float) $receiptLine->quantity - (float) $receiptLine->returned_quantity + $currentQty);
                if ((float) $line['quantity'] > $remaining) {
                    throw ApiException::make('RETURN_QUANTITY_EXCEEDS_RECEIVED', 'Return quantity exceeds received quantity.', 422, ['lines.'.$i.'.quantity' => ['Jumlah retur melebihi sisa yang bisa diretur (sisa '.rtrim(rtrim(number_format($remaining, 4, '.', ''), '0'), '.').').']]);
                }
            }
        }
    }

    private function totals(array $lines): array
    {
        $subtotal = array_sum(array_map(fn ($line) => (float) $line['quantity'] * (float) $line['unit_price'], $lines));
        $discount = array_sum(array_column($lines, 'discount_amount'));
        $tax = array_sum(array_column($lines, 'tax_amount'));
        $grand = array_sum(array_column($lines, 'line_total'));

        return ['subtotal_before_discount' => $subtotal, 'discount_total' => $discount, 'tax_total' => $tax, 'grand_total' => $grand];
    }

    private function updateBill(PurchaseReturn $return): void
    {
        if ($return->vendor_bill_id) {
            $bill = VendorBill::query()->lockForUpdate()->find($return->vendor_bill_id);
            if ($bill) {
                $bill->returned_amount = (float) $bill->returned_amount + (float) $return->grand_total;
                $bill->balance_due = max(0, (float) $bill->balance_due - (float) $return->grand_total);
                if ((float) $bill->balance_due <= 0) {
                    $bill->status = 'paid';
                } $bill->save();
            }
        } foreach ($return->lines as $line) {
            if ($line->vendor_bill_line_id && ($billLine = VendorBillLine::query()->find($line->vendor_bill_line_id))) {
                $billLine->returned_quantity = (float) $billLine->returned_quantity + (float) $line->quantity;
                $billLine->save();
            } if ($line->goods_receipt_line_id && ($receiptLine = GoodsReceiptLine::query()->find($line->goods_receipt_line_id))) {
                $receiptLine->returned_quantity = (float) $receiptLine->returned_quantity + (float) $line->quantity;
                $receiptLine->save();
            }
        }
    }

    private function restoreSource(PurchaseReturn $return): void
    {
        if ($return->vendor_bill_id && ($bill = VendorBill::query()->lockForUpdate()->find($return->vendor_bill_id)) && $bill->status !== 'void') {
            $bill->returned_amount = max(0, (float) $bill->returned_amount - (float) $return->grand_total);
            $maximumDue = round((float) $bill->grand_total - (float) $bill->returned_amount
                - (float) $bill->paid_amount - (float) $bill->settlement_discount_amount, 2);
            $bill->balance_due = max(0, min($maximumDue, round((float) $bill->balance_due + (float) $return->grand_total, 2)));
            $bill->status = $bill->balance_due <= 0 ? 'paid' : ($bill->paid_amount > 0 ? 'partially_paid' : 'posted');
            $bill->save();
        } foreach ($return->lines as $line) {
            if ($line->vendor_bill_line_id && ($billLine = VendorBillLine::query()->lockForUpdate()->find($line->vendor_bill_line_id))) {
                $billLine->returned_quantity = max(0, (float) $billLine->returned_quantity - (float) $line->quantity);
                $billLine->save();
            } if ($line->goods_receipt_line_id && ($receiptLine = GoodsReceiptLine::query()->lockForUpdate()->find($line->goods_receipt_line_id))) {
                $receiptLine->returned_quantity = max(0, (float) $receiptLine->returned_quantity - (float) $line->quantity);
                $receiptLine->save();
            }
        }
    }

    private function journal(PurchaseReturn $return): JournalEntry
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        } $journal = JournalEntry::query()->create(['journal_number' => $this->documentNumberService->generate($company, DocumentType::JOURNAL_ENTRY, (string) $return->return_date), 'journal_date' => $return->return_date, 'description' => 'Purchase return '.$return->return_number, 'status' => 'posted', 'revision_no' => 1, 'source_type' => 'purchase_return', 'source_id' => $return->id, 'source_number' => $return->return_number, 'source_revision' => $return->revision_no, 'source_module' => 'purchase', 'is_system_generated' => true, 'created_by' => auth()->id(), 'posted_by' => auth()->id(), 'posted_at' => now()]);
        $order = 1;
        $lines = [['account_id' => $this->returnPayableAccountId($return), 'description' => 'Accounts Payable', 'debit' => $return->grand_total, 'credit' => 0, 'line_order' => $order++]];
        foreach ($this->returnAccountGroups($return) as $group) {
            $lines[] = ['account_id' => $group['account_id'], 'description' => 'Purchase Return', 'debit' => 0, 'credit' => $group['amount'], 'line_order' => $order++];
        }
        if ((float) $return->tax_total > 0) {
            $lines[] = ['account_id' => $this->mapping('purchase.tax_input'), 'description' => 'Input Tax', 'debit' => 0, 'credit' => $return->tax_total, 'line_order' => $order++];
        } $journal->lines()->createMany($lines);

        return $journal->refresh();
    }

    /**
     * @return array<int,array{account_id:int,amount:float}>
     */
    private function returnAccountGroups(PurchaseReturn $return): array
    {
        $grouped = [];
        foreach ($return->lines as $line) {
            $accountId = $this->accountResolver->getPurchaseReturnAccountIdForLine($line);
            if ((int) $line->purchase_return_account_id !== $accountId) {
                $line->purchase_return_account_id = $accountId;
                $line->save();
            }
            $netAmount = (float) $line->line_total - (float) $line->tax_amount;
            $grouped[$accountId] = ($grouped[$accountId] ?? 0.0) + $netAmount;
        }

        return array_map(fn (int $accountId, float $amount): array => ['account_id' => $accountId, 'amount' => round($amount, 2)], array_keys($grouped), array_values($grouped));
    }

    private function returnPayableAccountId(PurchaseReturn $return): int
    {
        if ($return->vendor_bill_id && ($bill = VendorBill::query()->find($return->vendor_bill_id))) {
            return $this->accountResolver->resolveBillPayableAccountId($bill);
        } $vendor = $return->relationLoaded('vendor') ? $return->vendor : Contact::query()->find($return->vendor_id);
        if (! $vendor) {
            throw ApiException::make('VENDOR_NOT_FOUND', 'Vendor not found.', 422);
        }

        return $this->accountResolver->getPayableAccountId($vendor);
    }

    private function mapping(string $key): int
    {
        $mapping = AccountMapping::query()->where('mapping_key', $key)->where('is_active', true)->first();
        if (! $mapping?->account_id) {
            throw ApiException::make('ACCOUNT_MAPPING_MISSING', 'Required account mapping is missing: '.$key, 422);
        }

        return (int) $mapping->account_id;
    }

    private function guardDate(string $date, string $action = 'post'): void
    {
        $check = $this->dateGuardService->check($date, $action, 'purchase');
        if ($check->denied()) {
            $arr = $check->toArray();
            throw ApiException::make((string) $arr['code'], (string) $arr['message'], 422, (array) $arr['reasons'], (array) $arr['meta']);
        }
    }

    private function assertMapping(string $key): void
    {
        $mapping = AccountMapping::query()->where('mapping_key', $key)->where('is_active', true)->first();
        if (! $mapping?->account_id) {
            throw ApiException::make('MAPPING_REQUIRED', "Account mapping [{$key}] is required for this operation.", 422, ['account_mapping' => ["{$key} is not configured"]]);
        }
    }
}
