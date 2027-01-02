<?php

namespace App\Modules\Sales\Services;

use App\Modules\Accounting\Support\SubsidiaryLines;
use App\Modules\Inventory\Services\InventorySalesIntegrationService;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\Sales\Models\DeliveryOrder;
use App\Modules\Sales\Models\DeliveryOrderLine;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesInvoiceLine;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Sales\Models\SalesReturnRefund;
use App\Modules\Sales\Services\Concerns\HandlesSalesDocuments;
use App\Shared\Api\AppliesListQuery;
use App\Shared\Audit\AuditLogService;
use App\Shared\DocumentNumbering\DocumentNumberService;
use App\Shared\DocumentNumbering\DocumentType;
use App\Shared\Exceptions\ApiException;
use App\Shared\Tenant\TenantContext;
use App\Shared\TransactionLifecycle\ChangesTransactionDocuments;
use App\Shared\TransactionLifecycle\DocumentLock;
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

class SalesReturnService
{
    use AppliesListQuery;
    use ChangesTransactionDocuments;
    use HandlesSalesDocuments;
    use TracksDocumentHistory;

    protected array $listSearchable = ['return_number'];

    protected array $listSearchableRelations = ['customer' => ['name', 'contact_code']];

    protected string $listDateColumn = 'return_date';

    protected string $listStatusColumn = 'status';

    protected array $listDefaultSort = ['return_date' => 'desc', 'id' => 'desc'];

