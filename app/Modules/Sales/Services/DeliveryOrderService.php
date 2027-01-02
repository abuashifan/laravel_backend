<?php

namespace App\Modules\Sales\Services;

use App\Modules\Inventory\Services\InventorySalesIntegrationService;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Models\Warehouse;
use App\Modules\Sales\Models\DeliveryOrder;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesOrderLine;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Sales\Services\Concerns\HandlesSalesDocuments;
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

class DeliveryOrderService
{
    use AppliesListQuery;
    use ChangesTransactionDocuments;
    use HandlesSalesDocuments;
    use TracksDocumentHistory;

    protected array $listSearchable = ['delivery_number'];

    protected array $listSearchableRelations = ['customer' => ['name', 'contact_code']];

    protected string $listDateColumn = 'delivery_date';

    protected string $listStatusColumn = 'status';

    protected array $listDefaultSort = ['delivery_date' => 'desc', 'id' => 'desc'];

    protected array $listSortable = ['delivery_number', 'delivery_date', 'status', 'created_at'];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DocumentNumberService $documentNumberService,
        private readonly SalesOrderService $salesOrderService,
        private readonly InventorySalesIntegrationService $inventoryIntegration,
        private readonly TransactionDateGuardService $dateGuardService,
        private readonly TransactionVoidEffectService $voidEffectService,
        private readonly ?AuditLogService $auditLogService = null,
    ) {}

    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator|Collection<int,DeliveryOrder>
     */
    public function list(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = DeliveryOrder::query()->with('customer', 'salesOrder', 'warehouse');

        if (! empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }

        return $this->applyListQuery($query, $filters);
    }

    public function find(int $id): DeliveryOrder
    {
        return DeliveryOrder::query()->with('lines.product', 'customer', 'salesOrder', 'warehouse')->findOrFail($id);
    }

    public function create(array $data): DeliveryOrder
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }
        $this->ensureCustomerExists((int) $data['customer_id']);
        $this->validateRemainingQuantities((array) $data['lines']);
        // Mode Sederhana tanpa approval: pengiriman langsung terkirim saat disimpan (stok keluar dan
        // jumlah terkirim di pesanan ikut diperbarui). Kalau gagal (mis. gudang atau stok), seluruh
        // pembuatan dibatalkan supaya tidak ada draft setengah jadi.
        $autoDeliver = $this->shouldSkipDraftApprovalOnCreate();

        return DB::connection('tenant')->transaction(function () use ($company, $data, $autoDeliver) {
            $lines = $this->normalizeDeliveryLines((array) $data['lines'], $data['warehouse_id'] ?? null);
            $this->validateStockWarehousesForSalesLines($lines);
            $deliveryOrder = DeliveryOrder::query()->create(array_merge($this->guardedForHeader($data), [
                'warehouse_id' => $data['warehouse_id'] ?? $this->sharedWarehouseId($lines),
                'delivery_number' => $this->documentNumberService->generate($company, DocumentType::DELIVERY_ORDER, (string) $data['delivery_date']),
                'status' => 'draft', 'created_by' => auth()->id(), 'updated_by' => auth()->id(),
            ]));
            $deliveryOrder->lines()->createMany($lines);
            $deliveryOrder = $deliveryOrder->refresh()->load('lines', 'customer', 'salesOrder');

            return $autoDeliver ? $this->deliver($deliveryOrder) : $deliveryOrder;
        });
    }

    private function updateDraft(DeliveryOrder $deliveryOrder, array $data): DeliveryOrder
    {
        if (isset($data['lines'])) {
            $data['lines'] = SourceLineLinks::keep((array) $data['lines'], $deliveryOrder->lines()->get());
        }
        $this->validateRemainingQuantities((array) ($data['lines'] ?? []));

        return DB::connection('tenant')->transaction(function () use ($deliveryOrder, $data) {
            $deliveryOrder->fill(array_merge($this->guardedForHeader($data), ['updated_by' => auth()->id(), 'revision_no' => (int) $deliveryOrder->revision_no + 1]))->save();
            if (isset($data['lines'])) {
                $lines = $this->normalizeDeliveryLines((array) $data['lines'], $data['warehouse_id'] ?? $deliveryOrder->warehouse_id);
                $this->validateStockWarehousesForSalesLines($lines);
                $deliveryOrder->lines()->delete();
                $deliveryOrder->lines()->createMany($lines);
            }

            return $deliveryOrder->refresh()->load('lines', 'customer', 'salesOrder');
        });
    }

    public function createFromSalesOrder(SalesOrder $salesOrder, array $overrides = []): DeliveryOrder
    {
        return DocumentLock::run($salesOrder, function () use ($salesOrder, $overrides): DeliveryOrder {
            $this->guardConvertibleSource($salesOrder->status, 'sales order');
            $salesOrder->loadMissing('lines');
            $requestedLines = (array) ($overrides['lines'] ?? []);
            $requested = collect($requestedLines)->keyBy(fn (array $line) => (string) ($line['sales_order_line_id'] ?? $line['source_line_id'] ?? ''));
            $billed = OrderMovementGuard::directlyBilled(OrderMovementGuard::SALES, $salesOrder->lines->modelKeys());
            $lines = $salesOrder->lines->map(function ($line) use ($requested, $requestedLines, $billed, $overrides): ?array {
                $remaining = max(0, (float) $line->quantity - (float) $line->delivered_quantity - ($billed[$line->id] ?? 0.0));
                if ($remaining <= 0 || ($requestedLines !== [] && ! $requested->has((string) $line->id))) {
                    return null;
                }
                $quantity = $requestedLines === [] ? $remaining : (float) ($requested->get((string) $line->id)['quantity'] ?? 0);
                if ($quantity <= 0 || $quantity > $remaining) {
                    throw ApiException::make('DELIVERY_QUANTITY_EXCEEDS_REMAINING', 'Jumlah yang dikirim melebihi sisa pesanan penjualan. Tulis kelebihannya di baris baru.', 422);
                }

                return ['sales_order_line_id' => $line->id, 'product_id' => $line->product_id, 'product_code' => $line->product_code, 'description' => $line->description, 'quantity' => $quantity, 'unit_id' => $line->unit_id, 'warehouse_id' => $overrides['warehouse_id'] ?? $line->warehouse_id, 'department_id' => $line->department_id, 'project_id' => $line->project_id, 'source_line_type' => 'sales_order_line', 'source_line_id' => $line->id, 'sort_order' => $line->sort_order];
            })->filter()->values()->toArray();
            if ($lines === []) {
                throw $billed !== []
                    ? OrderMovementGuard::alreadyBilled(OrderMovementGuard::SALES)
                    : ApiException::make('SALES_ORDER_ALREADY_DELIVERED', 'Pesanan penjualan sudah dikirim seluruhnya, tidak ada sisa barang yang bisa dikirim.', 422);
            }

            return $this->create(array_merge([
                'delivery_date' => now()->toDateString(), 'customer_id' => $salesOrder->customer_id, 'sales_order_id' => $salesOrder->id,
                'sales_order_number' => $salesOrder->order_number, 'shipping_address' => $salesOrder->shipping_address,
                'source_type' => 'sales_order', 'source_id' => $salesOrder->id, 'source_number' => $salesOrder->order_number, 'source_revision' => $salesOrder->revision_no,
                'lines' => $lines,
            ], $overrides, ['lines' => $lines]));
        });
    }

    /**
     * Edit delivery order. Di mode lock tetap longgar seperti sebelumnya:
     * draft & ready boleh diedit karena belum membukukan apa pun. Di mode open,
     * DO yang sudah dikirim/terkirim juga boleh -- yang sudah delivered dibalik
     * dulu efek stoknya, diedit, lalu di-deliver ulang.
     */
    public function update(DeliveryOrder $deliveryOrder, array $data): DeliveryOrder
    {
        return DocumentLock::run($deliveryOrder, function () use ($deliveryOrder, $data): DeliveryOrder {
            return $this->withDocumentHistory($deliveryOrder, fn (): DeliveryOrder => $this->applyUpdate($deliveryOrder, $data));
        });
    }

    private function applyUpdate(DeliveryOrder $deliveryOrder, array $data): DeliveryOrder
    {
        $this->changePolicy()->assertDocumentChange(
            TransactionPolicyService::CHANGE_EDIT,
            TransactionModule::SALES,
            (string) $deliveryOrder->status,
            $this->dependents($deliveryOrder),
            $deliveryOrder->delivery_date?->toDateString(),
            ['draft', 'ready'],
        );

        if ($deliveryOrder->status === 'cancelled') {
            throw ApiException::make('DELIVERY_ORDER_NOT_EDITABLE', 'Delivery order yang dibatalkan tidak bisa diedit.', 422);
        }

        if ($deliveryOrder->status !== 'delivered') {
            return $this->updateDraft($deliveryOrder, $data);
        }

        return DB::connection('tenant')->transaction(function () use ($deliveryOrder, $data) {
            $this->guardDeliveryVoidDate($deliveryOrder);
            $this->reverseDeliveryEffects($deliveryOrder, 'Diedit setelah dikirim');
            $deliveryOrder->status = 'draft';
            $deliveryOrder->delivered_by = null;
            $deliveryOrder->delivered_at = null;
            $deliveryOrder->save();
            $this->auditSales($this->auditLogService, 'delivery_order.reopened', 'sales', $deliveryOrder, 'delivery_number');

            return $this->deliver($this->updateDraft($deliveryOrder->refresh(), $data));
        });
    }

    /**
     * Hapus delivery order. Yang belum delivered tidak punya efek stok, jadi
     * dihapus permanen; yang sudah delivered di-void lalu ditandai terhapus.
     */
    public function delete(DeliveryOrder $deliveryOrder, ?string $reason = null): void
    {
        DocumentLock::run($deliveryOrder, function () use ($deliveryOrder, $reason): void {
            $this->changePolicy()->assertDocumentChange(
                TransactionPolicyService::CHANGE_DELETE,
                TransactionModule::SALES,
                (string) $deliveryOrder->status,
                $this->dependents($deliveryOrder),
                $deliveryOrder->delivery_date?->toDateString(),
                ['draft', 'ready', 'cancelled'],
            );

            $reason = trim((string) $reason);

            if ($deliveryOrder->status !== 'delivered') {
                $this->auditSales($this->auditLogService, 'delivery_order.deleted', 'sales', $deliveryOrder, 'delivery_number', ['reason' => $reason, 'permanent' => true]);
                $deliveryOrder->lines()->delete();
                $deliveryOrder->forceDelete();

                return;
            }

            $voided = $this->void($deliveryOrder, $this->deleteVoidReason($reason));
            $this->markVoidedDocumentDeleted($voided, $reason);
            $this->auditSales($this->auditLogService, 'delivery_order.deleted', 'sales', $voided, 'delivery_number', ['reason' => $reason, 'permanent' => false]);
        });
    }

    /**
     * Faktur dan retur yang dibuat dari DO ini.
     *
     * @return list<string>
     */
    public function dependents(DeliveryOrder $deliveryOrder): array
    {
        $deps = app(TransactionDependents::class);

        return array_merge(
            $deps->documents('faktur penjualan', SalesInvoice::query()->where('delivery_order_id', $deliveryOrder->id)->where('status', '!=', 'void')->pluck('invoice_number')),
            $deps->documents('retur penjualan', SalesReturn::query()->where('delivery_order_id', $deliveryOrder->id)->where('status', '!=', 'void')->pluck('return_number')),
        );
    }

    /**
     * Efek pengiriman: mutasi stok keluar dan jumlah terkirim di SO. Dipakai
     * bersama void & edit-setelah-dikirim.
     *
     * @return array<int>
     */
    private function reverseDeliveryEffects(DeliveryOrder $deliveryOrder, string $reason): array
    {
        $deliveryOrder->load('lines', 'salesOrder');
        $movementIds = $this->voidEffectService->voidStockMovementsForSource('delivery_order', (int) $deliveryOrder->id, $reason);
        if ($deliveryOrder->status === 'delivered') {
            foreach ($deliveryOrder->lines as $line) {
                if ($line->sales_order_line_id && ($orderLine = SalesOrderLine::query()->lockForUpdate()->find($line->sales_order_line_id))) {
                    $orderLine->delivered_quantity = max(0, (float) $orderLine->delivered_quantity - (float) $line->quantity);
                    $orderLine->save();
                }
            }
            if ($deliveryOrder->salesOrder) {
                $this->salesOrderService->refreshDeliveryStatus($deliveryOrder->salesOrder);
            }
        }

        return $movementIds;
    }

    private function guardDeliveryVoidDate(DeliveryOrder $deliveryOrder): void
    {
        $check = $this->dateGuardService->check((string) $deliveryOrder->delivery_date, 'void', 'sales');
        if ($check->denied()) {
            $arr = $check->toArray();
            throw ApiException::make((string) $arr['code'], (string) $arr['message'], 422, (array) $arr['reasons'], (array) $arr['meta']);
        }
    }

    public function markReady(DeliveryOrder $deliveryOrder): DeliveryOrder
    {
        return DocumentLock::run($deliveryOrder, function () use ($deliveryOrder): DeliveryOrder {
            return $this->transition($deliveryOrder, 'ready', 'ready_by', 'ready_at', ['draft']);
        });
    }

    public function ship(DeliveryOrder $deliveryOrder): DeliveryOrder
    {
        return DocumentLock::run($deliveryOrder, function () use ($deliveryOrder): DeliveryOrder {
            return $this->transition($deliveryOrder, 'shipped', 'shipped_by', 'shipped_at', ['draft', 'ready']);
        });
    }

    public function deliver(DeliveryOrder $deliveryOrder): DeliveryOrder
    {
        return DocumentLock::run($deliveryOrder, function () use ($deliveryOrder): DeliveryOrder {
            if ($deliveryOrder->status === 'delivered') {
                throw ApiException::make('DOCUMENT_ALREADY_POSTED', 'Document has already been posted.', 422);
            }
            if (! in_array($deliveryOrder->status, ['draft', 'ready', 'shipped'], true)) {
                throw ApiException::make('INVALID_DELIVERY_ORDER_STATUS', 'Delivery order cannot be delivered from current status.', 422);
            }

            $this->validateRemainingQuantities($deliveryOrder->lines()->get()->toArray());
            $deliveryOrder->load('lines', 'salesOrder');
            $this->validateStockWarehousesForSalesLines($deliveryOrder->lines->toArray());
            foreach ($deliveryOrder->lines as $line) {
                if ($line->sales_order_line_id) {
                    $orderLine = SalesOrderLine::query()->lockForUpdate()->findOrFail($line->sales_order_line_id);
                    $orderLine->delivered_quantity = (float) $orderLine->delivered_quantity + (float) $line->quantity;
                    $orderLine->save();
                }
            } $deliveryOrder->status = 'delivered';
            $deliveryOrder->delivered_by = auth()->id();
            $deliveryOrder->delivered_at = now();
            $deliveryOrder->save();
            $this->inventoryIntegration->createSalesOutFromDeliveryOrder($deliveryOrder);
            if ($deliveryOrder->salesOrder) {
                $this->salesOrderService->refreshDeliveryStatus($deliveryOrder->salesOrder);
            }

            return $deliveryOrder->refresh()->load('lines', 'customer', 'salesOrder');
        });
    }

    public function cancel(DeliveryOrder $deliveryOrder, ?string $reason = null): DeliveryOrder
    {
        return DocumentLock::run($deliveryOrder, function () use ($deliveryOrder, $reason): DeliveryOrder {
            $deliveryOrder->cancel_reason = $reason;

            return $this->transition($deliveryOrder, 'cancelled', 'cancelled_by', 'cancelled_at', ['draft', 'ready', 'shipped']);
        });
    }

    public function void(DeliveryOrder $deliveryOrder, ?string $reason = null): DeliveryOrder
    {
        return DocumentLock::run($deliveryOrder, function () use ($deliveryOrder, $reason): DeliveryOrder {
            if (! in_array($deliveryOrder->status, ['draft', 'ready', 'shipped', 'delivered'], true)) {
                throw ApiException::make('INVALID_DELIVERY_ORDER_STATUS', 'Invalid delivery order status transition.', 422);
            }
            $reason = $this->voidEffectService->requireReason($reason);
            $check = $this->dateGuardService->check((string) $deliveryOrder->delivery_date, 'void', 'sales');
            if ($check->denied()) {
                $arr = $check->toArray();
                throw ApiException::make((string) $arr['code'], (string) $arr['message'], 422, (array) $arr['reasons'], (array) $arr['meta']);
            }
            if (SalesInvoice::query()->where('delivery_order_id', $deliveryOrder->id)->where('status', '!=', 'void')->exists()) {
                throw ApiException::make('DELIVERY_ORDER_HAS_INVOICE', 'Void linked sales invoices before voiding this delivery order.', 422);
            }

            $movementIds = $this->reverseDeliveryEffects($deliveryOrder, $reason);
            $deliveryOrder->status = 'void';
            $deliveryOrder->voided_by = auth()->id();
            $deliveryOrder->voided_at = now();
            $deliveryOrder->void_reason = $reason;
            $deliveryOrder->save();
            $this->auditSales($this->auditLogService, 'delivery_order.voided', 'sales', $deliveryOrder, 'delivery_number', ['reason' => $reason, 'reversed_stock_movement_ids' => $movementIds]);

            return $deliveryOrder->refresh()->load('lines', 'customer', 'salesOrder');
        });
    }

    /**
     * Gudang baris jatuh ke gudang header, lalu gudang default; satuan dari
     * produk. Form DO hanya mengisi gudang di header -- tanpa ini "Konfirmasi
     * Terima" ditolak WAREHOUSE_REQUIRED/UNIT_REQUIRED.
     */
    private function normalizeDeliveryLines(array $lines, ?int $headerWarehouseId = null): array
    {
        $fallbackWarehouseId = $headerWarehouseId
            ?? Warehouse::query()->where('is_default', true)->where('is_active', true)->value('id');

        return array_values(array_map(function (array $line, int $i) use ($fallbackWarehouseId): array {
            $product = ! empty($line['product_id']) ? Product::query()->find((int) $line['product_id']) : null;
            $normalized = ['sales_order_line_id' => $line['sales_order_line_id'] ?? null, 'product_id' => $line['product_id'] ?? null, 'product_code' => $line['product_code'] ?? null, 'description' => $line['description'], 'quantity' => (float) $line['quantity'], 'unit_id' => $line['unit_id'] ?? $product?->unit_id, 'warehouse_id' => $line['warehouse_id'] ?? $fallbackWarehouseId, 'department_id' => $line['department_id'] ?? null, 'project_id' => $line['project_id'] ?? null, 'source_line_type' => $line['source_line_type'] ?? null, 'source_line_id' => $line['source_line_id'] ?? null, 'sort_order' => $line['sort_order'] ?? $i, 'metadata' => $line['metadata'] ?? null];
            app(BusinessReferenceValidator::class)->transactionalLine($normalized);

            return $normalized;
        }, $lines, array_keys($lines)));
    }

    /**
     * `delivered_quantity` baru bertambah saat pengiriman diposting, jadi jumlah dokumen
     * ini sendiri belum terhitung di sana dan tidak boleh ditambahkan lagi ke sisanya.
     */
    private function validateRemainingQuantities(array $lines): void
    {
        // Kunci dulu baris pesanannya: faktur langsung yang diposting bersamaan harus sudah terhitung.
        $orderLineIds = SalesOrderLine::query()->whereKey(array_values(array_filter(array_column($lines, 'sales_order_line_id'))))->orderBy('id')->lockForUpdate()->pluck('id')->all();
        $billed = OrderMovementGuard::directlyBilled(OrderMovementGuard::SALES, $orderLineIds);
        foreach ($lines as $line) {
            if (empty($line['sales_order_line_id'])) {
                continue;
            } $orderLine = SalesOrderLine::query()->lockForUpdate()->findOrFail((int) $line['sales_order_line_id']);
            $remaining = (float) $orderLine->quantity - (float) $orderLine->delivered_quantity;
            $direct = $billed[$orderLine->id] ?? 0.0;
            if ($direct > 0 && (float) $line['quantity'] > round($remaining - $direct, 4)) {
                throw OrderMovementGuard::alreadyBilled(OrderMovementGuard::SALES);
            }
            if ((float) $line['quantity'] > $remaining) {
                throw ApiException::make('DELIVERY_QUANTITY_EXCEEDS_REMAINING', 'Jumlah yang dikirim melebihi sisa pesanan penjualan. Tulis kelebihannya di baris baru.', 422);
            }
        }
    }

    private function transition(DeliveryOrder $deliveryOrder, string $status, string $userField, string $dateField, array $from): DeliveryOrder
    {
        if (! in_array($deliveryOrder->status, $from, true)) {
            throw ApiException::make('INVALID_DELIVERY_ORDER_STATUS', 'Invalid delivery order status transition.', 422);
        } $deliveryOrder->status = $status;
        $deliveryOrder->{$userField} = auth()->id();
        $deliveryOrder->{$dateField} = now();
        $deliveryOrder->save();

        return $deliveryOrder->refresh()->load('lines', 'customer', 'salesOrder');
    }

    private function guardConvertibleSource(string $status, string $source): void
    {
        if (in_array($status, ['cancelled', 'void', 'closed'], true)) {
            throw ApiException::make('SOURCE_NOT_CONVERTIBLE', ucfirst($source).' is not available for conversion.', 422);
        }
    }

    /**
     * Gudang header bila semua barang masuk satu gudang, supaya form menampilkan gudang yang dipakai.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function sharedWarehouseId(array $lines): ?int
    {
        $ids = array_values(array_unique(array_filter(array_column($lines, 'warehouse_id'))));

        return count($ids) === 1 ? (int) $ids[0] : null;
    }
}
