<?php

namespace App\Modules\Sales\Services;

use App\Modules\Sales\Models\DeliveryOrder;
use App\Modules\Sales\Models\ProformaInvoice;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesQuotation;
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
use App\Shared\TransactionLifecycle\ChangesTransactionDocuments;
use App\Shared\TransactionLifecycle\DocumentLock;
use App\Shared\TransactionLifecycle\TransactionDependents;
use App\Shared\TransactionLifecycle\TransactionModule;
use App\Shared\TransactionLifecycle\TransactionPolicyService;
use App\Shared\Validation\BusinessReferenceValidator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class SalesOrderService
{
    use AppliesListQuery;
    use ChangesTransactionDocuments;
    use HandlesSalesDocuments;

    protected array $listSearchable = ['order_number', 'customer_po_number'];

    protected array $listSearchableRelations = ['customer' => ['name', 'contact_code']];

    protected string $listDateColumn = 'order_date';

    protected string $listStatusColumn = 'status';

    protected array $listDefaultSort = ['order_date' => 'desc', 'id' => 'desc'];

    protected array $listSortable = ['order_number', 'order_date', 'status', 'created_at'];

    public function __construct(private readonly TenantContext $tenantContext, private readonly DocumentNumberService $documentNumberService, private readonly SalesCalculationService $calculationService, private readonly SalesQuotationService $quotationService, private readonly CustomerDepositService $depositService, private readonly ?AuditLogService $auditLogService = null) {}

    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator|Collection<int,SalesOrder>
     */
    public function list(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = SalesOrder::query()->with('customer', 'paymentTerm');

        if (! empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }

        return $this->applyListQuery($query, $filters);
    }

    public function find(int $id): SalesOrder
    {
        $order = SalesOrder::query()->with('lines.product', 'customer', 'quotation', 'deposits', 'paymentTerm')->findOrFail($id);

        return $this->withEditableFlag($order);
    }

    /**
     * Pesanan draft dan disetujui boleh diedit. Pesanan yang sudah dikonfirmasi tetap boleh
     * diedit selama belum ada pengiriman, faktur sementara, atau faktur yang bertaut: edit
     * membuat ulang baris pesanan (ID baru), sedangkan baris pengiriman dan faktur merujuk
     * ke baris pesanan lewat sales_order_line_id.
     */
    public function isEditable(SalesOrder $order): bool
    {
        if (in_array($order->status, ['draft', 'approved'], true)) {
            return true;
        }

        return $order->status === 'confirmed' && ! $this->hasDownstreamDocuments($order);
    }

    public function hasDownstreamDocuments(SalesOrder $order): bool
    {
        return DeliveryOrder::query()->where('sales_order_id', $order->id)->exists()
            || SalesInvoice::query()->where('sales_order_id', $order->id)->exists()
            || ProformaInvoice::query()->where('sales_order_id', $order->id)->exists()
            || $order->lines()->where(fn ($line) => $line->where('delivered_quantity', '>', 0)->orWhere('invoiced_quantity', '>', 0))->exists();
    }

    private function withEditableFlag(SalesOrder $order): SalesOrder
    {
        $order->setAttribute('is_editable', $this->isEditable($order));
        $taken = OrderMovementGuard::taken(OrderMovementGuard::SALES, $order->lines->modelKeys());
        $order->setAttribute('can_invoice_directly', OrderMovementGuard::movementNumbers(OrderMovementGuard::SALES, (int) $order->id) === []);
        $order->setAttribute('can_deliver', $order->lines->contains(fn ($line): bool => round((float) $line->quantity - (float) $line->delivered_quantity - ($taken[$line->id] ?? 0.0), 4) > 0));

        return $order;
    }

    private function guardEditable(SalesOrder $order): void
    {
        if ($this->isEditable($order)) {
            return;
        }
        if ($order->status === 'confirmed') {
            throw ApiException::make('SALES_ORDER_HAS_DOWNSTREAM_DOCUMENTS', 'Pesanan sudah punya pengiriman atau faktur sehingga tidak bisa diedit lagi.', 422);
        }
        throw ApiException::make('SALES_ORDER_NOT_EDITABLE', 'Sales order status is not editable.', 422);
    }

    public function create(array $data): SalesOrder
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }
        $this->ensureCustomerExists((int) $data['customer_id']);
        app(BusinessReferenceValidator::class)->paymentTerm(isset($data['payment_term_id']) ? (int) $data['payment_term_id'] : null);
        // Mode Sederhana tanpa approval: pesanan langsung dikonfirmasi. Masih bisa diedit selama belum ada dokumen turunan.
        $autoConfirm = $this->shouldSkipDraftApprovalOnCreate();

        return DB::connection('tenant')->transaction(function () use ($company, $data, $autoConfirm) {
            $lines = $this->normalizeLines((array) $data['lines'], fn (array $line): array => ['quotation_line_id' => $line['quotation_line_id'] ?? null]);
            $lines = app(TaxService::class)->applyToLines($lines, (bool) ($data['is_taxable'] ?? false), $data['order_date']);
            $totals = $this->calculationService->calculateDocument($lines, $data);
            $headerTotals = $totals;
            unset($headerTotals['lines']);
            $order = SalesOrder::query()->create(array_merge($this->guardedForHeader($data), $headerTotals, [
                'order_number' => $this->documentNumberService->generate($company, DocumentType::SALES_ORDER, (string) $data['order_date']),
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
            if ((bool) ($data['has_down_payment'] ?? false) && ! empty($data['down_payment'])) {
                $this->depositService->createFromSalesOrder($order->refresh(), (array) $data['down_payment']);
            }

            return $order->refresh()->load('lines', 'customer', 'deposits', 'paymentTerm');
        });
    }

    public function update(SalesOrder $order, array $data): SalesOrder
    {
        return DocumentLock::run($order, function () use ($order, $data): SalesOrder {
            $this->guardEditable($order);
            app(BusinessReferenceValidator::class)->paymentTerm(isset($data['payment_term_id']) ? (int) $data['payment_term_id'] : null);

            // Dicek ulang di dalam transaksi: dokumen turunan bisa saja dibuat sejak pengecekan pertama.
            $this->guardEditable($order);
            $lines = $this->normalizeLines(isset($data['lines']) ? SourceLineLinks::keep((array) $data['lines'], $order->lines()->get()) : $order->lines()->get()->toArray(), fn (array $line): array => ['quotation_line_id' => $line['quotation_line_id'] ?? null]);
            $lines = app(TaxService::class)->applyToLines($lines, (bool) ($data['is_taxable'] ?? $order->is_taxable), $data['order_date'] ?? $order->order_date);
            $totals = $this->calculationService->calculateDocument($lines, array_merge($order->toArray(), $data));
            $headerTotals = $totals;
            unset($headerTotals['lines']);
            $order->fill(array_merge($this->guardedForHeader($data), $headerTotals, ['updated_by' => auth()->id(), 'revision_no' => (int) $order->revision_no + 1]))->save();
            $order->lines()->delete();
            $order->lines()->createMany($totals['lines']);

            return $this->withEditableFlag($order->refresh()->load('lines', 'customer', 'deposits', 'paymentTerm'));
        });
    }

    public function createFromQuotation(SalesQuotation $quotation, array $overrides = []): SalesOrder
    {
        return DocumentLock::run($quotation, function () use ($quotation, $overrides): SalesOrder {
            if ($quotation->status === 'converted') {
                throw ApiException::make('QUOTATION_ALREADY_CONVERTED', 'Quotation already converted.', 422);
            }
            $quotation->loadMissing('lines');
            $order = $this->create(array_merge([
                'order_date' => now()->toDateString(), 'customer_id' => $quotation->customer_id, 'customer_address' => $quotation->customer_address,
                'quotation_id' => $quotation->id, 'quotation_number' => $quotation->quotation_number, 'salesperson_id' => $quotation->salesperson_id,
                'currency_code' => $quotation->currency_code, 'exchange_rate' => $quotation->exchange_rate, 'is_taxable' => $quotation->is_taxable,
                'tax_included' => $quotation->tax_included, 'header_discount_type' => $quotation->header_discount_type, 'header_discount_value' => $quotation->header_discount_value,
                'source_type' => 'sales_quotation', 'source_id' => $quotation->id, 'source_number' => $quotation->quotation_number, 'source_revision' => $quotation->revision_no,
                'lines' => $quotation->lines->map(fn ($line) => array_merge($line->only(['product_id', 'product_code', 'description', 'quantity', 'unit_id', 'unit_price', 'discount_type', 'discount_value', 'tax_id', 'tax_rate', 'warehouse_id', 'department_id', 'project_id', 'sort_order', 'metadata']), ['quotation_line_id' => $line->id, 'source_line_type' => 'sales_quotation_line', 'source_line_id' => $line->id]))->toArray(),
            ], $overrides));
            $this->quotationService->markConverted($quotation);

            return $order;
        });
    }

    public function approve(SalesOrder $order): SalesOrder
    {
        return DocumentLock::run($order, function () use ($order): SalesOrder {
            return $this->transition($order, 'approved', 'approved_by', 'approved_at', ['draft']);
        });
    }

    public function confirm(SalesOrder $order): SalesOrder
    {
        return DocumentLock::run($order, function () use ($order): SalesOrder {
            return $this->transition($order, 'confirmed', 'confirmed_by', 'confirmed_at', ['draft', 'approved']);
        });
    }

    public function cancel(SalesOrder $order, ?string $reason = null): SalesOrder
    {
        return DocumentLock::run($order, function () use ($order, $reason): SalesOrder {
            $order->cancel_reason = $reason;

            return $this->transition($order, 'cancelled', 'cancelled_by', 'cancelled_at', ['draft', 'approved', 'confirmed']);
        });
    }

    public function close(SalesOrder $order): SalesOrder
    {
        return DocumentLock::run($order, function () use ($order): SalesOrder {
            return $this->transition($order, 'closed', 'closed_by', 'closed_at', ['confirmed', 'delivered', 'invoiced']);
        });
    }

    public function refreshDeliveryStatus(SalesOrder $order): SalesOrder
    {
        $order->load('lines');
        $total = (float) $order->lines->sum('quantity');
        $delivered = (float) $order->lines->sum('delivered_quantity');
        if ($delivered > 0) {
            $order->status = $delivered >= $total ? 'delivered' : 'partially_delivered';
            $order->save();

            return $order->refresh();
        }

        return $this->settleProgressStatus($order);
    }

    /**
     * Kembalikan status pesanan sesuai progres yang masih ada setelah pengiriman atau faktur
     * dihapus/di-void: masih ada faktur -> faktur, masih ada pengiriman -> pengiriman, tidak ada
     * keduanya -> kembali "confirmed". Status lain (draft, closed, cancelled, dst.) tidak disentuh.
     */
    public function settleProgressStatus(SalesOrder $order): SalesOrder
    {
        if (! in_array($order->status, ['delivered', 'partially_delivered', 'invoiced', 'partially_invoiced'], true)) {
            return $order;
        }
        $order->load('lines');
        $total = (float) $order->lines->sum('quantity');
        $delivered = (float) $order->lines->sum('delivered_quantity');
        $invoiced = (float) $order->lines->sum('invoiced_quantity');

        if ($invoiced > 0) {
            $order->status = $invoiced >= $total ? 'invoiced' : 'partially_invoiced';
        } elseif ($delivered > 0) {
            $order->status = $delivered >= $total ? 'delivered' : 'partially_delivered';
        } else {
            $order->status = 'confirmed';
        }
        $order->invoiced_amount = $invoiced > 0
            ? $order->lines->sum(fn ($line) => min((float) $line->invoiced_quantity, (float) $line->quantity) * (float) $line->unit_price)
            : 0;
        $order->save();

        return $order->refresh();
    }

    private function transition(SalesOrder $order, string $status, string $userField, string $dateField, array $from): SalesOrder
    {
        if (! in_array($order->status, $from, true)) {
            throw ApiException::make('INVALID_SALES_ORDER_STATUS', 'Invalid sales order status transition.', 422);
        }
        $order->status = $status;
        $order->{$userField} = auth()->id();
        $order->{$dateField} = now();
        $order->save();

        return $order->refresh()->load('lines', 'customer', 'deposits', 'paymentTerm');
    }

    /** Status yang tetap boleh dihapus di mode lock; mode open mengizinkan status lain selama tidak ada dokumen turunan. */
    private const DELETABLE_IN_LOCK = ['draft', 'approved', 'cancelled'];

    /**
     * Hapus permanen. Dokumen ini belum punya efek pembukuan, jadi tidak ada yang dibatalkan;
     * yang menghalangi hanyalah dokumen turunan yang masih berlaku.
     */
    public function delete(SalesOrder $document, ?string $reason = null): void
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

            $this->auditSales($this->auditLogService, 'sales_order.deleted', 'sales', $document, 'order_number', ['reason' => $reason, 'permanent' => true]);
            $document->lines()->delete();
            $document->delete();
            $this->reopenSourceQuotation($document);
        });
    }

    /**
     * Penawaran yang sudah diubah jadi pesanan kembali "approved" saat pesanannya dihapus
     * (selama tidak ada pesanan lain dari penawaran yang sama), supaya bisa dipakai lagi.
     */
    private function reopenSourceQuotation(SalesOrder $deleted): void
    {
        if (! $deleted->quotation_id
            || SalesOrder::query()->where('quotation_id', $deleted->quotation_id)->exists()) {
            return;
        }
        $quotation = SalesQuotation::query()->find($deleted->quotation_id);
        if ($quotation && $quotation->status === 'converted') {
            $quotation->status = 'approved';
            $quotation->converted_by = null;
            $quotation->converted_at = null;
            $quotation->save();
        }
    }

    /**
     * Dokumen turunan yang masih berlaku.
     *
     * @return list<string>
     */
    public function dependents(SalesOrder $document): array
    {
        $deps = app(TransactionDependents::class);

        return array_merge(
            $deps->linked('pengiriman barang', 'delivery_orders', 'delivery_number', ['sales_order_id' => $document->id]),
            $deps->linked('faktur penjualan', 'sales_invoices', 'invoice_number', ['sales_order_id' => $document->id]),
            $deps->linked('faktur sementara', 'proforma_invoices', 'proforma_number', ['sales_order_id' => $document->id]),
            $deps->linked('uang muka pelanggan', 'customer_deposits', 'deposit_number', ['sales_order_id' => $document->id]),
        );
    }
}
