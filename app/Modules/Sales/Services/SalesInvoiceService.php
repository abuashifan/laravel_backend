<?php

namespace App\Modules\Sales\Services;

use App\Modules\Accounting\Support\SubsidiaryLines;
use App\Modules\Inventory\Services\InventorySalesIntegrationService;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\Sales\Models\CustomerDeposit;
use App\Modules\Sales\Models\CustomerDepositAllocation;
use App\Modules\Sales\Models\DeliveryOrder;
use App\Modules\Sales\Models\DeliveryOrderLine;
use App\Modules\Sales\Models\ProformaInvoice;
use App\Modules\Sales\Models\ProformaInvoiceLine;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesOrderLine;
use App\Modules\Sales\Models\SalesReceipt;
use App\Modules\Sales\Models\SalesReceiptLine;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Sales\Services\Concerns\HandlesSalesDocuments;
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
use App\Shared\TransactionLifecycle\ExternalReferenceCheck;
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

class SalesInvoiceService
{
    use AppliesListQuery;
    use HandlesSalesDocuments;
    use TracksDocumentHistory;

    /** `notes` ikut dicari (AR); `internal_notes` sengaja tidak -- lihat phase-2-sales.md. */
    protected array $listSearchable = ['invoice_number', 'external_reference', 'notes'];

    protected array $listSearchableRelations = ['customer' => ['name', 'contact_code']];

    protected string $listDateColumn = 'invoice_date';

    protected string $listStatusColumn = 'status';

    protected string $listAmountColumn = 'grand_total';

    protected array $listDefaultSort = ['invoice_date' => 'desc', 'id' => 'desc'];