    protected array $listSortable = ['return_number', 'return_date', 'status', 'created_at'];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DocumentNumberService $documentNumberService,
        private readonly TransactionDateGuardService $dateGuardService,
        private readonly InventorySalesIntegrationService $inventoryIntegration,
        private readonly TransactionVoidEffectService $voidEffectService,
        private readonly SalesAccountResolverService $accountResolver,
        private readonly ?AuditLogService $auditLogService = null,
    ) {}

    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator|Collection<int,SalesReturn>
     */
    public function list(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = SalesReturn::query()->with('customer', 'salesInvoice');

        if (! empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }

        return $this->applyListQuery($query, $filters);
    }

    public function find(int $id): SalesReturn
    {
        $return = SalesReturn::query()->with('lines.product', 'customer', 'salesInvoice', 'deliveryOrder', 'refunds.cashBankAccount')->findOrFail($id);

        $summary = $this->refundSummary($return);

        return $return->setAttribute('refundable_amount', $summary['refundable_amount'])->setAttribute('refunded_amount', $summary['refunded_amount']);
    }

    /**
     * Uang yang masih harus dikembalikan ke pelanggan atas retur ini. Faktur yang sudah dibayar lebih besar
     * dari nilainya setelah retur (`dibayar + potongan + retur - total faktur`) berarti ada kelebihan bayar;
     * dikurangi pengembalian dana yang sudah dicatat untuk faktur itu, dan dibatasi nilai retur ini sendiri.
     *
     * @return array{refundable_amount: float, refunded_amount: float}
     */
    public function refundSummary(SalesReturn $return): array
    {
        $refunded = round((float) $return->refunds()->where('status', 'posted')->sum('amount'), 2);
        $invoice = $return->sales_invoice_id ? SalesInvoice::query()->find($return->sales_invoice_id) : null;
        if ($return->status !== 'posted' || $invoice === null) {
            return ['refundable_amount' => 0.0, 'refunded_amount' => $refunded];
        }

        $overpaid = max(0.0, (float) $invoice->paid_amount + (float) $invoice->settlement_discount_amount + (float) $invoice->withheld_amount + (float) $invoice->returned_amount - (float) $invoice->grand_total);
        // PPh yang dipotong pelanggan sudah disetor ke negara, bukan diterima kita, jadi tidak dikembalikan sebagai uang.
        $overpaid = min($overpaid, (float) $invoice->paid_amount + (float) $invoice->settlement_discount_amount);
        $invoiceRefunded = (float) SalesReturnRefund::query()->where('sales_invoice_id', $invoice->id)->where('status', 'posted')->sum('amount');
        $refundable = max(0.0, min((float) $return->grand_total - $refunded, $overpaid - $invoiceRefunded));

        return ['refundable_amount' => round($refundable, 2), 'refunded_amount' => $refunded];
    }

    /**
     * Catat uang yang dikembalikan ke pelanggan untuk retur yang sudah diposting dari faktur yang sudah dibayar.
     * Jurnal: Piutang di debit (menutup saldo kredit pelanggan), Kas/Bank di kredit.
     *
     * @param  array{refund_date: string, amount: numeric-string|float|int, cash_bank_account_id: int, notes?: string|null}  $data
     */
    public function refund(SalesReturn $return, array $data): SalesReturn
    {
        return DB::connection('tenant')->transaction(function () use ($return, $data): SalesReturn {
            $return = SalesReturn::query()->lockForUpdate()->findOrFail($return->id);
            if ($return->status !== 'posted') {
                throw ApiException::make('RETURN_NOT_POSTED', 'Pengembalian dana hanya bisa dicatat untuk retur yang sudah diposting.', 422);
            }
            if (! $return->sales_invoice_id) {
                throw ApiException::make('RETURN_REFUND_NOT_APPLICABLE', 'Retur dari pengiriman barang tidak bernilai uang, jadi tidak ada yang dikembalikan.', 422);
            }
            $invoice = SalesInvoice::query()->findOrFail($return->sales_invoice_id);
            $refundDate = (string) $data['refund_date'];
            $this->guardDate($refundDate);

            $cash = app(BusinessReferenceValidator::class)->account((int) $data['cash_bank_account_id'], ['asset']);
            if (! $cash->isCashBank()) {
                throw ApiException::make('CASH_BANK_ACCOUNT_NOT_VALID', 'Akun kas/bank tidak valid.', 422);
            }

            $amount = round((float) $data['amount'], 2);
            $max = $this->refundSummary($return)['refundable_amount'];
            if ($amount <= 0 || $amount > $max + 0.004) {
                throw ApiException::make('RETURN_REFUND_EXCEEDS_REFUNDABLE', 'Jumlah pengembalian dana melebihi sisa yang bisa dikembalikan ('.number_format($max, 2, ',', '.').').', 422, ['amount' => ['Maksimal '.number_format($max, 2, ',', '.').'.']]);
            }

            $refund = SalesReturnRefund::query()->create([
                'sales_return_id' => $return->id, 'sales_invoice_id' => $invoice->id, 'customer_id' => $return->customer_id,
                'refund_date' => $refundDate, 'amount' => $amount, 'cash_bank_account_id' => $cash->id,
                'status' => 'posted', 'notes' => $data['notes'] ?? null, 'created_by' => auth()->id(),
            ]);

            $company = $this->tenantContext->company();
            $journal = JournalEntry::query()->create([
                'journal_number' => $this->documentNumberService->generate($company, DocumentType::JOURNAL_ENTRY, $refundDate),
                'journal_date' => $refundDate, 'description' => 'Pengembalian dana retur penjualan '.$return->return_number,
                'status' => 'posted', 'revision_no' => 1, 'source_type' => 'sales_return_refund', 'source_id' => $refund->id,
                'source_number' => $return->return_number, 'source_revision' => 1, 'source_module' => 'sales',
                'is_system_generated' => true, 'created_by' => auth()->id(), 'posted_by' => auth()->id(), 'posted_at' => now(),
            ]);
            $journal->lines()->createMany([
                ['account_id' => $this->accountResolver->resolveInvoiceReceivableAccountId($invoice), 'description' => 'Accounts Receivable', 'debit' => $amount, 'credit' => 0, 'line_order' => 1],
                ['account_id' => $cash->id, 'description' => 'Cash/Bank', 'debit' => 0, 'credit' => $amount, 'line_order' => 2],
            ]);
            $refund->forceFill(['journal_entry_id' => $journal->id])->save();
            $this->auditSales($this->auditLogService, 'sales_return.refunded', 'sales', $return, 'return_number', ['amount' => $amount, 'refund_id' => $refund->id]);

            return $this->find($return->id);
        });
    }

    public function voidRefund(SalesReturn $return, int $refundId, ?string $reason): SalesReturn
    {
        $reason = $this->voidEffectService->requireReason($reason);

        return DB::connection('tenant')->transaction(function () use ($return, $refundId, $reason): SalesReturn {
            $refund = SalesReturnRefund::query()->lockForUpdate()->where('sales_return_id', $return->id)->findOrFail($refundId);
            if ($refund->status === 'void') {
                throw ApiException::make('RETURN_REFUND_ALREADY_VOID', 'Pengembalian dana ini sudah dibatalkan.', 422);
            }
            $this->guardDate((string) $refund->refund_date->toDateString(), 'void');
            $reconciled = app(TransactionDependents::class)->reconciledSource('sales_return_refund', (int) $refund->id);
            if ($reconciled !== []) {
                throw ApiException::make('TRANSACTION_HAS_DEPENDENCY', 'Batalkan rekonsiliasi bank sebelum membatalkan pengembalian dana ini.', 422, ['dependents' => $reconciled]);
            }
            $this->voidEffectService->voidJournalsForSource('sales_return_refund', (int) $refund->id, $reason);
            $refund->forceFill(['status' => 'void', 'voided_by' => auth()->id(), 'voided_at' => now(), 'void_reason' => $reason])->save();
            $this->auditSales($this->auditLogService, 'sales_return.refund_voided', 'sales', $return, 'return_number', ['amount' => (float) $refund->amount, 'refund_id' => $refund->id, 'reason' => $reason]);

            return $this->find($return->id);
        });
    }

    public function create(array $data): SalesReturn
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }
        [$data, $lines] = $this->resolveFromSource($data, (array) $data['lines']);
        $this->ensureCustomerExists((int) $data['customer_id']);
        $this->validateReturnedQuantities($lines);
        $totals = $this->totals($lines);

        return DB::connection('tenant')->transaction(function () use ($company, $data, $lines, $totals) {
            $return = SalesReturn::query()->create(array_merge($this->guardedForHeader($data), $totals, ['return_number' => $this->documentNumberService->generate($company, DocumentType::SALES_RETURN, (string) $data['return_date']), 'status' => 'draft', 'created_by' => auth()->id()]));
            $return->lines()->createMany($lines);
            $return = $return->refresh()->load('lines', 'customer', 'salesInvoice');

            return $this->shouldAutoPostOnCreateAccountingWorkflow() ? $this->post($return) : $return;
        });
    }

    private function updateDraft(SalesReturn $return, array $data): SalesReturn
    {
        [$data, $lines] = $this->resolveFromSource(
            array_merge(['sales_invoice_id' => $return->sales_invoice_id, 'delivery_order_id' => $return->delivery_order_id], $data),
            (array) ($data['lines'] ?? $return->lines()->get()->toArray()),
        );
        $this->validateReturnedQuantities($lines, $return);

        return DB::connection('tenant')->transaction(function () use ($return, $data, $lines) {
            $return->fill(array_merge($this->guardedForHeader($data), $this->totals($lines), ['revision_no' => (int) $return->revision_no + 1]))->save();
            $return->lines()->delete();
            $return->lines()->createMany($lines);

            return $return->refresh()->load('lines', 'customer', 'salesInvoice');
        });
    }

    /**
     * Retur dari faktur: tiap baris membawa sisa jumlah yang belum diretur. Harga, diskon, dan pajak
     * tidak dikirim dari sini; `create()` mengambilnya dari baris faktur.
     */
    public function createFromSalesInvoice(SalesInvoice $invoice, array $overrides = []): SalesReturn
    {
        SubsidiaryLines::assertOwnDocument($invoice);

        return DocumentLock::run($invoice, function () use ($invoice, $overrides): SalesReturn {
            $this->guardReturnableInvoice($invoice);
            $invoice->loadMissing('lines');
            $requested = collect((array) ($overrides['lines'] ?? []))->keyBy(fn (array $line) => (string) ($line['sales_invoice_line_id'] ?? $line['source_line_id'] ?? ''));
            $lines = $invoice->lines->map(function (SalesInvoiceLine $line) use ($requested): ?array {
                $remaining = max(0, (float) $line->quantity - (float) $line->returned_quantity);
                if ($remaining <= 0 || ($requested->isNotEmpty() && ! $requested->has((string) $line->id))) {
                    return null;
                }
                $quantity = $requested->isEmpty() ? $remaining : (float) ($requested->get((string) $line->id)['quantity'] ?? 0);
                if ($quantity <= 0 || $quantity > $remaining) {
                    throw ApiException::make('RETURN_QUANTITY_EXCEEDS_INVOICED', 'Return quantity exceeds invoiced quantity.', 422);
                }

                return ['sales_invoice_line_id' => $line->id, 'quantity' => $quantity];
            })->filter()->values()->all();
            if ($lines === []) {
                throw ApiException::make('SALES_INVOICE_FULLY_RETURNED', 'Faktur ini tidak punya sisa barang yang bisa diretur.', 422);
            }

            return $this->create(array_merge(['return_date' => now()->toDateString(), 'customer_id' => $invoice->customer_id, 'sales_invoice_id' => $invoice->id, 'currency_code' => $invoice->currency_code, 'exchange_rate' => $invoice->exchange_rate], $overrides, ['lines' => $lines]));
        });
    }

    public function createFromDeliveryOrder(DeliveryOrder $deliveryOrder, array $overrides = []): SalesReturn
    {
        return DocumentLock::run($deliveryOrder, function () use ($deliveryOrder, $overrides): SalesReturn {
            if (in_array((string) $deliveryOrder->status, ['cancelled', 'void', 'closed'], true)) {
                throw ApiException::make('SOURCE_NOT_CONVERTIBLE', 'Delivery order is not available for conversion.', 422);
            }
            $this->guardReturnableDelivery($deliveryOrder);

            $deliveryOrder->loadMissing('lines');
            $requested = collect((array) ($overrides['lines'] ?? []))->keyBy(fn (array $line) => (string) ($line['delivery_order_line_id'] ?? $line['source_line_id'] ?? ''));
            $lines = $deliveryOrder->lines->map(function (DeliveryOrderLine $line) use ($requested): ?array {
                $remaining = max(0, (float) $line->quantity - (float) $line->returned_quantity);
                if ($remaining <= 0 || ($requested->isNotEmpty() && ! $requested->has((string) $line->id))) {
                    return null;
                }
                $quantity = $requested->isEmpty() ? $remaining : (float) ($requested->get((string) $line->id)['quantity'] ?? 0);
                if ($quantity <= 0 || $quantity > $remaining) {
                    throw ApiException::make('RETURN_QUANTITY_EXCEEDS_DELIVERED', 'Return quantity exceeds delivered quantity.', 422);
                }

                return ['delivery_order_line_id' => $line->id, 'quantity' => $quantity];
            })->filter()->values()->all();
            if ($lines === []) {
                throw ApiException::make('DELIVERY_ORDER_FULLY_RETURNED', 'Pengiriman ini tidak punya sisa barang yang bisa diretur.', 422);
            }

            return $this->create(array_merge(['return_date' => now()->toDateString(), 'customer_id' => $deliveryOrder->customer_id, 'delivery_order_id' => $deliveryOrder->id], $overrides, ['lines' => $lines]));
        });
    }

    /**
     * Edit retur penjualan menurut mode lock/open (`TransactionPolicyService`).
     * Draft diedit langsung; yang approved kembali ke draft; yang sudah posted dibalik efeknya (jurnal di-void, stok & saldo faktur dikembalikan) lalu diposting ulang dengan nomor yang sama.
     */
    public function update(SalesReturn $return, array $data): SalesReturn
    {
        return DocumentLock::run($return, function () use ($return, $data): SalesReturn {
            return $this->withDocumentHistory($return, fn (): SalesReturn => $this->applyUpdate($return, $data));
        });
    }

    private function applyUpdate(SalesReturn $return, array $data): SalesReturn
    {
        $this->changePolicy()->assertDocumentChange(
            TransactionPolicyService::CHANGE_EDIT,
            TransactionModule::SALES,
            (string) $return->status,
            $this->dependents($return),
            $return->return_date?->toDateString(),
            TransactionPolicyService::UNPOSTED_STATUSES,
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

            // Sudah pernah lolos approval; posting ulang tidak meminta approval lagi.
            if ($this->changePolicy()->approvalRequired()) {
                $return->status = 'approved';
                $return->save();
            }

            return $this->post($return);
        });
    }

    /**
     * Hapus retur penjualan. Status tanpa efek dihapus permanen; yang sudah berefek
     * di-void lewat jalur void biasa lalu ditandai terhapus.
     */
    public function delete(SalesReturn $return, ?string $reason = null): void
    {
        DocumentLock::run($return, function () use ($return, $reason): void {
            $this->changePolicy()->assertDocumentChange(
                TransactionPolicyService::CHANGE_DELETE,
                TransactionModule::SALES,
                (string) $return->status,
                $this->dependents($return),
                $return->return_date?->toDateString(),
                TransactionPolicyService::UNPOSTED_STATUSES,
            );

            $reason = trim((string) $reason);

            if (in_array($return->status, ['draft', 'approved'], true)) {
                $this->auditSales($this->auditLogService, 'sales_return.deleted', 'sales', $return, 'return_number', ['reason' => $reason, 'permanent' => true]);
                if (method_exists($return, 'lines')) {
                    $return->lines()->delete();
                }
                $return->forceDelete();

                return;
            }

            $voided = $this->void($return, $this->deleteVoidReason($reason));
            $this->markVoidedDocumentDeleted($voided, $reason);
            $this->auditSales($this->auditLogService, 'sales_return.deleted', 'sales', $voided, 'return_number', ['reason' => $reason, 'permanent' => false]);
        });
    }

    /**
     * Transaksi lain yang masih bergantung pada retur penjualan ini.
     *
     * @return list<string>
     */
    public function dependents(SalesReturn $return): array
    {
        return app(TransactionDependents::class)->documents(
            'pengembalian dana',
            $return->refunds()->where('status', 'posted')->get()->map(fn (SalesReturnRefund $refund): string => number_format((float) $refund->amount, 2, ',', '.').' tgl '.$refund->refund_date->toDateString()),
        );
    }

    private function reopenToDraft(SalesReturn $return, string $reason): void
    {
        $this->guardDate((string) $return->return_date, 'void');
        $this->reversePostingEffects($return, $reason);
        $return->status = 'draft';
        $return->journal_entry_id = null;
        $return->posted_by = null;
        $return->posted_at = null;
        $return->save();
        $this->auditSales($this->auditLogService, 'sales_return.reopened', 'sales', $return, 'return_number', ['reason' => $reason]);
    }

    /**
     * Efek posting retur: jurnal (di-void, tetap tersimpan), mutasi stok, dan
     * saldo faktur. Dipakai bersama void & edit-setelah-posting.
     *
     * @return array{0: array<int>, 1: array<int>}
     */
    private function reversePostingEffects(SalesReturn $return, string $reason): array
    {
        $return->load('lines');
        $journalIds = $this->voidEffectService->voidJournalsForSource('sales_return', (int) $return->id, $reason);
        $movementIds = $this->voidEffectService->voidStockMovementsForSource('sales_return', (int) $return->id, $reason);
        if ($return->status === 'posted') {
            $this->restoreInvoice($return);
        }

        return [$journalIds, $movementIds];
    }

    public function approve(SalesReturn $return): SalesReturn
    {
        return DocumentLock::run($return, function () use ($return): SalesReturn {
            if ($return->status !== 'draft') {
                throw ApiException::make('INVALID_SALES_RETURN_STATUS', 'Invalid sales return status transition.', 422);
            }
            $this->guardDate((string) $return->return_date);

            $return->status = 'approved';
            $return->approved_by = auth()->id();
            $return->approved_at = now();
            $return->save();

            return $return->refresh()->load('lines');
        });
    }

    public function post(SalesReturn $return): SalesReturn
    {
        return DocumentLock::run($return, function () use ($return): SalesReturn {
            if (! in_array($return->status, ['draft', 'approved'], true)) {
                throw ApiException::make('INVALID_SALES_RETURN_STATUS', 'Sales return cannot be posted.', 422);
            }
            $this->changePolicy()->assertApprovedBeforePost((string) $return->status);
            $this->guardDate((string) $return->return_date);
            $this->assertMapping('sales.return');

            $return->load('lines');
            // Dua draft retur dari faktur yang sama bisa sama-sama lolos saat dibuat; cek lagi sebelum efeknya berlaku.
            DocumentLock::source(SalesInvoice::class, $return->sales_invoice_id, 'Faktur');
            DocumentLock::source(DeliveryOrder::class, $return->delivery_order_id, 'Pengiriman');
            $this->validateReturnedQuantities($return->lines->toArray());
            $journal = $this->journal($return);
            $return->journal_entry_id = $journal->id;
            $return->status = 'posted';
            $return->posted_by = auth()->id();
            $return->posted_at = now();
            $return->save();
            $this->inventoryIntegration->createSalesReturnIn($return);
            $this->updateInvoice($return);

            return $return->refresh()->load('lines', 'customer', 'salesInvoice');
        });
    }

    public function void(SalesReturn $return, ?string $reason = null): SalesReturn
    {
        return DocumentLock::run($return, function () use ($return, $reason): SalesReturn {
            if ($return->status === 'void') {
                throw ApiException::make('SALES_RETURN_ALREADY_VOID', 'Sales return already void.', 422);
            }
            $reason = $this->voidEffectService->requireReason($reason);
            if (! in_array($return->status, TransactionPolicyService::UNPOSTED_STATUSES, true)) {
                $this->guardDate((string) $return->return_date, 'void');
            }
            $refunds = $this->dependents($return);
            if ($refunds !== []) {
                throw ApiException::make('TRANSACTION_HAS_DEPENDENCY', 'Batalkan pengembalian dana retur ini lebih dulu.', 422, ['dependents' => $refunds]);
            }

            [$journalIds, $movementIds] = $this->reversePostingEffects($return, $reason);
            $return->status = 'void';
            $return->voided_by = auth()->id();
            $return->voided_at = now();
            $return->void_reason = $reason;
            $return->save();
            $this->auditSales($this->auditLogService, 'sales_return.voided', 'sales', $return, 'return_number', ['reason' => $reason, 'voided_journal_ids' => $journalIds, 'reversed_stock_movement_ids' => $movementIds]);

            return $return->refresh();
        });
    }

    /**
     * Retur selalu berasal dari satu faktur penjualan atau satu pengiriman barang. Header (pelanggan,
     * dokumen sumber) dan setiap baris (produk, satuan, gudang, harga, diskon, pajak) diambil dari dokumen
     * sumber; yang boleh ditentukan pengguna hanya jumlah yang diretur. Harga dari klien diabaikan supaya
     * nilai retur tidak bisa berbeda dari faktur.
     *
     * @param  array<string,mixed>  $data
     * @param  array<int,array<string,mixed>>  $lines
     * @return array{0: array<string,mixed>, 1: array<int,array<string,mixed>>}
     */
    private function resolveFromSource(array $data, array $lines): array
    {
        $invoice = null;
        $delivery = null;
        $resolved = [];

        foreach (array_values($lines) as $i => $line) {
            $errorKey = 'lines.'.$i.'.quantity';
            $quantity = (float) ($line['quantity'] ?? 0);
            if ($quantity <= 0) {
                throw ApiException::make('RETURN_QUANTITY_REQUIRED', 'Jumlah retur harus lebih dari 0.', 422, [$errorKey => ['Jumlah retur harus lebih dari 0.']]);
            }
            $invoiceLineId = (int) ($line['sales_invoice_line_id'] ?? 0);
            $deliveryLineId = (int) ($line['delivery_order_line_id'] ?? 0);
            if ($invoiceLineId === 0 && $deliveryLineId === 0) {
                throw ApiException::make('RETURN_SOURCE_REQUIRED', 'Retur harus dibuat dari faktur penjualan atau pengiriman barang. Pilih dokumen sumbernya.', 422, ['lines.'.$i => ['Baris retur harus berasal dari dokumen sumber.']]);
            }

            if ($invoiceLineId !== 0) {
                $source = SalesInvoiceLine::query()->find($invoiceLineId);
                if (! $source || $delivery !== null || ($invoice !== null && $invoice->id !== $source->sales_invoice_id)) {
                    throw ApiException::make('RETURN_SOURCE_MISMATCH', 'Semua baris retur harus berasal dari satu dokumen sumber yang sama.', 422, ['lines.'.$i => ['Baris bukan dari dokumen sumber yang sama.']]);
                }
                $invoice ??= SalesInvoice::query()->findOrFail($source->sales_invoice_id);
                $factor = (float) $source->quantity > 0 ? $quantity / (float) $source->quantity : 0.0;
                $amounts = [
                    'unit_price' => (float) $source->unit_price,
                    'discount_amount' => round((float) $source->discount_amount * $factor, 2),
                    'tax_amount' => round((float) $source->tax_amount * $factor, 2),
                    'line_total' => round((float) $source->line_total * $factor, 2),
                ];
                $link = ['sales_invoice_line_id' => $source->id, 'delivery_order_line_id' => null, 'source_line_type' => 'sales_invoice_line'];
            } else {
                $source = DeliveryOrderLine::query()->find($deliveryLineId);
                if (! $source || $invoice !== null || ($delivery !== null && $delivery->id !== $source->delivery_order_id)) {
                    throw ApiException::make('RETURN_SOURCE_MISMATCH', 'Semua baris retur harus berasal dari satu dokumen sumber yang sama.', 422, ['lines.'.$i => ['Baris bukan dari dokumen sumber yang sama.']]);
                }
                $delivery ??= DeliveryOrder::query()->findOrFail($source->delivery_order_id);
                // Pengiriman tidak membawa harga: retur dari pengiriman bernilai 0.
                $amounts = ['unit_price' => 0.0, 'discount_amount' => 0.0, 'tax_amount' => 0.0, 'line_total' => 0.0];
                $link = ['sales_invoice_line_id' => null, 'delivery_order_line_id' => $source->id, 'source_line_type' => 'delivery_order_line'];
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
                'source_line_id' => $source->id,
                'sort_order' => $line['sort_order'] ?? $source->sort_order ?? $i,
                'metadata' => $line['metadata'] ?? null,
            ]);
        }

        if ($resolved === []) {
            throw ApiException::make('RETURN_SOURCE_REQUIRED', 'Retur harus dibuat dari faktur penjualan atau pengiriman barang. Pilih dokumen sumbernya.', 422);
        }

        if ($invoice !== null) {
            $this->guardReturnableInvoice($invoice);
            $data = array_merge($data, ['sales_invoice_id' => $invoice->id, 'delivery_order_id' => null, 'customer_id' => $invoice->customer_id,
                'currency_code' => $invoice->currency_code, 'exchange_rate' => $invoice->exchange_rate,
                'source_type' => 'sales_invoice', 'source_id' => $invoice->id, 'source_number' => $invoice->invoice_number, 'source_revision' => $invoice->revision_no]);
        } else {
            $this->guardReturnableDelivery($delivery);
            $data = array_merge($data, ['sales_invoice_id' => null, 'delivery_order_id' => $delivery->id, 'customer_id' => $delivery->customer_id,
                'source_type' => 'delivery_order', 'source_id' => $delivery->id, 'source_number' => $delivery->delivery_number, 'source_revision' => $delivery->revision_no]);
        }

        return [$data, $resolved];
    }

    private function guardReturnableInvoice(SalesInvoice $invoice): void
    {
        if (in_array((string) $invoice->status, ['draft', 'approved', 'void', 'cancelled'], true)) {
            throw ApiException::make('RETURN_SOURCE_NOT_POSTED', 'Retur hanya bisa dibuat dari faktur penjualan yang sudah diposting.', 422);
        }
    }

    private function guardReturnableDelivery(DeliveryOrder $delivery): void
    {
        if (! in_array((string) $delivery->status, ['shipped', 'delivered', 'partially_invoiced', 'invoiced'], true)) {
            throw ApiException::make('RETURN_SOURCE_NOT_POSTED', 'Retur hanya bisa dibuat dari pengiriman barang yang sudah dikirim.', 422);
        }
    }

    private function validateReturnedQuantities(array $lines, ?SalesReturn $current = null): void
    {
        foreach ($lines as $i => $line) {
            if ($line['sales_invoice_line_id']) {
                $invoiceLine = SalesInvoiceLine::query()->lockForUpdate()->findOrFail((int) $line['sales_invoice_line_id']);
                $currentQty = $current ? (float) $current->lines()->where('sales_invoice_line_id', $invoiceLine->id)->sum('quantity') : 0.0;
                $remaining = max(0, (float) $invoiceLine->quantity - (float) $invoiceLine->returned_quantity + $currentQty);
                if ((float) $line['quantity'] > $remaining) {
                    throw ApiException::make('RETURN_QUANTITY_EXCEEDS_INVOICED', 'Return quantity exceeds invoiced quantity.', 422, ['lines.'.$i.'.quantity' => ['Jumlah retur melebihi sisa yang bisa diretur (sisa '.rtrim(rtrim(number_format($remaining, 4, '.', ''), '0'), '.').').']]);
                }
            } if ($line['delivery_order_line_id']) {
                $deliveryLine = DeliveryOrderLine::query()->lockForUpdate()->findOrFail((int) $line['delivery_order_line_id']);
                $currentQty = $current ? (float) $current->lines()->where('delivery_order_line_id', $deliveryLine->id)->sum('quantity') : 0.0;
                $remaining = max(0, (float) $deliveryLine->quantity - (float) $deliveryLine->returned_quantity + $currentQty);
                if ((float) $line['quantity'] > $remaining) {
                    throw ApiException::make('RETURN_QUANTITY_EXCEEDS_DELIVERED', 'Return quantity exceeds delivered quantity.', 422, ['lines.'.$i.'.quantity' => ['Jumlah retur melebihi sisa yang bisa diretur (sisa '.rtrim(rtrim(number_format($remaining, 4, '.', ''), '0'), '.').').']]);
                }
            }
        }
    }

    private function totals(array $lines): array
    {
        $discount = array_sum(array_column($lines, 'discount_amount'));
        $tax = array_sum(array_column($lines, 'tax_amount'));
        $grand = array_sum(array_column($lines, 'line_total'));
        // Dari total baris, bukan harga x jumlah: PPN bisa sudah termasuk di dalam harga.
        $subtotal = round($grand - $tax + $discount, 2);

        return ['subtotal_before_discount' => $subtotal, 'discount_total' => $discount, 'tax_total' => $tax, 'grand_total' => $grand];
    }

    private function updateInvoice(SalesReturn $return): void
    {
        if ($return->sales_invoice_id) {
            $invoice = SalesInvoice::query()->lockForUpdate()->find($return->sales_invoice_id);
            if ($invoice) {
                $invoice->returned_amount = (float) $invoice->returned_amount + (float) $return->grand_total;
                $invoice->balance_due = max(0, (float) $invoice->balance_due - (float) $return->grand_total);

                if ((float) $invoice->balance_due <= 0) {
                    $invoice->status = (float) $invoice->paid_amount > 0 ? 'paid' : 'returned';
                }

                $invoice->save();
            }
        }

        foreach ($return->lines as $line) {
            if ($line->sales_invoice_line_id) {
                $invoiceLine = SalesInvoiceLine::query()->find($line->sales_invoice_line_id);
                if ($invoiceLine) {
                    $invoiceLine->returned_quantity = (float) $invoiceLine->returned_quantity + (float) $line->quantity;
                    $invoiceLine->save();
                }
            }
            if ($line->delivery_order_line_id) {
                $deliveryLine = DeliveryOrderLine::query()->lockForUpdate()->find($line->delivery_order_line_id);
                if ($deliveryLine) {
                    $deliveryLine->returned_quantity = (float) $deliveryLine->returned_quantity + (float) $line->quantity;
                    $deliveryLine->save();
                }
            }
        }
    }

    private function restoreInvoice(SalesReturn $return): void
    {
        if ($return->sales_invoice_id && ($invoice = SalesInvoice::query()->lockForUpdate()->find($return->sales_invoice_id)) && $invoice->status !== 'void') {
            $invoice->returned_amount = max(0, (float) $invoice->returned_amount - (float) $return->grand_total);
            $maximumDue = round((float) $invoice->grand_total - (float) $invoice->returned_amount
                - (float) $invoice->paid_amount - (float) $invoice->settlement_discount_amount - (float) $invoice->withheld_amount, 2);
            $invoice->balance_due = max(0, min($maximumDue, round((float) $invoice->balance_due + (float) $return->grand_total, 2)));
            if ($invoice->balance_due > 0) {
                $invoice->status = $invoice->paid_amount > 0 ? 'partially_paid' : 'posted';
            }
            $invoice->save();
        } foreach ($return->lines as $line) {
            if ($line->sales_invoice_line_id && ($invoiceLine = SalesInvoiceLine::query()->lockForUpdate()->find($line->sales_invoice_line_id))) {
                $invoiceLine->returned_quantity = max(0, (float) $invoiceLine->returned_quantity - (float) $line->quantity);
                $invoiceLine->save();
            } if ($line->delivery_order_line_id && ($deliveryLine = DeliveryOrderLine::query()->lockForUpdate()->find($line->delivery_order_line_id))) {
                $deliveryLine->returned_quantity = max(0, (float) $deliveryLine->returned_quantity - (float) $line->quantity);
                $deliveryLine->save();
            }
        }
    }

    private function journal(SalesReturn $return): JournalEntry
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        } $journal = JournalEntry::query()->create(['journal_number' => $this->documentNumberService->generate($company, DocumentType::JOURNAL_ENTRY, (string) $return->return_date), 'journal_date' => $return->return_date, 'description' => 'Sales return '.$return->return_number, 'status' => 'posted', 'revision_no' => 1, 'source_type' => 'sales_return', 'source_id' => $return->id, 'source_number' => $return->return_number, 'source_revision' => $return->revision_no, 'source_module' => 'sales', 'is_system_generated' => true, 'created_by' => auth()->id(), 'posted_by' => auth()->id(), 'posted_at' => now()]);
        $order = 1;
        $lines = array_map(function (array $group) use (&$order): array {
            return ['account_id' => $group['account_id'], 'description' => 'Sales Return', 'debit' => $group['amount'], 'credit' => 0, 'line_order' => $order++];
        }, $this->returnAccountGroups($return));
        if ((float) $return->tax_total > 0) {
            $lines[] = ['account_id' => $this->mapping('sales.tax_output'), 'description' => 'Output Tax', 'debit' => $return->tax_total, 'credit' => 0, 'line_order' => $order++];
        }
        if ($return->sales_invoice_id) {
            $ar = $this->accountResolver->resolveInvoiceReceivableAccountId(SalesInvoice::query()->findOrFail((int) $return->sales_invoice_id));
            $lines[] = ['account_id' => $ar, 'description' => 'Accounts Receivable', 'debit' => 0, 'credit' => $return->grand_total, 'line_order' => $order++];
        } elseif (! $return->delivery_order_id && (float) $return->grand_total > 0) {
            // Retur manual (tanpa invoice maupun DO) yang bernilai = nota kredit
            // pelanggan. Sebelumnya baris kredit dilewati sehingga jurnal posted
            // tidak seimbang. Retur dari DO yang belum ditagih bernilai nol dan
            // memang tidak menyentuh piutang.
            $lines[] = ['account_id' => $this->mapping('sales.accounts_receivable'), 'description' => 'Accounts Receivable', 'debit' => 0, 'credit' => $return->grand_total, 'line_order' => $order++];
        }
        $journal->lines()->createMany($lines);

        return $journal->refresh();
    }

    /**
     * @return array<int,array{account_id:int,amount:float}>
     */
    private function returnAccountGroups(SalesReturn $return): array
    {
        $grouped = [];
        foreach ($return->lines as $line) {
            $accountId = $this->accountResolver->getReturnAccountIdForLine($line);
            if ((int) $line->sales_return_account_id !== $accountId) {
                $line->sales_return_account_id = $accountId;
                $line->save();
            }
            $netAmount = (float) $line->line_total - (float) $line->tax_amount;
            $grouped[$accountId] = ($grouped[$accountId] ?? 0.0) + $netAmount;
        }

        return array_map(fn (int $accountId, float $amount): array => ['account_id' => $accountId, 'amount' => round($amount, 2)], array_keys($grouped), array_values($grouped));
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
        $check = $this->dateGuardService->check($date, $action, 'sales');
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
