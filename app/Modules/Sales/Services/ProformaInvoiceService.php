<?php

namespace App\Modules\Sales\Services;

use App\Modules\Sales\Models\ProformaInvoice;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesQuotation;
use App\Modules\Sales\Services\Concerns\HandlesSalesDocuments;
use App\Modules\Settings\Services\TaxService;
use App\Shared\Api\AppliesListQuery;
use App\Shared\Audit\AuditLogService;
use App\Shared\DocumentNumbering\DocumentNumberService;
use App\Shared\DocumentNumbering\DocumentType;
use App\Shared\Exceptions\ApiException;
use App\Shared\SourceDocument\SourceLineLinks;
use App\Shared\Tenant\TenantContext;
use App\Shared\TransactionLifecycle\ChangesTransactionDocuments;
use App\Shared\TransactionLifecycle\DocumentLock;
use App\Shared\TransactionLifecycle\TransactionDependents;
use App\Shared\TransactionLifecycle\TransactionModule;
use App\Shared\TransactionLifecycle\TransactionPolicyService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class ProformaInvoiceService
{
    use AppliesListQuery;
    use ChangesTransactionDocuments;
    use HandlesSalesDocuments;

    protected array $listSearchable = ['proforma_number'];

    protected array $listSearchableRelations = ['customer' => ['name', 'contact_code']];

    protected string $listDateColumn = 'proforma_date';

    protected string $listStatusColumn = 'status';

    protected array $listDefaultSort = ['proforma_date' => 'desc', 'id' => 'desc'];

    protected array $listSortable = ['proforma_number', 'proforma_date', 'status', 'created_at'];

    public function __construct(private readonly TenantContext $tenantContext, private readonly DocumentNumberService $documentNumberService, private readonly SalesCalculationService $calculationService, private readonly ?AuditLogService $auditLogService = null) {}

    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator|Collection<int,ProformaInvoice>
     */
    public function list(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = ProformaInvoice::query()->with('customer');

        if (! empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }

        return $this->applyListQuery($query, $filters);
    }

    public function find(int $id): ProformaInvoice
    {
        return ProformaInvoice::query()->with('lines.product', 'customer', 'quotation', 'salesOrder')->findOrFail($id);
    }

    public function create(array $data): ProformaInvoice
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        } $this->ensureCustomerExists((int) $data['customer_id']);

        return DB::connection('tenant')->transaction(function () use ($company, $data) {
            $lines = $this->normalizeLines((array) $data['lines']);
            $lines = app(TaxService::class)->applyToLines($lines, (bool) ($data['is_taxable'] ?? false), $data['proforma_date']);
            $totals = $this->calculationService->calculateDocument($lines, $data);
            $headerTotals = $totals;
            unset($headerTotals['lines']);
            $proforma = ProformaInvoice::query()->create(array_merge($this->guardedForHeader($data), $headerTotals, ['proforma_number' => $this->documentNumberService->generate($company, DocumentType::PROFORMA_INVOICE, (string) $data['proforma_date']), 'status' => 'draft', 'created_by' => auth()->id(), 'updated_by' => auth()->id()]));
            $proforma->lines()->createMany($totals['lines']);

            return $proforma->refresh()->load('lines', 'customer');
        });
    }

    public function update(ProformaInvoice $proforma, array $data): ProformaInvoice
    {
        return DocumentLock::run($proforma, function () use ($proforma, $data): ProformaInvoice {
            if ($proforma->status !== 'draft') {
                throw ApiException::make('PROFORMA_NOT_EDITABLE', 'Proforma status is not editable.', 422);
            }

            $lines = $this->normalizeLines(isset($data['lines']) ? SourceLineLinks::keep((array) $data['lines'], $proforma->lines()->get()) : $proforma->lines()->get()->toArray());
            $lines = app(TaxService::class)->applyToLines($lines, (bool) ($data['is_taxable'] ?? $proforma->is_taxable), $data['proforma_date'] ?? $proforma->proforma_date);
            $totals = $this->calculationService->calculateDocument($lines, array_merge($proforma->toArray(), $data));
            $headerTotals = $totals;
            unset($headerTotals['lines']);
            $proforma->fill(array_merge($this->guardedForHeader($data), $headerTotals, ['updated_by' => auth()->id(), 'revision_no' => (int) $proforma->revision_no + 1]))->save();
            $proforma->lines()->delete();
            $proforma->lines()->createMany($totals['lines']);

            return $proforma->refresh()->load('lines', 'customer');
        });
    }

    public function createFromQuotation(SalesQuotation $quotation, array $overrides = []): ProformaInvoice
    {
        return DocumentLock::run($quotation, function () use ($quotation, $overrides): ProformaInvoice {
            $this->guardConvertibleSource($quotation->status, 'sales quotation');
            $quotation->loadMissing('lines');

            return $this->create(array_merge(['proforma_date' => now()->toDateString(), 'valid_until' => $quotation->valid_until?->toDateString(), 'customer_id' => $quotation->customer_id, 'customer_address' => $quotation->customer_address, 'sales_quotation_id' => $quotation->id, 'salesperson_id' => $quotation->salesperson_id, 'currency_code' => $quotation->currency_code, 'exchange_rate' => $quotation->exchange_rate, 'is_taxable' => $quotation->is_taxable, 'tax_included' => $quotation->tax_included, 'header_discount_type' => $quotation->header_discount_type, 'header_discount_value' => $quotation->header_discount_value, 'source_type' => 'sales_quotation', 'source_id' => $quotation->id, 'source_number' => $quotation->quotation_number, 'source_revision' => $quotation->revision_no, 'lines' => $quotation->lines->map(fn ($line) => array_merge($line->only(['product_id', 'product_code', 'description', 'quantity', 'unit_id', 'unit_price', 'discount_type', 'discount_value', 'tax_id', 'tax_rate', 'warehouse_id', 'department_id', 'project_id', 'sort_order', 'metadata']), ['source_line_type' => 'sales_quotation_line', 'source_line_id' => $line->id]))->toArray()], $overrides));
        });
    }

    public function createFromSalesOrder(SalesOrder $salesOrder, array $overrides = []): ProformaInvoice
    {
        return DocumentLock::run($salesOrder, function () use ($salesOrder, $overrides): ProformaInvoice {
            $this->guardConvertibleSource($salesOrder->status, 'sales order');
            $salesOrder->loadMissing('lines');

            return $this->create(array_merge(['proforma_date' => now()->toDateString(), 'customer_id' => $salesOrder->customer_id, 'customer_address' => $salesOrder->customer_address, 'sales_order_id' => $salesOrder->id, 'salesperson_id' => $salesOrder->salesperson_id, 'currency_code' => $salesOrder->currency_code, 'exchange_rate' => $salesOrder->exchange_rate, 'is_taxable' => $salesOrder->is_taxable, 'tax_included' => $salesOrder->tax_included, 'header_discount_type' => $salesOrder->header_discount_type, 'header_discount_value' => $salesOrder->header_discount_value, 'source_type' => 'sales_order', 'source_id' => $salesOrder->id, 'source_number' => $salesOrder->order_number, 'source_revision' => $salesOrder->revision_no, 'lines' => $salesOrder->lines->map(fn ($line) => array_merge($line->only(['product_id', 'product_code', 'description', 'quantity', 'unit_id', 'unit_price', 'discount_type', 'discount_value', 'tax_id', 'tax_rate', 'warehouse_id', 'department_id', 'project_id', 'sort_order', 'metadata']), ['source_line_type' => 'sales_order_line', 'source_line_id' => $line->id]))->toArray()], $overrides));
        });
    }

    public function issue(ProformaInvoice $proforma): ProformaInvoice
    {
        return DocumentLock::run($proforma, function () use ($proforma): ProformaInvoice {
            return $this->transition($proforma, 'issued', 'issued_by', 'issued_at', ['draft']);
        });
    }

    public function accept(ProformaInvoice $proforma): ProformaInvoice
    {
        return DocumentLock::run($proforma, function () use ($proforma): ProformaInvoice {
            return $this->transition($proforma, 'accepted', 'accepted_by', 'accepted_at', ['issued']);
        });
    }

    public function cancel(ProformaInvoice $proforma, ?string $reason = null): ProformaInvoice
    {
        return DocumentLock::run($proforma, function () use ($proforma, $reason): ProformaInvoice {
            $proforma->cancel_reason = $reason;

            return $this->transition($proforma, 'cancelled', 'cancelled_by', 'cancelled_at', ['draft', 'issued']);
        });
    }

    public function markConverted(ProformaInvoice $proforma): ProformaInvoice
    {
        return $this->transition($proforma, 'converted', 'converted_by', 'converted_at', ['issued', 'accepted']);
    }

    private function transition(ProformaInvoice $proforma, string $status, string $userField, string $dateField, array $from): ProformaInvoice
    {
        if (! in_array($proforma->status, $from, true)) {
            throw ApiException::make('INVALID_PROFORMA_STATUS', 'Invalid proforma status transition.', 422);
        } $proforma->status = $status;
        $proforma->{$userField} = auth()->id();
        $proforma->{$dateField} = now();
        $proforma->save();

        return $proforma->refresh()->load('lines', 'customer');
    }

    private function guardConvertibleSource(string $status, string $source): void
    {
        if (in_array($status, ['cancelled', 'rejected', 'converted', 'void', 'closed'], true)) {
            throw ApiException::make('SOURCE_NOT_CONVERTIBLE', ucfirst($source).' is not available for conversion.', 422);
        }
    }

    /** Status yang tetap boleh dihapus di mode lock; mode open mengizinkan status lain selama tidak ada dokumen turunan. */
    private const DELETABLE_IN_LOCK = ['draft', 'issued', 'accepted', 'cancelled'];

    /**
     * Hapus permanen. Dokumen ini belum punya efek pembukuan, jadi tidak ada yang dibatalkan;
     * yang menghalangi hanyalah dokumen turunan yang masih berlaku.
     */
    public function delete(ProformaInvoice $document, ?string $reason = null): void
    {
        DocumentLock::run($document, function () use ($document, $reason): void {
            $this->changePolicy()->assertDocumentChange(
                TransactionPolicyService::CHANGE_DELETE,
                TransactionModule::SALES,
                (string) $document->status,
                $this->dependents($document),
                null,
                self::DELETABLE_IN_LOCK,
            );

            $reason = trim((string) $reason);

            $this->auditSales($this->auditLogService, 'proforma_invoice.deleted', 'sales', $document, 'proforma_number', ['reason' => $reason, 'permanent' => true]);
            $document->lines()->delete();
            $document->delete();
        });
    }

    /**
     * Dokumen turunan yang masih berlaku.
     *
     * @return list<string>
     */
    public function dependents(ProformaInvoice $document): array
    {
        $deps = app(TransactionDependents::class);

        return array_merge(
            $deps->linked('faktur penjualan', 'sales_invoices', 'invoice_number', ['proforma_invoice_id' => $document->id]),
        );
    }
}
