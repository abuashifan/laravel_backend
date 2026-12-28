<?php

namespace App\Modules\Purchase\Services;

use App\Modules\Purchase\Models\PurchaseRequest;
use App\Modules\Purchase\Services\Concerns\HandlesPurchaseDocuments;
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

class PurchaseRequestService
{
    use AppliesListQuery;
    use ChangesTransactionDocuments;
    use HandlesPurchaseDocuments;

    /** Tidak ada relasi vendor -- purchase_requests memang belum punya vendor_id. */
    protected array $listSearchable = ['request_number'];

    protected array $listSearchableRelations = [];

    protected string $listDateColumn = 'request_date';

    protected string $listStatusColumn = 'status';

    protected array $listDefaultSort = ['request_date' => 'desc', 'id' => 'desc'];

    protected array $listSortable = ['request_number', 'request_date', 'status', 'created_at'];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DocumentNumberService $documentNumberService,
        private readonly ?AuditLogService $auditLogService = null,
    ) {}

    /**
     * Mengembalikan `LengthAwarePaginator` saat `page`/`per_page` dikirim, atau
     * `Collection` tanpa paginasi saat tidak -- lihat kontrak di
     * `AppliesListQuery::applyListQuery()`.
     *
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator|Collection<int,PurchaseRequest>
     */
    public function list(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = PurchaseRequest::query()->with('department', 'project');

        if (! empty($filters['department_id'])) {
            $query->where('department_id', (int) $filters['department_id']);
        }

        if (! empty($filters['project_id'])) {
            $query->where('project_id', (int) $filters['project_id']);
        }

        return $this->applyListQuery($query, $filters);
    }

    public function find(int $id): PurchaseRequest
    {
        return $this->withEditableFlag(PurchaseRequest::query()
            ->with('lines.product', 'lines.unit', 'department', 'project')
            ->findOrFail($id));
    }

    /** Draft selalu boleh diubah; Disetujui hanya di mode Sederhana tanpa approval (permintaan langsung disetujui saat dibuat). */
    public function isEditable(PurchaseRequest $request): bool
    {
        return $request->status === 'draft'
            || ($request->status === 'approved' && $this->shouldSkipDraftApprovalOnCreate());
    }

    private function withEditableFlag(PurchaseRequest $request): PurchaseRequest
    {
        $request->setAttribute('is_editable', $this->isEditable($request));

        return $request;
    }

    public function create(array $data): PurchaseRequest
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }

        // Mode Sederhana tanpa approval: permintaan langsung Disetujui (sama seperti PO yang langsung Dikonfirmasi).
        $autoApprove = $this->shouldSkipDraftApprovalOnCreate();

        return DB::connection('tenant')->transaction(function () use ($company, $data, $autoApprove) {
            $number = $this->documentNumberService->generate($company, DocumentType::PURCHASE_REQUEST, (string) $data['request_date']);
            $lines = $this->normalizeRequestLines((array) $data['lines']);

            $request = PurchaseRequest::query()->create(array_merge($this->guardedPurchaseHeader($data), [
                'request_number' => $number,
                'status' => $autoApprove ? 'approved' : 'draft',
                'submitted_by' => $autoApprove ? auth()->id() : null,
                'submitted_at' => $autoApprove ? now() : null,
                'approved_by' => $autoApprove ? auth()->id() : null,
                'approved_at' => $autoApprove ? now() : null,
                'estimated_total' => $this->estimatedTotal($lines),
                'created_by' => auth()->id(),
                'updated_by' => auth()->id(),
            ]));

            $request->lines()->createMany($lines);
            $request = $request->refresh()->load('lines', 'department', 'project');
            $this->auditPurchase($this->auditLogService, 'purchase_request.created', $request, 'request_number');

            return $this->withEditableFlag($request);
        });
    }

    public function update(PurchaseRequest $request, array $data): PurchaseRequest
    {
        return DocumentLock::run($request, function () use ($request, $data): PurchaseRequest {
            if (! $this->isEditable($request)) {
                throw ApiException::make('PURCHASE_REQUEST_NOT_EDITABLE', 'Purchase request status is not editable.', 422);
            }

            $existingLines = $request->lines()->get()->map(fn ($line): array => [
                'product_id' => $line->product_id,
                'product_code' => $line->product_code,
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit_id' => $line->unit_id,
                'estimated_unit_price' => $line->estimated_unit_price,
                'warehouse_id' => $line->warehouse_id,
                'department_id' => $line->department_id,
                'project_id' => $line->project_id,
                'source_line_type' => $line->source_line_type,
                'source_line_id' => $line->source_line_id,
                'sort_order' => $line->sort_order,
                'metadata' => $line->metadata,
            ])->all();
            $lines = $this->normalizeRequestLines((array) ($data['lines'] ?? $existingLines));

            $request->fill(array_merge($this->guardedPurchaseHeader($data), [
                'estimated_total' => $this->estimatedTotal($lines),
                'updated_by' => auth()->id(),
                'revision_no' => (int) $request->revision_no + 1,
            ]));
            $request->save();
            $request->lines()->delete();
            $request->lines()->createMany($lines);
            $request = $request->refresh()->load('lines', 'department', 'project');
            $this->auditPurchase($this->auditLogService, 'purchase_request.updated', $request, 'request_number');

            return $this->withEditableFlag($request);
        });
    }

    public function submit(PurchaseRequest $request): PurchaseRequest
    {
        return DocumentLock::run($request, function () use ($request): PurchaseRequest {
            return $this->transition($request, 'submitted', 'submitted_by', 'submitted_at', ['draft']);
        });
    }

    public function approve(PurchaseRequest $request): PurchaseRequest
    {
        return DocumentLock::run($request, function () use ($request): PurchaseRequest {
            return $this->transition($request, 'approved', 'approved_by', 'approved_at', ['submitted']);
        });
    }

    public function reject(PurchaseRequest $request, ?string $reason = null): PurchaseRequest
    {
        return DocumentLock::run($request, function () use ($request, $reason): PurchaseRequest {
            $request->reject_reason = $reason;

            return $this->transition($request, 'rejected', 'rejected_by', 'rejected_at', ['submitted']);
        });
    }

    public function cancel(PurchaseRequest $request, ?string $reason = null): PurchaseRequest
    {
        return DocumentLock::run($request, function () use ($request, $reason): PurchaseRequest {
            $request->cancel_reason = $reason;

            return $this->transition($request, 'cancelled', 'cancelled_by', 'cancelled_at', ['draft', 'submitted', 'approved']);
        });
    }

    public function markConverted(PurchaseRequest $request): PurchaseRequest
    {
        return $this->transition($request, 'converted', 'converted_by', 'converted_at', ['approved']);
    }

    private function transition(PurchaseRequest $request, string $status, string $userField, string $dateField, array $from): PurchaseRequest
    {
        if (! in_array($request->status, $from, true)) {
            throw ApiException::make('INVALID_PURCHASE_REQUEST_STATUS', 'Invalid purchase request status transition.', 422);
        }

        $request->status = $status;
        $request->{$userField} = auth()->id();
        $request->{$dateField} = now();
        $request->save();
        $request = $request->refresh()->load('lines', 'department', 'project');
        $this->auditPurchase($this->auditLogService, 'purchase_request.'.$status, $request, 'request_number');

        return $request;
    }

    private function estimatedTotal(array $lines): float
    {
        return round(array_reduce(
            $lines,
            fn (float $carry, array $line): float => $carry + (float) ($line['estimated_line_total'] ?? 0),
            0.0
        ), 2, PHP_ROUND_HALF_UP);
    }

    /** Status yang tetap boleh dihapus di mode lock; mode open mengizinkan status lain selama tidak ada dokumen turunan. */
    private const DELETABLE_IN_LOCK = ['draft', 'submitted', 'approved', 'rejected', 'cancelled'];

    /**
     * Hapus permanen. Dokumen ini belum punya efek pembukuan, jadi tidak ada yang dibatalkan;
     * yang menghalangi hanyalah dokumen turunan yang masih berlaku.
     */
    public function delete(PurchaseRequest $document, ?string $reason = null): void
    {
        DocumentLock::run($document, function () use ($document, $reason): void {
            $this->changePolicy()->assertDocumentChange(
                TransactionPolicyService::CHANGE_DELETE,
                TransactionModule::PURCHASE,
                (string) $document->status,
                $this->dependents($document),
                null,
                self::DELETABLE_IN_LOCK,
            );

            $reason = trim((string) $reason);

            $this->auditPurchase($this->auditLogService, 'purchase_request.deleted', $document, 'request_number', ['reason' => $reason, 'permanent' => true]);
            $document->lines()->delete();
            $document->delete();
        });
    }

    /**
     * Dokumen turunan yang masih berlaku.
     *
     * @return list<string>
     */
    public function dependents(PurchaseRequest $document): array
    {
        $deps = app(TransactionDependents::class);

        return array_merge(
            $deps->linked('pesanan pembelian', 'purchase_orders', 'order_number', ['purchase_request_id' => $document->id]),
        );
    }
}
