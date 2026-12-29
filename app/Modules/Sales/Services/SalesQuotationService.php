<?php

namespace App\Modules\Sales\Services;

use App\Modules\Sales\Models\SalesQuotation;
use App\Modules\Sales\Services\Concerns\HandlesSalesDocuments;
use App\Modules\Settings\Services\TaxService;
use App\Shared\Api\AppliesListQuery;
use App\Shared\Audit\AuditLogService;
use App\Shared\DocumentNumbering\DocumentNumberService;
use App\Shared\DocumentNumbering\DocumentType;
use App\Shared\Exceptions\ApiException;
use App\Shared\Tenant\TenantContext;
use App\Shared\TransactionLifecycle\ChangesTransactionDocuments;
use App\Shared\TransactionLifecycle\DocumentLock;
use App\Shared\TransactionLifecycle\TransactionDependents;
use App\Shared\TransactionLifecycle\TransactionModule;
use App\Shared\TransactionLifecycle\TransactionPolicyService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class SalesQuotationService
{
    use AppliesListQuery;
    use ChangesTransactionDocuments;
    use HandlesSalesDocuments;

    protected array $listSearchable = ['quotation_number'];

    protected array $listSearchableRelations = ['customer' => ['name', 'contact_code']];

    protected string $listDateColumn = 'quotation_date';

    protected string $listStatusColumn = 'status';

    protected array $listDefaultSort = ['quotation_date' => 'desc', 'id' => 'desc'];

    protected array $listSortable = ['quotation_number', 'quotation_date', 'status', 'created_at'];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DocumentNumberService $documentNumberService,
        private readonly SalesCalculationService $calculationService,
        private readonly ?AuditLogService $auditLogService = null,
    ) {}

    /**
     * Mengembalikan `LengthAwarePaginator` saat `page`/`per_page` dikirim, atau
     * `Collection` tanpa paginasi saat tidak -- lihat kontrak di
     * `AppliesListQuery::applyListQuery()`.
     *
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator|Collection<int,SalesQuotation>
     */
    public function list(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = SalesQuotation::query()->with('customer');

        if (! empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }

        return $this->applyListQuery($query, $filters);
    }

    public function find(int $id): SalesQuotation
    {
        return SalesQuotation::query()->with('lines.product', 'customer')->findOrFail($id);
    }

    public function create(array $data): SalesQuotation
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }

        $this->ensureCustomerExists((int) $data['customer_id']);
        $autoApprove = $this->shouldSkipDraftApprovalOnCreate();

        return DB::connection('tenant')->transaction(function () use ($company, $data, $autoApprove) {
            $number = $this->documentNumberService->generate($company, DocumentType::SALES_QUOTATION, (string) $data['quotation_date']);
            $lines = $this->normalizeLines((array) $data['lines']);
            $lines = app(TaxService::class)->applyToLines($lines, (bool) ($data['is_taxable'] ?? false), $data['quotation_date']);
            $totals = $this->calculationService->calculateDocument($lines, $data);
            $headerTotals = $totals;
            unset($headerTotals['lines']);

            $quotation = SalesQuotation::query()->create(array_merge($this->guardedForHeader($data), $headerTotals, [
                'quotation_number' => $number,
                'status' => $autoApprove ? 'approved' : 'draft',
                'approved_by' => $autoApprove ? auth()->id() : null,
                'approved_at' => $autoApprove ? now() : null,
                'created_by' => auth()->id(),
                'updated_by' => auth()->id(),
            ]));

            $quotation->lines()->createMany($totals['lines']);
            $quotation = $quotation->refresh()->load('lines', 'customer');
            $this->auditSales($this->auditLogService, 'sales_quotation.created', 'sales', $quotation, 'quotation_number');
            if ($autoApprove) {
                $this->auditSales($this->auditLogService, 'sales_quotation.approved', 'sales', $quotation, 'quotation_number', ['auto' => true]);
            }

            return $quotation;
        });
    }

    public function update(SalesQuotation $quotation, array $data): SalesQuotation
    {
        return DocumentLock::run($quotation, function () use ($quotation, $data): SalesQuotation {
            if (in_array($quotation->status, ['cancelled', 'rejected', 'expired', 'converted'], true)) {
                throw ApiException::make('SALES_QUOTATION_NOT_EDITABLE', 'Quotation status is not editable.', 422);
            }

            $lines = $this->normalizeLines((array) ($data['lines'] ?? $quotation->lines()->get()->toArray()));
            $header = array_merge($quotation->toArray(), $data);
            $lines = app(TaxService::class)->applyToLines($lines, (bool) ($data['is_taxable'] ?? $quotation->is_taxable), $data['quotation_date'] ?? $quotation->quotation_date);
            $totals = $this->calculationService->calculateDocument($lines, $header);
            $headerTotals = $totals;
            unset($headerTotals['lines']);

            $quotation->fill(array_merge($this->guardedForHeader($data), $headerTotals, [
                'updated_by' => auth()->id(),
                'revision_no' => (int) $quotation->revision_no + 1,
            ]));
            $quotation->save();
            $quotation->lines()->delete();
            $quotation->lines()->createMany($totals['lines']);
            $quotation = $quotation->refresh()->load('lines', 'customer');
            $this->auditSales($this->auditLogService, 'sales_quotation.updated', 'sales', $quotation, 'quotation_number');

            return $quotation;
        });
    }

    public function send(SalesQuotation $quotation): SalesQuotation
    {
        return DocumentLock::run($quotation, function () use ($quotation): SalesQuotation {
            return $this->transition($quotation, 'sent', 'sent_by', 'sent_at', ['draft']);
        });
    }

    public function approve(SalesQuotation $quotation): SalesQuotation
    {
        return DocumentLock::run($quotation, function () use ($quotation): SalesQuotation {
            return $this->transition($quotation, 'approved', 'approved_by', 'approved_at', ['draft', 'sent']);
        });
    }

    public function accept(SalesQuotation $quotation): SalesQuotation
    {
        return DocumentLock::run($quotation, function () use ($quotation): SalesQuotation {
            return $this->transition($quotation, 'accepted', 'accepted_by', 'accepted_at', ['sent', 'approved']);
        });
    }

    public function reject(SalesQuotation $quotation, ?string $reason = null): SalesQuotation
    {
        return DocumentLock::run($quotation, function () use ($quotation, $reason): SalesQuotation {
            $quotation = $this->transition($quotation, 'rejected', 'rejected_by', 'rejected_at', ['sent', 'approved']);
            if ($reason !== null) {
                $quotation->internal_notes = trim($quotation->internal_notes."\n".$reason);
                $quotation->save();
            }

            return $quotation->refresh();
        });
    }

    public function cancel(SalesQuotation $quotation, ?string $reason = null): SalesQuotation
    {
        return DocumentLock::run($quotation, function () use ($quotation, $reason): SalesQuotation {
            $quotation->cancel_reason = $reason;

            return $this->transition($quotation, 'cancelled', 'cancelled_by', 'cancelled_at', ['draft', 'sent', 'approved', 'accepted']);
        });
    }

    public function markConverted(SalesQuotation $quotation): SalesQuotation
    {
        return $this->transition($quotation, 'converted', 'converted_by', 'converted_at', ['accepted', 'approved', 'sent', 'draft']);
    }

    private function transition(SalesQuotation $quotation, string $status, string $userField, string $dateField, array $from): SalesQuotation
    {
        if (! in_array($quotation->status, $from, true)) {
            throw ApiException::make('INVALID_SALES_QUOTATION_STATUS', 'Invalid quotation status transition.', 422);
        }

        $quotation->status = $status;
        $quotation->{$userField} = auth()->id();
        $quotation->{$dateField} = now();
        $quotation->save();
        $quotation = $quotation->refresh()->load('lines', 'customer');
        $this->auditSales($this->auditLogService, 'sales_quotation.'.$status, 'sales', $quotation, 'quotation_number');

        return $quotation;
    }

    /** Status yang tetap boleh dihapus di mode lock; mode open mengizinkan status lain selama tidak ada dokumen turunan. */
    private const DELETABLE_IN_LOCK = ['draft', 'sent', 'approved', 'accepted', 'rejected', 'cancelled'];

    /**
     * Hapus permanen. Dokumen ini belum punya efek pembukuan, jadi tidak ada yang dibatalkan;
     * yang menghalangi hanyalah dokumen turunan yang masih berlaku.
     */
    public function delete(SalesQuotation $document, ?string $reason = null): void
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

            $this->auditSales($this->auditLogService, 'sales_quotation.deleted', 'sales', $document, 'quotation_number', ['reason' => $reason, 'permanent' => true]);
            $document->lines()->delete();
            $document->delete();
        });
    }

    /**
     * Dokumen turunan yang masih berlaku.
     *
     * @return list<string>
     */
    public function dependents(SalesQuotation $document): array
    {
        $deps = app(TransactionDependents::class);

        return array_merge(
            $deps->linked('pesanan penjualan', 'sales_orders', 'order_number', ['source_type' => 'sales_quotation', 'source_id' => $document->id]),
            $deps->linked('faktur sementara', 'proforma_invoices', 'proforma_number', ['sales_quotation_id' => $document->id]),
        );
    }
}