    protected array $listSortable = ['invoice_number', 'invoice_date', 'due_date', 'status', 'created_at'];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DocumentNumberService $documentNumberService,
        private readonly SalesCalculationService $calculationService,
        private readonly PaymentTermDueDateService $paymentTermDueDateService,
        private readonly TransactionDateGuardService $dateGuardService,
        private readonly InventorySalesIntegrationService $inventoryIntegration,
        private readonly TransactionVoidEffectService $voidEffectService,
        private readonly SalesAccountResolverService $accountResolver,
        private readonly CustomerDepositService $depositService,
        private readonly ?AuditLogService $auditLogService = null,
    ) {}

    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator|Collection<int,SalesInvoice>
     */
    public function list(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = SalesInvoice::query()->where('from_journal', false)->with('customer', 'paymentTerm');

        if (! empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }

        return $this->applyListQuery($query, $filters);
    }

    public function find(int $id): SalesInvoice
    {
        return $this->withAvailableDepositSummary(SalesInvoice::query()->with('lines.product', 'customer', 'paymentTerm', 'salesOrder', 'deliveryOrder', 'proformaInvoice')->findOrFail($id));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{suppress_auto_post?: bool}  $options
     */
    public function create(array $data, array $options = []): SalesInvoice
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }

        $this->ensureCustomerExists((int) $data['customer_id']);
        $data = ExternalReferenceCheck::apply($data, new SalesInvoice, 'invoice_number', 'invoice_date', 'customer_id');
        app(BusinessReferenceValidator::class)->paymentTerm(isset($data['payment_term_id']) ? (int) $data['payment_term_id'] : null);
        $data = $this->paymentTermDueDateService->apply($data, 'invoice_date', (int) $data['customer_id']);
        OrderMovementGuard::assertCanBillFromOrder(OrderMovementGuard::SALES, $data);

        return DB::connection('tenant')->transaction(function () use ($company, $data, $options) {
            $lines = $this->normalizeLines((array) $data['lines'], fn (array $line): array => [
                'sales_order_line_id' => $line['sales_order_line_id'] ?? null,
                'delivery_order_line_id' => $line['delivery_order_line_id'] ?? null,
                'proforma_invoice_line_id' => $line['proforma_invoice_line_id'] ?? null,
            ]);
            $lines = $this->withDraftRevenueSnapshots($lines);
            $lines = app(TaxService::class)->applyToLines($lines, (bool) ($data['is_taxable'] ?? false), $data['invoice_date']);
            $totals = $this->calculationService->calculateDocument($lines, $data);
            $headerTotals = $totals;
            unset($headerTotals['lines']);
            $appliedDp = min((float) ($data['applied_down_payment_amount'] ?? 0), (float) $headerTotals['grand_total']);

            $invoice = SalesInvoice::query()->create(array_merge($this->guardedForHeader($data), $headerTotals, [
                'invoice_number' => trim((string) ($data['invoice_number'] ?? '')) !== ''
                    ? trim((string) $data['invoice_number'])
                    : $this->documentNumberService->generate($company, DocumentType::SALES_INVOICE, (string) $data['invoice_date']),
                'status' => 'draft',
                'untaxed_reason' => $this->untaxedReason($data['untaxed_reason'] ?? null, (bool) ($data['is_taxable'] ?? false), (float) $headerTotals['tax_total']),
                'applied_down_payment_amount' => $appliedDp,
                'paid_amount' => 0,
                'balance_due' => max(0, (float) $headerTotals['grand_total'] - $appliedDp),
                'created_by' => auth()->id(),
                'updated_by' => auth()->id(),
            ]));
            $invoice->lines()->createMany($totals['lines']);

            $invoice = $invoice->refresh()->load('lines', 'customer', 'paymentTerm');
            $this->auditSales($this->auditLogService, 'sales_invoice.created', 'sales', $invoice, 'invoice_number');

            // Fase 3 rencana impor data: importer selalu menghasilkan draft,
            // tidak pernah auto-post. Opsi suppress_auto_post digunakan oleh
            // SalesInvoiceImportCommitter. Jalur normal (controller) tidak
            // terpengaruh — default false mempertahankan perilaku yang ada.
            if ($this->shouldAutoPostOnCreateAccountingWorkflow() && ! ($options['suppress_auto_post'] ?? false)) {
                return $this->post($invoice);
            }

            return $this->withAvailableDepositSummary($invoice);
        });
    }

    /**
     * Edit faktur menurut mode lock/open (`TransactionPolicyService`).
     *
     * Draft diedit langsung. Di mode open, faktur yang sudah approved kembali
     * ke draft; yang sudah posted dibatalkan dulu efeknya (jurnal lama di-void
     * sebagai jejak audit, stok & alokasi DP dikembalikan), lalu diedit dan
     * diposting ulang dengan nomor yang sama.
     */
    public function update(SalesInvoice $invoice, array $data): SalesInvoice
    {
        SubsidiaryLines::assertOwnDocument($invoice);

        return DocumentLock::run($invoice, function () use ($invoice, $data): SalesInvoice {
            return $this->withDocumentHistory($invoice, fn (): SalesInvoice => $this->applyUpdate($invoice, $data));
        });
    }

    private function applyUpdate(SalesInvoice $invoice, array $data): SalesInvoice
    {
        $data = ExternalReferenceCheck::apply($data, $invoice, 'invoice_number', 'invoice_date', 'customer_id');
        // Nomor kosong berarti tidak diubah; nomor lama dipertahankan.
        if (trim((string) ($data['invoice_number'] ?? '')) === '') {
            unset($data['invoice_number']);
        }

        $this->changePolicy()->assertDocumentChange(
            TransactionPolicyService::CHANGE_EDIT,
            TransactionModule::SALES,
            (string) $invoice->status,
            $this->dependents($invoice),
            $invoice->invoice_date?->toDateString(),
            TransactionPolicyService::UNPOSTED_STATUSES,
        );

        if ($invoice->status === 'draft') {
            return $this->updateDraft($invoice, $data);
        }

        return DB::connection('tenant')->transaction(function () use ($invoice, $data) {
            $wasPosted = $invoice->status !== 'approved';
            $this->reopenToDraft($invoice, 'Diedit setelah '.($wasPosted ? 'posting' : 'approve').' (revisi '.((int) $invoice->revision_no + 1).')');
            $invoice = $this->updateDraft($invoice->refresh(), $data);

            // Dimuat ulang: hasil updateDraft membawa atribut tampilan
            // (ringkasan deposit) yang bukan kolom dan akan ikut tersimpan.
            return $wasPosted ? $this->repost(SalesInvoice::query()->findOrFail($invoice->id)) : $invoice;
        });
    }

    /**
     * Hapus faktur. Draft/approved belum berefek, jadi dihapus permanen; yang
     * sudah posted di-void lewat jalur void biasa lalu ditandai terhapus.
     */
    public function delete(SalesInvoice $invoice, ?string $reason = null): void
    {
        SubsidiaryLines::assertOwnDocument($invoice);

        DocumentLock::run($invoice, function () use ($invoice, $reason): void {
            $this->changePolicy()->assertDocumentChange(
                TransactionPolicyService::CHANGE_DELETE,
                TransactionModule::SALES,
                (string) $invoice->status,
                $this->dependents($invoice),
                $invoice->invoice_date?->toDateString(),
                TransactionPolicyService::UNPOSTED_STATUSES,
            );

            $reason = trim((string) $reason);

            if (in_array($invoice->status, ['draft', 'approved'], true)) {
                $this->auditSales($this->auditLogService, 'sales_invoice.deleted', 'sales', $invoice, 'invoice_number', ['reason' => $reason, 'permanent' => true]);
                $invoice->lines()->delete();
                $invoice->forceDelete();

                return;
            }

            $voided = $this->void($invoice, $reason !== '' ? $reason : 'Dihapus');
            $voided->deleted_by = auth()->id();
            $voided->delete_reason = $reason !== '' ? $reason : null;
            $voided->save();
            $voided->delete();
            $this->auditSales($this->auditLogService, 'sales_invoice.deleted', 'sales', $voided, 'invoice_number', ['reason' => $reason, 'permanent' => false]);
        });
    }

    /**
     * Transaksi lain yang masih bergantung pada faktur ini. Alokasi DP milik
     * faktur sendiri (dibuat saat posting) BUKAN dependensi -- ia ikut
     * dibatalkan dan dibuat ulang; alokasi deposit manual dari layar deposit
     * adalah transaksi lain.
     *
     * @return list<string>
     */
    public function dependents(SalesInvoice $invoice): array
    {
        $deps = app(TransactionDependents::class);

        $receiptIds = SalesReceiptLine::query()->where('sales_invoice_id', $invoice->id)->pluck('sales_receipt_id')
            ->merge(SalesReceipt::query()->where('sales_invoice_id', $invoice->id)->pluck('id'))
            ->unique()->all();
        $receipts = SalesReceipt::query()->whereIn('id', $receiptIds)->where('status', '!=', 'void')->pluck('receipt_number');
        $returns = SalesReturn::query()->where('sales_invoice_id', $invoice->id)->where('status', '!=', 'void')->pluck('return_number');
        $ownJournal = $invoice->deposit_allocation_journal_entry_id;
        $manualAllocationDepositIds = CustomerDepositAllocation::query()
            ->where('sales_invoice_id', $invoice->id)
            ->where('status', 'posted')
            ->when($ownJournal, fn ($q) => $q->where(fn ($w) => $w->whereNull('journal_entry_id')->orWhere('journal_entry_id', '!=', $ownJournal)))
            ->pluck('customer_deposit_id');
        $manualAllocations = CustomerDeposit::query()->whereIn('id', $manualAllocationDepositIds)->pluck('deposit_number');

        return array_merge(
            $deps->documents('penerimaan pembayaran', $receipts),
            $deps->documents('retur penjualan', $returns),
            $deps->documents('alokasi deposit pelanggan', $manualAllocations),
            SubsidiaryLines::settlementNumbers('sales_invoice_id', [(int) $invoice->id]),
        );
    }

    private function updateDraft(SalesInvoice $invoice, array $data): SalesInvoice
    {
        $data = $this->paymentTermDueDateService->apply(
            array_merge(['invoice_date' => $invoice->invoice_date?->toDateString()], $data),
            'invoice_date',
            (int) ($data['customer_id'] ?? $invoice->customer_id)
        );
        app(BusinessReferenceValidator::class)->paymentTerm(isset($data['payment_term_id']) ? (int) $data['payment_term_id'] : null);

        return DB::connection('tenant')->transaction(function () use ($invoice, $data) {
            $lines = $this->normalizeLines(isset($data['lines']) ? SourceLineLinks::keep((array) $data['lines'], $invoice->lines()->get()) : $invoice->lines()->get()->toArray(), fn (array $line): array => [
                'sales_order_line_id' => $line['sales_order_line_id'] ?? null,
                'delivery_order_line_id' => $line['delivery_order_line_id'] ?? null,
                'proforma_invoice_line_id' => $line['proforma_invoice_line_id'] ?? null,
                'revenue_account_id' => $line['revenue_account_id'] ?? null,
            ]);
            $lines = $this->withDraftRevenueSnapshots($lines);
            $lines = app(TaxService::class)->applyToLines($lines, (bool) ($data['is_taxable'] ?? $invoice->is_taxable), $data['invoice_date'] ?? $invoice->invoice_date);
            $totals = $this->calculationService->calculateDocument($lines, array_merge($invoice->toArray(), $data));
            $headerTotals = $totals;
            unset($headerTotals['lines']);
            $appliedDp = min((float) ($data['applied_down_payment_amount'] ?? $invoice->applied_down_payment_amount), (float) $headerTotals['grand_total']);

            $invoice->fill(array_merge($this->guardedForHeader($data), $headerTotals, [
                'untaxed_reason' => $this->untaxedReason(array_key_exists('untaxed_reason', $data) ? $data['untaxed_reason'] : $invoice->untaxed_reason, (bool) ($data['is_taxable'] ?? $invoice->is_taxable), (float) $headerTotals['tax_total']),
                'applied_down_payment_amount' => $appliedDp,
                'balance_due' => max(0, (float) $headerTotals['grand_total'] - $appliedDp - (float) $invoice->paid_amount),
                'updated_by' => auth()->id(),
                'revision_no' => (int) $invoice->revision_no + 1,
            ]));
            $invoice->save();
            $invoice->lines()->delete();
            $invoice->lines()->createMany($totals['lines']);

            return $this->withAvailableDepositSummary($invoice->refresh()->load('lines', 'customer', 'paymentTerm'));
        });
    }

    /** Alasan hanya berlaku untuk faktur yang memang tanpa PPN. */
    private function untaxedReason(?string $reason, bool $isTaxable, float $taxTotal): ?string
    {
        $reason = trim((string) $reason);

        return $reason === '' || $isTaxable || $taxTotal > 0 ? null : $reason;
    }

    /**
     * Mengisi alasan tanpa PPN pada faktur yang sudah jadi. Hanya keterangan: angka, jurnal, dan stok tidak
     * berubah, jadi tetap boleh setelah faktur diposting atau dibayar.
     */
    public function updateUntaxedReason(SalesInvoice $invoice, ?string $reason): SalesInvoice
    {
        SubsidiaryLines::assertOwnDocument($invoice);

        return DocumentLock::run($invoice, function () use ($invoice, $reason): SalesInvoice {
            if ($invoice->status === 'void' || $invoice->is_taxable || (float) $invoice->tax_total > 0) {
                throw ApiException::make('UNTAXED_REASON_NOT_APPLICABLE', 'Alasan hanya bisa diisi pada faktur tanpa PPN yang tidak dibatalkan.', 422);
            }
            $previous = $invoice->untaxed_reason;
            $invoice->untaxed_reason = $this->untaxedReason($reason, false, 0.0);
            $invoice->save();
            $this->auditSales($this->auditLogService, 'sales_invoice.untaxed_reason_updated', 'sales', $invoice, 'invoice_number', ['from' => $previous, 'to' => $invoice->untaxed_reason]);

            return $invoice;
        });
    }

    public function createFromSalesOrder(SalesOrder $order, array $overrides = []): SalesInvoice
    {
        return DocumentLock::run($order, function () use ($order, $overrides): SalesInvoice {
            $this->guardConvertibleSource($order->status, 'sales order');
            $order->loadMissing('lines');
            $lines = $this->salesOrderInvoiceLines($order, (array) ($overrides['lines'] ?? []));
            $data = array_merge([
                'invoice_date' => now()->toDateString(),
                'customer_id' => $order->customer_id,
                'customer_address' => $order->customer_address,
                'sales_order_id' => $order->id,
                'salesperson_id' => $order->salesperson_id,
                'currency_code' => $order->currency_code,
                'exchange_rate' => $order->exchange_rate,
                'is_taxable' => $order->is_taxable,
                'tax_included' => $order->tax_included,
                'header_discount_type' => $order->header_discount_type,
                'header_discount_value' => $order->header_discount_value,
                'source_type' => 'sales_order',
                'source_id' => $order->id,
                'source_number' => $order->order_number,
                'source_revision' => $order->revision_no,
                'lines' => $lines,
            ], $overrides, ['lines' => $lines]);

            if (! array_key_exists('applied_down_payment_amount', $data)) {
                $data['applied_down_payment_amount'] = min($this->availableDownPaymentForOrder($order), $this->previewGrandTotal($data));
            }

            return $this->create($data);
        });
    }

    public function createFromDeliveryOrder(DeliveryOrder $deliveryOrder, array $overrides = []): SalesInvoice
    {
        return DocumentLock::run($deliveryOrder, function () use ($deliveryOrder, $overrides): SalesInvoice {
            if (! in_array($deliveryOrder->status, ['delivered', 'partially_invoiced'], true)) {
                throw ApiException::make('DELIVERY_ORDER_NOT_DELIVERED', 'Only delivered delivery orders can be invoiced.', 422);
            }
            $deliveryOrder->loadMissing('lines');
            $lines = $this->deliveryOrderInvoiceLines($deliveryOrder, (array) ($overrides['lines'] ?? []));
            // Ada baris tanpa sumber harga: faktur tetap draft (tidak auto-post) supaya harganya bisa diisi dulu.
            $invoicedLineIds = array_column($lines, 'delivery_order_line_id');
            $hasUnpricedLine = $deliveryOrder->lines
                ->filter(fn (DeliveryOrderLine $line): bool => in_array($line->id, $invoicedLineIds, true))
                ->contains(fn (DeliveryOrderLine $line): bool => $this->deliveryLinePricingSource($line) === [null, null]);

            return $this->create(array_merge([
                'invoice_date' => now()->toDateString(),
                'customer_id' => $deliveryOrder->customer_id,
                'delivery_order_id' => $deliveryOrder->id,
                'sales_order_id' => $deliveryOrder->sales_order_id,
                'customer_address' => $deliveryOrder->shipping_address,
                ...$this->deliveryOrderTaxChoice($deliveryOrder),
                'source_type' => 'delivery_order',
                'source_id' => $deliveryOrder->id,
                'source_number' => $deliveryOrder->delivery_number,
                'source_revision' => $deliveryOrder->revision_no,
                'lines' => $lines,
            ], $overrides, ['lines' => $lines]), ['suppress_auto_post' => $hasUnpricedLine]);
        });
    }

    public function createFromProforma(ProformaInvoice $proforma, array $overrides = []): SalesInvoice
    {
        return DocumentLock::run($proforma, function () use ($proforma, $overrides): SalesInvoice {
            if (in_array($proforma->status, ['converted', 'cancelled'], true)) {
                throw ApiException::make('PROFORMA_NOT_CONVERTIBLE', 'Proforma invoice is not available for conversion.', 422);
            }
            $proforma->loadMissing('lines');

            return $this->create(array_merge([
                'invoice_date' => now()->toDateString(),
                'customer_id' => $proforma->customer_id,
                'customer_address' => $proforma->customer_address,
                'proforma_invoice_id' => $proforma->id,
                'sales_order_id' => $proforma->sales_order_id,
                'salesperson_id' => $proforma->salesperson_id,
                'currency_code' => $proforma->currency_code,
                'exchange_rate' => $proforma->exchange_rate,
                'is_taxable' => $proforma->is_taxable,
                'tax_included' => $proforma->tax_included,
                'header_discount_type' => $proforma->header_discount_type,
                'header_discount_value' => $proforma->header_discount_value,
                'source_type' => 'proforma_invoice',
                'source_id' => $proforma->id,
                'source_number' => $proforma->proforma_number,
                'source_revision' => $proforma->revision_no,
                'lines' => $proforma->lines->map(fn ($line) => array_merge($line->only([
                    'product_id', 'product_code', 'revenue_account_id', 'description', 'quantity', 'unit_id', 'unit_price',
                    'discount_type', 'discount_value', 'tax_id', 'tax_rate', 'warehouse_id',
                    'department_id', 'project_id', 'sort_order', 'metadata',
                ]), [
                    'proforma_invoice_line_id' => $line->id,
                    // Pesanan asalnya ikut dihitung sudah difaktur, supaya tidak bisa difaktur sekali lagi.
                    'sales_order_line_id' => $line->source_line_type === 'sales_order_line' ? $line->source_line_id : null,
                    'source_line_type' => 'proforma_invoice_line',
                    'source_line_id' => $line->id,
                ]))->toArray(),
            ], $overrides));
        });
    }

    public function approve(SalesInvoice $invoice): SalesInvoice
    {
        SubsidiaryLines::assertOwnDocument($invoice);

        return DocumentLock::run($invoice, function () use ($invoice): SalesInvoice {
            if ($invoice->status !== 'draft') {
                throw ApiException::make('INVALID_SALES_INVOICE_STATUS', 'Invalid sales invoice status transition.', 422);
            }
            $this->guardDate((string) $invoice->invoice_date);

            $invoice->status = 'approved';
            $invoice->approved_by = auth()->id();
            $invoice->approved_at = now();
            $invoice->save();

            return $invoice->refresh()->load('lines', 'customer');
        });
    }

    public function post(SalesInvoice $invoice, ?float $appliedDownPaymentAmount = null): SalesInvoice
    {
        SubsidiaryLines::assertOwnDocument($invoice);

        return DocumentLock::run($invoice, function () use ($invoice, $appliedDownPaymentAmount): SalesInvoice {
            if (! in_array($invoice->status, ['draft', 'approved'], true)) {
                throw ApiException::make('INVALID_SALES_INVOICE_STATUS', 'Invoice cannot be posted from current status.', 422);
            }
            $this->changePolicy()->assertApprovedBeforePost((string) $invoice->status);
            $this->guardDate((string) $invoice->invoice_date);

            if ((float) $invoice->tax_total > 0) {
                $this->assertMapping('sales.tax_output');
            }

            $invoice->load('lines', 'customer');
            DocumentLock::source(DeliveryOrder::class, $invoice->delivery_order_id, 'Pengiriman');
            $this->validateSourceRemainingQuantities($invoice);
            if (! $invoice->delivery_order_id) {
                OrderMovementGuard::assertNotMoved(OrderMovementGuard::SALES, (int) $invoice->id, $invoice->lines);
                $this->validateStockWarehousesForSalesLines($invoice->lines->toArray());
            }
            if ($appliedDownPaymentAmount !== null) {
                $invoice->applied_down_payment_amount = min($appliedDownPaymentAmount, (float) $invoice->grand_total);
            }

            $journal = $this->createInvoiceJournal($invoice);
            $invoice->journal_entry_id = $journal->id;

            if ((float) $invoice->applied_down_payment_amount > 0) {
                $allocationJournal = $this->applyAvailableDownPayment($invoice);
                $invoice->deposit_allocation_journal_entry_id = $allocationJournal?->id;
            }

            $invoice->paid_amount = (float) $invoice->applied_down_payment_amount;
            $invoice->balance_due = max(0, (float) $invoice->grand_total - (float) $invoice->paid_amount);
            $invoice->status = $invoice->balance_due <= 0 ? 'paid' : ((float) $invoice->paid_amount > 0 ? 'partially_paid' : 'posted');
            $invoice->posted_by = auth()->id();
            $invoice->posted_at = now();
            $invoice->save();

            $this->updateSourceProgress($invoice);
            $this->inventoryIntegration->createSalesOutFromSalesInvoice($invoice);
            $this->auditSales($this->auditLogService, 'sales_invoice.posted', 'sales', $invoice, 'invoice_number');

            return $this->withAvailableDepositSummary($invoice->refresh()->load('lines', 'customer'));
        });
    }

    public function void(SalesInvoice $invoice, ?string $reason = null): SalesInvoice
    {
        SubsidiaryLines::assertOwnDocument($invoice);

        return DocumentLock::run($invoice, function () use ($invoice, $reason): SalesInvoice {
            if ($invoice->status === 'void') {
                throw ApiException::make('SALES_INVOICE_ALREADY_VOID', 'Sales invoice already void.', 422);
            }
            $reason = $this->voidEffectService->requireReason($reason);
            if (! in_array($invoice->status, TransactionPolicyService::UNPOSTED_STATUSES, true)) {
                $this->guardDate((string) $invoice->invoice_date, 'void');
            }

            $receiptIds = SalesReceiptLine::query()->where('sales_invoice_id', $invoice->id)->select('sales_receipt_id');
            if (SalesReceipt::query()->where('status', 'posted')->where(fn ($q) => $q->where('sales_invoice_id', $invoice->id)->orWhereIn('id', $receiptIds))->exists()) {
                throw ApiException::make('SALES_INVOICE_HAS_RECEIPT', 'Void posted receipts before voiding this invoice.', 422);
            }
            if (SalesReturn::query()->where('sales_invoice_id', $invoice->id)->where('status', 'posted')->exists()) {
                throw ApiException::make('SALES_INVOICE_HAS_RETURN', 'Void posted returns before voiding this invoice.', 422);
            }

            [$journalIds, $movementIds] = $this->reversePostingEffects($invoice, $reason);

            $invoice->status = 'void';
            $invoice->voided_by = auth()->id();
            $invoice->voided_at = now();
            $invoice->void_reason = $reason;
            $invoice->save();

            $this->auditSales($this->auditLogService, 'sales_invoice.voided', 'sales', $invoice, 'invoice_number', [
                'reason' => $reason,
                'voided_journal_ids' => $journalIds,
                'reversed_stock_movement_ids' => $movementIds,
            ]);

            return $invoice->refresh()->load('lines', 'customer');
        });
    }

    /**
     * Batalkan seluruh efek posting faktur: jurnal (di-void, tetap tersimpan),
     * mutasi stok, alokasi DP, dan progres dokumen sumber. Dipakai bersama
     * oleh void dan edit-setelah-posting supaya keduanya membalik hal yang sama.
     *
     * @return array{0: array<int>, 1: array<int>}
     */
    private function reversePostingEffects(SalesInvoice $invoice, string $reason): array
    {
        // Draft/approved belum pernah diposting: tidak ada jurnal, stok, atau progres sumber yang perlu dibalik.
        // Tanpa penjaga ini, void faktur draft ikut mengurangi progres faktur lain dari pesanan yang sama.
        if (in_array($invoice->status, ['draft', 'approved'], true)) {
            return [[], []];
        }
        $invoice->load('lines', 'proformaInvoice');
        $journalIds = $this->voidEffectService->voidJournalsForSource('sales_invoice', (int) $invoice->id, $reason);
        $movementIds = $this->voidEffectService->voidStockMovementsForSource('sales_invoice', (int) $invoice->id, $reason);
        $this->reverseDepositAllocations($invoice, $reason);
        $this->restoreSourceProgress($invoice);

        return [$journalIds, $movementIds];
    }

    /**
     * Kembalikan faktur ke draft. Faktur posted dibalik efeknya lebih dulu;
     * faktur approved belum punya efek, jadi cukup statusnya.
     */
    private function reopenToDraft(SalesInvoice $invoice, string $reason): void
    {
        if ($invoice->status !== 'approved') {
            $this->guardDate((string) $invoice->invoice_date, 'void');
            $this->reversePostingEffects($invoice, $reason);
            $invoice->journal_entry_id = null;
            $invoice->deposit_allocation_journal_entry_id = null;
            $invoice->paid_amount = 0;
            $invoice->balance_due = max(0, (float) $invoice->grand_total - (float) $invoice->applied_down_payment_amount);
            $invoice->posted_by = null;
            $invoice->posted_at = null;
        }

        $invoice->status = 'draft';
        $invoice->approved_by = null;
        $invoice->approved_at = null;
        $invoice->save();

        $this->auditSales($this->auditLogService, 'sales_invoice.reopened', 'sales', $invoice, 'invoice_number', ['reason' => $reason]);
    }

    /** Posting ulang setelah diedit. Sudah pernah lolos approval, jadi tidak meminta approval lagi. */
    private function repost(SalesInvoice $invoice): SalesInvoice
    {
        if ($this->changePolicy()->approvalRequired()) {
            $invoice->status = 'approved';
            $invoice->save();
        }

        return $this->post($invoice);
    }

    private function changePolicy(): TransactionPolicyService
    {
        return app(TransactionPolicyService::class);
    }

    public function applyAvailableDownPayment(SalesInvoice $invoice): ?JournalEntry
    {
        if (! $invoice->sales_order_id || (float) $invoice->applied_down_payment_amount <= 0) {
            return null;
        }

        $remainingToApply = (float) $invoice->applied_down_payment_amount;
        $deposits = CustomerDeposit::query()
            ->where('sales_order_id', $invoice->sales_order_id)
            ->whereIn('status', ['posted', 'partially_allocated'])
            ->where('remaining_amount', '>', 0)
            ->orderBy('deposit_date')
            ->lockForUpdate()
            ->get();

        $used = [];
        $allocationDate = $invoice->invoice_date->toDateString();
        foreach ($deposits as $deposit) {
            if ($remainingToApply <= 0) {
                break;
            }
            $amount = min($remainingToApply, (float) $deposit->remaining_amount);
            $used[] = [$deposit, $amount];
            // Uang muka yang diterima setelah tanggal faktur baru bisa dipakai pada tanggal diterimanya.
            $allocationDate = max($allocationDate, $deposit->deposit_date->toDateString());
            $remainingToApply -= $amount;
        }

        if ($remainingToApply > 0.0001) {
            throw ApiException::make('CUSTOMER_DEPOSIT_INSUFFICIENT', 'Available customer deposit is insufficient.', 422);
        }

        $journal = $this->createDepositAllocationJournal($invoice, (float) $invoice->applied_down_payment_amount, $allocationDate);

        foreach ($used as [$deposit, $amount]) {
            CustomerDepositAllocation::query()->create([
                'customer_deposit_id' => $deposit->id,
                'sales_invoice_id' => $invoice->id,
                'allocation_date' => $allocationDate,
                'allocated_amount' => $amount,
                'journal_entry_id' => $journal->id,
                'status' => 'posted',
                'created_by' => auth()->id(),
            ]);

            $deposit->allocated_amount = (float) $deposit->allocated_amount + $amount;
            $deposit->remaining_amount = (float) $deposit->remaining_amount - $amount;
            $deposit->status = $deposit->remaining_amount <= 0 ? 'fully_allocated' : 'partially_allocated';
            $deposit->save();
        }

        return $journal;
    }

    private function createInvoiceJournal(SalesInvoice $invoice): JournalEntry
    {
        $ar = $this->accountResolver->resolveInvoiceReceivableAccountId($invoice);
        $revenueLines = $this->invoiceRevenueJournalLines($invoice);
        $tax = (float) $invoice->tax_total > 0 ? $this->requiredMapping('sales.tax_output') : null;

        $journal = $this->createJournal($invoice, 'Sales invoice '.$invoice->invoice_number);
        $lines = [
            ['account_id' => $ar, 'description' => 'Accounts Receivable', 'debit' => $invoice->grand_total, 'credit' => 0, 'line_order' => 1],
        ];
        foreach ($revenueLines as $line) {
            $lines[] = $line;
        }
        if ($tax && (float) $invoice->tax_total > 0) {
            $lines[] = ['account_id' => $tax, 'description' => 'Output Tax', 'debit' => 0, 'credit' => $invoice->tax_total, 'line_order' => count($lines) + 1];
        }
        $journal->lines()->createMany($lines);

        return $journal->refresh();
    }

    /**
     * @param  array<int,array<string,mixed>>  $lines
     * @return array<int,array<string,mixed>>
     */
    private function withDraftRevenueSnapshots(array $lines): array
    {
        return array_map(function (array $line): array {
            $line['revenue_account_id'] = $this->accountResolver->tryRevenueAccountIdForLine($line);
            $line['sales_discount_account_id'] = $this->accountResolver->tryDiscountAccountIdForLine($line);

            return $line;
        }, $lines);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function invoiceRevenueJournalLines(SalesInvoice $invoice): array
    {
        $revenueGrouped = [];
        $discountGrouped = [];
        foreach ($invoice->lines as $line) {
            $revenueAccountId = $this->accountResolver->getRevenueAccountIdForLine($line);
            $discountAccountId = (float) $line->discount_amount > 0.0
                ? $this->accountResolver->getDiscountAccountIdForLine($line)
                : $this->accountResolver->tryDiscountAccountIdForLine($line);
            if ((int) $line->revenue_account_id !== $revenueAccountId || (int) $line->sales_discount_account_id !== (int) $discountAccountId) {
                $line->revenue_account_id = $revenueAccountId;
                $line->sales_discount_account_id = $discountAccountId;
                $line->save();
            }

            // Kunci grouping komposit — bukan hanya akun. Tanpa dimensi di
            // kuncinya, `department_id` dan `project_id` yang sudah dibawa
            // `sales_invoice_lines` hilang tepat di langkah terakhir, dan Actual
            // Revenue per proyek selalu 0 (G11).
            $revenueKey = $this->dimensionKey($revenueAccountId, $line);
            $revenueGrouped[$revenueKey] = ($revenueGrouped[$revenueKey] ?? 0.0) + (float) $line->gross_amount;

            if ($discountAccountId !== null) {
                $discountKey = $this->dimensionKey((int) $discountAccountId, $line);
                $discountGrouped[$discountKey] = ($discountGrouped[$discountKey] ?? 0.0) + (float) $line->discount_amount;
            }
        }

        $totalDiscount = (float) $invoice->subtotal_before_discount - (float) $invoice->subtotal_after_discount;

        $revenueGrouped = $this->scaleGroupedAmounts($revenueGrouped, (float) $invoice->subtotal_before_discount);

        if ($totalDiscount > 0.0 && array_sum($discountGrouped) <= 0.0) {
            // Header-level discount with no line-level discount to attribute it to.
            // Diskon tingkat header tidak punya dimensi untuk diwarisi.
            $discountGrouped = [$this->dimensionKey($this->accountResolver->getDiscountAccountIdForLine([]), null) => $totalDiscount];
        }
        $discountGrouped = $totalDiscount > 0.0 ? $this->scaleGroupedAmounts($discountGrouped, $totalDiscount) : [];

        $order = 2;
        $lines = [];

        foreach ($revenueGrouped as $key => $amount) {
            $lines[] = $this->parseDimensionKey($key) + [
                'description' => 'Sales Revenue',
                'debit' => 0,
                'credit' => $amount,
                'line_order' => $order++,
            ];
        }

        foreach ($discountGrouped as $key => $amount) {
            if (abs($amount) < 0.005) {
                continue;
            }
            $lines[] = $this->parseDimensionKey($key) + [
                'description' => 'Sales Discount',
                'debit' => $amount,
                'credit' => 0,
                'line_order' => $order++,
            ];
        }

        return $lines;
    }

    /**
     * Kunci grouping baris jurnal: akun + dimensi. `$line` null untuk nominal
     * tingkat header yang tidak punya dimensi untuk diwarisi.
     */
    private function dimensionKey(int $accountId, mixed $line): string
    {
        return $accountId.'|'.($line?->department_id ?? '').'|'.($line?->project_id ?? '');
    }

    /**
     * @return array{account_id:int,department_id:?int,project_id:?int}
     */
    private function parseDimensionKey(string $key): array
    {
        [$accountId, $departmentId, $projectId] = explode('|', $key);

        return [
            'account_id' => (int) $accountId,
            'department_id' => $departmentId === '' ? null : (int) $departmentId,
            'project_id' => $projectId === '' ? null : (int) $projectId,
        ];
    }

    /**
     * Kuncinya bisa berupa id akun (int) maupun kunci komposit akun|dept|proyek
     * (string) — proses penskalaannya tidak peduli, ia hanya membagi rata selisih
     * pembulatan ke kunci terakhir.
     *
     * @param  array<array-key,float>  $grouped
     * @return array<array-key,float>
     */
    private function scaleGroupedAmounts(array $grouped, float $targetTotal): array
    {
        $baseTotal = array_sum($grouped);
        if ($baseTotal <= 0) {
            return $grouped;
        }

        $allocated = 0.0;
        $lastAccountId = array_key_last($grouped);
        foreach ($grouped as $accountId => $amount) {
            if ($accountId === $lastAccountId) {
                $grouped[$accountId] = round($targetTotal - $allocated, 2);

                continue;
            }
            $scaled = round($amount * ($targetTotal / $baseTotal), 2);
            $grouped[$accountId] = $scaled;
            $allocated += $scaled;
        }

        return $grouped;
    }

    private function createDepositAllocationJournal(SalesInvoice $invoice, float $amount, string $date): JournalEntry
    {
        $deposit = $this->requiredMapping('sales.customer_deposit');
        $ar = $this->accountResolver->resolveInvoiceReceivableAccountId($invoice);
        $journal = $this->createJournal($invoice, 'Apply customer deposit '.$invoice->invoice_number, $date);
        $journal->lines()->createMany([
            ['account_id' => $deposit, 'description' => 'Customer Deposit', 'debit' => $amount, 'credit' => 0, 'line_order' => 1],
            ['account_id' => $ar, 'description' => 'Accounts Receivable', 'debit' => 0, 'credit' => $amount, 'line_order' => 2],
        ]);

        return $journal->refresh();
    }

    private function createJournal(SalesInvoice $invoice, string $description, ?string $date = null): JournalEntry
    {
        $date ??= $invoice->invoice_date->toDateString();
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }

        return JournalEntry::query()->create([
            'journal_number' => $this->documentNumberService->generate($company, DocumentType::JOURNAL_ENTRY, $date),
            'journal_date' => $date,
            'description' => $description,
            'status' => 'posted',
            'revision_no' => 1,
            'source_type' => 'sales_invoice',
            'source_id' => $invoice->id,
            'source_number' => $invoice->invoice_number,
            'source_revision' => $invoice->revision_no,
            'source_module' => 'sales',
            'is_system_generated' => true,
            'is_obsolete' => false,
            'created_by' => auth()->id(),
            'posted_by' => auth()->id(),
            'posted_at' => now(),
        ]);
    }

    private function requiredMapping(string $key): int
    {
        return app(BusinessReferenceValidator::class)->accountMapping($key, $key === 'sales.tax_output' ? ['liability'] : null);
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

    private function updateSourceProgress(SalesInvoice $invoice): void
    {
        foreach ($invoice->lines as $line) {
            if ($line->sales_order_line_id) {
                $orderLine = SalesOrderLine::query()->find($line->sales_order_line_id);
                if ($orderLine) {
                    $orderLine->invoiced_quantity = (float) $orderLine->invoiced_quantity + (float) $line->quantity;
                    $orderLine->save();
                }
            }
            if ($line->delivery_order_line_id) {
                $deliveryLine = DeliveryOrderLine::query()->find($line->delivery_order_line_id);
                if ($deliveryLine) {
                    $deliveryLine->invoiced_quantity = (float) $deliveryLine->invoiced_quantity + (float) $line->quantity;
                    $deliveryLine->save();
                }
            }
        }

        $this->refreshInvoiceSourceStatuses($invoice);

        if ($invoice->proformaInvoice) {
            $invoice->proformaInvoice->status = 'converted';
            $invoice->proformaInvoice->converted_by = auth()->id();
            $invoice->proformaInvoice->converted_at = now();
            $invoice->proformaInvoice->save();
        }
    }

    private function restoreSourceProgress(SalesInvoice $invoice): void
    {
        foreach ($invoice->lines as $line) {
            if ($line->sales_order_line_id && ($orderLine = SalesOrderLine::query()->lockForUpdate()->find($line->sales_order_line_id))) {
                $orderLine->invoiced_quantity = max(0, (float) $orderLine->invoiced_quantity - (float) $line->quantity);
                $orderLine->save();
            }
            if ($line->delivery_order_line_id && ($deliveryLine = DeliveryOrderLine::query()->lockForUpdate()->find($line->delivery_order_line_id))) {
                $deliveryLine->invoiced_quantity = max(0, (float) $deliveryLine->invoiced_quantity - (float) $line->quantity);
                $deliveryLine->save();
            }
        }

        $this->refreshInvoiceSourceStatuses($invoice);

        if ($invoice->proformaInvoice && $invoice->proformaInvoice->status === 'converted') {
            $invoice->proformaInvoice->status = 'accepted';
            $invoice->proformaInvoice->save();
        }
    }

    private function reverseDepositAllocations(SalesInvoice $invoice, string $reason): void
    {
        $allocations = CustomerDepositAllocation::query()
            ->where('sales_invoice_id', $invoice->id)
            ->where('status', 'posted')
            ->get();

        foreach ($allocations as $allocation) {
            $deposit = CustomerDeposit::query()->lockForUpdate()->find($allocation->customer_deposit_id);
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
    }

    private function guardDate(string $date, string $action = 'post'): void
    {
        $check = $this->dateGuardService->check($date, $action, 'sales');
        if ($check->denied()) {
            $arr = $check->toArray();
            throw ApiException::make((string) $arr['code'], (string) $arr['message'], 422, (array) $arr['reasons'], (array) $arr['meta']);
        }
    }

    private function availableDownPaymentForOrder(SalesOrder $order): float
    {
        return (float) CustomerDeposit::query()
            ->where('sales_order_id', $order->id)
            ->whereIn('status', ['posted', 'partially_allocated'])
            ->sum('remaining_amount');
    }

    private function previewGrandTotal(array $data): float
    {
        $lines = $this->normalizeLines((array) $data['lines']);
        $lines = app(TaxService::class)->applyToLines($lines, (bool) ($data['is_taxable'] ?? false), $data['invoice_date']);
        $totals = $this->calculationService->calculateDocument($lines, $data);

        return (float) $totals['grand_total'];
    }

    private function salesOrderInvoiceLines(SalesOrder $order, array $requestedLines): array
    {
        $requested = collect($requestedLines)->keyBy(fn (array $line) => (string) ($line['sales_order_line_id'] ?? $line['source_line_id'] ?? ''));
        $lines = $order->lines->map(function ($line) use ($requested, $requestedLines): ?array {
            $remaining = max(0, (float) $line->quantity - (float) $line->invoiced_quantity);
            if ($remaining <= 0 || ($requestedLines !== [] && ! $requested->has((string) $line->id))) {
                return null;
            }
            $quantity = $requestedLines === [] ? $remaining : (float) ($requested->get((string) $line->id)['quantity'] ?? 0);
            if ($quantity <= 0 || $quantity > $remaining) {
                throw ApiException::make('INVOICE_QUANTITY_EXCEEDS_REMAINING', 'Jumlah di faktur melebihi sisa pesanan penjualan yang belum ditagih.', 422);
            }

            return array_merge($line->only([
                'product_id', 'product_code', 'description', 'unit_id', 'unit_price',
                'discount_type', 'discount_value', 'tax_id', 'tax_rate', 'warehouse_id',
                'department_id', 'project_id', 'sort_order', 'metadata',
            ]), [
                'quantity' => $quantity,
                'sales_order_line_id' => $line->id,
                'source_line_type' => 'sales_order_line',
                'source_line_id' => $line->id,
            ]);
        })->filter()->values()->toArray();

        if ($lines === []) {
            throw ApiException::make('SALES_ORDER_ALREADY_INVOICED', 'Sales order has no remaining quantity to invoice.', 422);
        }

        return $lines;
    }

    private function deliveryOrderInvoiceLines(DeliveryOrder $deliveryOrder, array $requestedLines): array
    {
        $requested = collect($requestedLines)->keyBy(fn (array $line) => (string) ($line['delivery_order_line_id'] ?? $line['source_line_id'] ?? ''));
        $lines = $deliveryOrder->lines->map(function ($line) use ($requested, $requestedLines): ?array {
            $remaining = max(0, (float) $line->quantity - (float) $line->invoiced_quantity);
            if ($remaining <= 0 || ($requestedLines !== [] && ! $requested->has((string) $line->id))) {
                return null;
            }
            $quantity = $requestedLines === [] ? $remaining : (float) ($requested->get((string) $line->id)['quantity'] ?? 0);
            if ($quantity <= 0 || $quantity > $remaining) {
                throw ApiException::make('INVOICE_QUANTITY_EXCEEDS_REMAINING', 'Jumlah di faktur melebihi sisa pengiriman yang belum ditagih.', 422);
            }
            // Pengiriman tanpa Pesanan/Faktur Sementara tidak punya harga: barisnya tetap
            // ditagih dengan harga 0 dan fakturnya tinggal diisi harganya (lihat createFromDeliveryOrder).
            [$orderLine, $proformaLine] = $this->deliveryLinePricingSource($line);

            return [
                'sales_order_line_id' => $line->sales_order_line_id,
                'delivery_order_line_id' => $line->id,
                'product_id' => $line->product_id,
                'product_code' => $line->product_code,
                'description' => $line->description,
                'quantity' => $quantity,
                'unit_id' => $line->unit_id,
                'unit_price' => $orderLine?->unit_price ?? $proformaLine?->unit_price ?? 0,
                'discount_type' => $orderLine?->discount_type ?? $proformaLine?->discount_type,
                'discount_value' => $orderLine?->discount_value ?? $proformaLine?->discount_value,
                'tax_id' => $orderLine?->tax_id ?? $proformaLine?->tax_id,
                'tax_rate' => $orderLine?->tax_rate ?? $proformaLine?->tax_rate,
                'warehouse_id' => $line->warehouse_id,
                'department_id' => $line->department_id,
                'project_id' => $line->project_id,
                'source_line_type' => 'delivery_order_line',
                'source_line_id' => $line->id,
                'sort_order' => $line->sort_order,
            ];
        })->filter()->values()->toArray();

        if ($lines === []) {
            throw ApiException::make('DELIVERY_ORDER_ALREADY_INVOICED', 'Delivery order has no remaining quantity to invoice.', 422);
        }

        return $lines;
    }

    /**
     * Pengiriman tidak menyimpan pilihan PPN; pilihannya ikut dokumen sumber harga barisnya.
     *
     * @return array{is_taxable: bool, tax_included: bool}
     */
    private function deliveryOrderTaxChoice(DeliveryOrder $deliveryOrder): array
    {
        foreach ($deliveryOrder->lines as $line) {
            [$orderLine, $proformaLine] = $this->deliveryLinePricingSource($line);
            $source = $orderLine ? SalesOrder::query()->find($orderLine->sales_order_id) : ($proformaLine ? ProformaInvoice::query()->find($proformaLine->proforma_invoice_id) : null);
            if ($source?->is_taxable) {
                return ['is_taxable' => true, 'tax_included' => (bool) $source->tax_included];
            }
        }

        return ['is_taxable' => false, 'tax_included' => false];
    }

    /**
     * Sumber harga baris pengiriman: baris Pesanan Penjualan, atau baris Faktur Sementara.
     *
     * @return array{0: SalesOrderLine|null, 1: ProformaInvoiceLine|null}
     */
    private function deliveryLinePricingSource(DeliveryOrderLine $line): array
    {
        $orderLine = $line->sales_order_line_id ? SalesOrderLine::query()->find($line->sales_order_line_id) : null;
        $proformaLine = ! $orderLine && $line->source_line_type === 'proforma_invoice_line' && $line->source_line_id
            ? ProformaInvoiceLine::query()->find($line->source_line_id)
            : null;

        return [$orderLine, $proformaLine];
    }

    private function validateSourceRemainingQuantities(SalesInvoice $invoice): void
    {
        foreach ($invoice->lines as $line) {
            if ($line->sales_order_line_id) {
                $source = SalesOrderLine::query()->lockForUpdate()->findOrFail($line->sales_order_line_id);
                if ((float) $line->quantity > (float) $source->quantity - (float) $source->invoiced_quantity) {
                    throw ApiException::make('INVOICE_QUANTITY_EXCEEDS_REMAINING', 'Jumlah di faktur melebihi sisa pesanan penjualan yang belum ditagih.', 422);
                }
            }
            if ($line->delivery_order_line_id) {
                $source = DeliveryOrderLine::query()->lockForUpdate()->findOrFail($line->delivery_order_line_id);
                if ((float) $line->quantity > (float) $source->quantity - (float) $source->invoiced_quantity) {
                    throw ApiException::make('INVOICE_QUANTITY_EXCEEDS_REMAINING', 'Jumlah di faktur melebihi sisa pengiriman yang belum ditagih.', 422);
                }
            }
        }
        if ($invoice->proforma_invoice_id && ProformaInvoice::query()->lockForUpdate()->findOrFail($invoice->proforma_invoice_id)->status === 'converted') {
            throw ApiException::make('PROFORMA_ALREADY_CONVERTED', 'Proforma invoice has already been converted.', 422);
        }
    }

    private function refreshInvoiceSourceStatuses(SalesInvoice $invoice): void
    {
        if ($invoice->sales_order_id && ($order = SalesOrder::query()->with('lines')->find($invoice->sales_order_id))) {
            $total = (float) $order->lines->sum('quantity');
            $invoiced = (float) $order->lines->sum('invoiced_quantity');
            if ($invoiced > 0) {
                $order->status = $invoiced >= $total ? 'invoiced' : 'partially_invoiced';
                $order->invoiced_amount = $order->lines->sum(fn ($line) => min((float) $line->invoiced_quantity, (float) $line->quantity) * (float) $line->unit_price);
                $order->save();
            } elseif (in_array($order->status, ['invoiced', 'partially_invoiced'], true)) {
                // Faktur terakhir hilang: kembali ke "terkirim" bila pengiriman masih ada, bukan langsung "confirmed".
                app(SalesOrderService::class)->settleProgressStatus($order);
            }
        }
        if ($invoice->delivery_order_id && ($delivery = DeliveryOrder::query()->with('lines')->find($invoice->delivery_order_id))) {
            $total = (float) $delivery->lines->sum('quantity');
            $invoiced = (float) $delivery->lines->sum('invoiced_quantity');
            if ($invoiced > 0) {
                $delivery->status = $invoiced >= $total ? 'invoiced' : 'partially_invoiced';
                $delivery->save();
            } elseif (in_array($delivery->status, ['invoiced', 'partially_invoiced'], true)) {
                $delivery->status = 'delivered';
                $delivery->save();
            }
        }
    }

    private function guardConvertibleSource(string $status, string $source): void
    {
        if (in_array($status, ['cancelled', 'void', 'closed'], true)) {
            throw ApiException::make('SOURCE_NOT_CONVERTIBLE', ucfirst($source).' is not available for conversion.', 422);
        }
    }

    private function withAvailableDepositSummary(SalesInvoice $invoice): SalesInvoice
    {
        if (! $invoice->customer_id) {
            return $invoice;
        }

        $invoice->setAttribute('available_deposit_summary', $this->depositService->availableForCustomer((int) $invoice->customer_id, [
            'sales_order_id' => $invoice->sales_order_id,
        ]));

        return $invoice;
    }

    /**
     * Posting massal faktur — satu per satu lewat post(), bukan operasi
     * massal di database. Setiap faktur tetap melewati penjaga periode,
     * pemeriksaan stok, dan penomoran yang sama dengan posting manual.
     *
     * Sebagian boleh berhasil. Faktur yang gagal diposting tetap draft,
     * dengan alasannya dilaporkan per faktur.
     *
     * @param  array<int, int>  $ids
     * @return array{posted_count: int, failed_count: int, results: array<int, array{id: int, invoice_number: string|null, status: string, error: string|null}>}
     */
    public function bulkPost(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $results = [];
        $postedCount = 0;
        $failedCount = 0;

        foreach ($ids as $id) {
            $invoice = SalesInvoice::query()->find($id);

            if (! $invoice instanceof SalesInvoice) {
                $failedCount++;
                $results[] = [
                    'id' => $id,
                    'invoice_number' => null,
                    'status' => 'failed',
                    'error' => 'Invoice tidak ditemukan.',
                ];

                continue;
            }

            try {
                $posted = $this->post($invoice);
                $postedCount++;
                $results[] = [
                    'id' => $posted->id,
                    'invoice_number' => $posted->invoice_number,
                    'status' => 'posted',
                    'error' => null,
                ];
            } catch (ApiException $e) {
                $failedCount++;
                $results[] = [
                    'id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'status' => 'failed',
                    'error' => $e->getMessage(),
                ];
            } catch (\Throwable $e) {
                $failedCount++;
                $results[] = [
                    'id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'status' => 'failed',
                    'error' => 'Gagal memposting faktur: '.$e->getMessage(),
                ];
            }
        }

        return [
            'posted_count' => $postedCount,
            'failed_count' => $failedCount,
            'results' => $results,
        ];
    }
}
