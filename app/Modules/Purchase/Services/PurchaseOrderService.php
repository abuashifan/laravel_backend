<?php

namespace App\Modules\Purchase\Services;

use App\Modules\Purchase\Models\GoodsReceipt;
use App\Modules\Purchase\Models\PurchaseOrder;
use App\Modules\Purchase\Models\PurchaseRequest;
use App\Modules\Purchase\Models\VendorBill;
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
use App\Shared\TransactionLifecycle\ChangesTransactionDocuments;
use App\Shared\TransactionLifecycle\DocumentLock;
use App\Shared\TransactionLifecycle\TransactionDependents;
use App\Shared\TransactionLifecycle\TransactionModule;
use App\Shared\TransactionLifecycle\TransactionPolicyService;
use App\Shared\Validation\BusinessReferenceValidator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class PurchaseOrderService
{
    use AppliesListQuery;
    use ChangesTransactionDocuments;
    use HandlesPurchaseDocuments;

    protected array $listSearchable = ['order_number', 'vendor_quote_number'];

    protected array $listSearchableRelations = ['vendor' => ['name', 'contact_code']];

    protected string $listDateColumn = 'order_date';

    protected string $listStatusColumn = 'status';

    protected array $listDefaultSort = ['order_date' => 'desc', 'id' => 'desc'];

    protected array $listSortable = ['order_number', 'order_date', 'status', 'created_at'];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DocumentNumberService $documentNumberService,
        private readonly PurchaseCalculationService $calculationService,
        private readonly PurchaseRequestService $requestService,
        private readonly VendorDepositService $depositService,
        private readonly ?AuditLogService $auditLogService = null,
    ) {}

    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator|Collection<int,PurchaseOrder>
     */
    public function list(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = PurchaseOrder::query()->with('vendor', 'paymentTerm');

        if (! empty($filters['vendor_id'])) {
            $query->where('vendor_id', (int) $filters['vendor_id']);
        }

        // Untuk pilihan "Dari Purchase Order" di penerimaan barang: hanya pesanan yang masih punya sisa barang diterima.
        if (! empty($filters['receivable'])) {
            $query->whereIn('status', ['confirmed', 'partially_received', 'partially_billed', 'billed'])
                ->whereHas('lines', function ($lines): void {
                    // Yang sudah difaktur langsung atau sudah ada di penerimaan draft tidak ditawarkan lagi.
                    [$taken, $bindings] = OrderMovementGuard::takenSql(OrderMovementGuard::PURCHASE);
                    $lines->whereRaw("quantity > received_quantity + {$taken}", $bindings);
                });
        }

        return $this->applyListQuery($query, $filters);
    }

    public function find(int $id): PurchaseOrder
    {
        $order = PurchaseOrder::query()->with('lines.product', 'vendor', 'purchaseRequest', 'deposits', 'paymentTerm')->findOrFail($id);

        return $this->withEditableFlag($order);
    }

    /**
     * Pesanan draft dan disetujui boleh diedit. Pesanan yang sudah dikonfirmasi tetap boleh
     * diedit selama belum ada penerimaan barang atau faktur pembelian yang bertaut: edit
     * membuat ulang baris pesanan (ID baru), sedangkan baris penerimaan dan faktur merujuk
     * ke baris pesanan lewat purchase_order_line_id.
     */
    public function isEditable(PurchaseOrder $order): bool
    {
        if (in_array($order->status, ['draft', 'approved'], true)) {
            return true;
        }

        return $order->status === 'confirmed' && ! $this->hasDownstreamDocuments($order);
    }

    public function hasDownstreamDocuments(PurchaseOrder $order): bool
    {
        return GoodsReceipt::query()->where('purchase_order_id', $order->id)->exists()
            || VendorBill::query()->where('purchase_order_id', $order->id)->exists()
            || $order->lines()->where(fn ($line) => $line->where('received_quantity', '>', 0)->orWhere('billed_quantity', '>', 0))->exists();
    }

    private function withEditableFlag(PurchaseOrder $order): PurchaseOrder
    {
        $order->setAttribute('is_editable', $this->isEditable($order));
        $taken = OrderMovementGuard::taken(OrderMovementGuard::PURCHASE, $order->lines->modelKeys());
        $order->setAttribute('can_bill_directly', OrderMovementGuard::movementNumbers(OrderMovementGuard::PURCHASE, (int) $order->id) === []);
        $order->setAttribute('can_receive', $order->lines->contains(fn ($line): bool => round((float) $line->quantity - (float) $line->received_quantity - ($taken[$line->id] ?? 0.0), 4) > 0));

        return $order;
    }

    private function guardEditable(PurchaseOrder $order): void
    {
        if ($this->isEditable($order)) {
            return;
        }
        if ($order->status === 'confirmed') {
            throw ApiException::make('PURCHASE_ORDER_HAS_DOWNSTREAM_DOCUMENTS', 'Pesanan sudah punya penerimaan barang atau faktur pembelian sehingga tidak bisa diedit lagi.', 422);
        }
        throw ApiException::make('PURCHASE_ORDER_NOT_EDITABLE', 'Purchase order status is not editable.', 422);
    }

    public function create(array $data): PurchaseOrder
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }
        $this->ensureVendorExists((int) $data['vendor_id']);
        app(BusinessReferenceValidator::class)->paymentTerm(isset($data['payment_term_id']) ? (int) $data['payment_term_id'] : null);
        // Mode Sederhana tanpa approval: pesanan langsung dikonfirmasi. Masih bisa diedit selama belum ada dokumen turunan.
        $autoConfirm = $this->shouldSkipDraftApprovalOnCreate();

        return DB::connection('tenant')->transaction(function () use ($company, $data, $autoConfirm) {
            $lines = $this->normalizePurchaseLines((array) $data['lines'], fn (array $line): array => [
                'purchase_request_line_id' => $line['purchase_request_line_id'] ?? null,
            ]);
            $lines = app(TaxService::class)->applyToPurchaseLines($lines, (bool) ($data['is_taxable'] ?? false), $data['order_date']);
            $totals = $this->calculationService->calculateDocument($lines, $data);
            $headerTotals = $totals;
            unset($headerTotals['lines']);
            $order = PurchaseOrder::query()->create(array_merge($this->guardedPurchaseHeader($data), $headerTotals, [
                'order_number' => $this->documentNumberService->generate($company, DocumentType::PURCHASE_ORDER, (string) $data['order_date']),
                'status' => $autoConfirm ? 'confirmed' : 'draft',
                'approved_by' => $autoConfirm ? auth()->id() : null,
                'approved_at' => $autoConfirm ? now() : null,
                'confirmed_by' => $autoConfirm ? auth()->id() : null,
                'confirmed_at' => $autoConfirm ? now() : null,
                'has_down_payment' => (bool) ($data['has_down_payment'] ?? false),
                'created_by' => auth()->id(),
                'updated_by' => auth()->id(),
            ]));
            $order->lines()->createMany($totals['lines']);
            if ((bool) ($data['has_down_payment'] ?? false) && ! empty($data['vendor_deposit'])) {
                $this->depositService->createFromPurchaseOrder($order->refresh(), (array) $data['vendor_deposit']);
            }
            $order = $order->refresh()->load('lines', 'vendor', 'deposits', 'paymentTerm');
            $this->auditPurchase($this->auditLogService, 'purchase_order.created', $order, 'order_number');

            if ($autoConfirm) {
                $this->auditPurchase($this->auditLogService, 'purchase_order.confirmed', $order, 'order_number', ['auto' => true]);
            }

            return $order;
        });
    }

    public function update(PurchaseOrder $order, array $data): PurchaseOrder
    {
        return DocumentLock::run($order, function () use ($order, $data): PurchaseOrder {
            $this->guardEditable($order);
            app(BusinessReferenceValidator::class)->paymentTerm(isset($data['payment_term_id']) ? (int) $data['payment_term_id'] : null);

            // Dicek ulang di dalam transaksi: dokumen turunan bisa saja dibuat sejak pengecekan pertama.
            $this->guardEditable($order);
            $lines = $this->normalizePurchaseLines(isset($data['lines']) ? SourceLineLinks::keep((array) $data['lines'], $order->lines()->get()) : $order->lines()->get()->toArray(), fn (array $line): array => [
                'purchase_request_line_id' => $line['purchase_request_line_id'] ?? null,
            ]);
            $lines = app(TaxService::class)->applyToPurchaseLines($lines, (bool) ($data['is_taxable'] ?? $order->is_taxable), $data['order_date'] ?? $order->order_date);
            $totals = $this->calculationService->calculateDocument($lines, array_merge($order->toArray(), $data));
            $headerTotals = $totals;
            unset($headerTotals['lines']);
            $order->fill(array_merge($this->guardedPurchaseHeader($data), $headerTotals, [
                'updated_by' => auth()->id(),
                'revision_no' => (int) $order->revision_no + 1,
            ]))->save();
            $order->lines()->delete();
            $order->lines()->createMany($totals['lines']);
            $order = $this->withEditableFlag($order->refresh()->load('lines', 'vendor', 'deposits', 'paymentTerm'));
            $this->auditPurchase($this->auditLogService, 'purchase_order.updated', $order, 'order_number');

            return $order;
        });
    }

    public function createFromPurchaseRequest(PurchaseRequest $request, array $overrides = []): PurchaseOrder
    {
        return DocumentLock::run($request, function () use ($request, $overrides): PurchaseOrder {
            if (in_array($request->status, ['converted', 'cancelled', 'rejected'], true)) {
                throw ApiException::make('PURCHASE_REQUEST_NOT_CONVERTIBLE', 'Purchase request is not available for conversion.', 422);
            }
            if (empty($overrides['vendor_id'])) {
                throw ApiException::make('VENDOR_REQUIRED', 'Vendor is required to convert purchase request.', 422);
            }
            $request->loadMissing('lines');
            $order = $this->create(array_merge([
                'order_date' => now()->toDateString(),
                'vendor_id' => $overrides['vendor_id'],
                'purchase_request_id' => $request->id,
                'purchase_request_number' => $request->request_number,
                'currency_code' => 'IDR',
                'exchange_rate' => 1,
                'source_type' => 'purchase_request',
                'source_id' => $request->id,
                'source_number' => $request->request_number,
                'source_revision' => $request->revision_no,
                'lines' => $request->lines->map(fn ($line) => [
                    'product_id' => $line->product_id,
                    'product_code' => $line->product_code,
                    'description' => $line->description,
                    'quantity' => $line->quantity,
                    'unit_id' => $line->unit_id,
                    'unit_price' => $line->estimated_unit_price,
                    'warehouse_id' => $line->warehouse_id,
                    'department_id' => $line->department_id,
                    'project_id' => $line->project_id,
                    'purchase_request_line_id' => $line->id,
                    'source_line_type' => 'purchase_request_line',
                    'source_line_id' => $line->id,
                ])->toArray(),
            ], $overrides));
            $this->requestService->markConverted($request);

            return $order;
        });
    }

    public function approve(PurchaseOrder $order): PurchaseOrder
    {
        return DocumentLock::run($order, function () use ($order): PurchaseOrder {
            return $this->transition($order, 'approved', 'approved_by', 'approved_at', ['draft']);
        });
    }

    public function confirm(PurchaseOrder $order): PurchaseOrder
    {
        return DocumentLock::run($order, function () use ($order): PurchaseOrder {
            return $this->transition($order, 'confirmed', 'confirmed_by', 'confirmed_at', ['draft', 'approved']);
        });
    }

    public function cancel(PurchaseOrder $order, ?string $reason = null): PurchaseOrder
    {
        return DocumentLock::run($order, function () use ($order, $reason): PurchaseOrder {
            $order->cancel_reason = $reason;

            return $this->transition($order, 'cancelled', 'cancelled_by', 'cancelled_at', ['draft', 'approved', 'confirmed']);
        });
    }

    public function close(PurchaseOrder $order): PurchaseOrder
    {
        return DocumentLock::run($order, function () use ($order): PurchaseOrder {
            return $this->transition($order, 'closed', 'closed_by', 'closed_at', ['confirmed', 'received', 'billed']);
        });
    }

    public function refreshReceiptStatus(PurchaseOrder $order): PurchaseOrder
    {
        $order->load('lines');
        $total = (float) $order->lines->sum('quantity');
        $received = (float) $order->lines->sum('received_quantity');

        if ($received > 0) {
            $order->status = $received >= $total ? 'received' : 'partially_received';
            $order->received_amount = $order->lines->sum(fn ($line) => min((float) $line->received_quantity, (float) $line->quantity) * (float) $line->unit_price);
            $order->save();
        } elseif (in_array($order->status, ['received', 'partially_received'], true)) {
            $order->status = 'confirmed';
            $order->received_amount = 0;
            $order->save();
        }

        return $order->refresh();
    }

    private function transition(PurchaseOrder $order, string $status, string $userField, string $dateField, array $from): PurchaseOrder
    {
        if (! in_array($order->status, $from, true)) {
            throw ApiException::make('INVALID_PURCHASE_ORDER_STATUS', 'Invalid purchase order status transition.', 422);
        }
        $order->status = $status;
        $order->{$userField} = auth()->id();
        $order->{$dateField} = now();
        $order->save();
        $order = $order->refresh()->load('lines', 'vendor', 'deposits', 'paymentTerm');
        $this->auditPurchase($this->auditLogService, 'purchase_order.'.$status, $order, 'order_number');

        return $order;
    }

    /** Status yang tetap boleh dihapus di mode lock; mode open mengizinkan status lain selama tidak ada dokumen turunan. */
    private const DELETABLE_IN_LOCK = ['draft', 'approved', 'cancelled'];

    /**
     * Hapus permanen. Dokumen ini belum punya efek pembukuan, jadi tidak ada yang dibatalkan;
     * yang menghalangi hanyalah dokumen turunan yang masih berlaku.
     */
    public function delete(PurchaseOrder $document, ?string $reason = null): void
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

            $this->auditPurchase($this->auditLogService, 'purchase_order.deleted', $document, 'order_number', ['reason' => $reason, 'permanent' => true]);
            $document->lines()->delete();
            $document->delete();
            $this->reopenSourceRequest($document);
        });
    }

    /**
     * Permintaan yang sudah diubah jadi pesanan kembali "approved" saat pesanannya dihapus
     * (selama tidak ada pesanan lain dari permintaan yang sama), supaya bisa dipakai lagi.
     */
    private function reopenSourceRequest(PurchaseOrder $deleted): void
    {
        if (! $deleted->purchase_request_id
            || PurchaseOrder::query()->where('purchase_request_id', $deleted->purchase_request_id)->exists()) {
            return;
        }
        $request = PurchaseRequest::query()->find($deleted->purchase_request_id);
        if ($request && $request->status === 'converted') {
            $request->status = 'approved';
            $request->converted_by = null;
            $request->converted_at = null;
            $request->save();
        }
    }

    /**
     * Dokumen turunan yang masih berlaku.
     *
     * @return list<string>
     */
    public function dependents(PurchaseOrder $document): array
    {
        $deps = app(TransactionDependents::class);

        return array_merge(
            $deps->linked('penerimaan barang', 'goods_receipts', 'receipt_number', ['purchase_order_id' => $document->id]),
            $deps->linked('faktur pembelian', 'vendor_bills', 'bill_number', ['purchase_order_id' => $document->id]),
            $deps->linked('uang muka pemasok', 'vendor_deposits', 'deposit_number', ['purchase_order_id' => $document->id]),
        );
    }
}
