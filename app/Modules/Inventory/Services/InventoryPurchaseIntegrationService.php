<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\MasterData\Models\Product;
use App\Modules\Purchase\Models\GoodsReceipt;
use App\Modules\Purchase\Models\PurchaseOrderLine;
use App\Modules\Purchase\Models\PurchaseReturn;
use App\Modules\Purchase\Models\VendorBill;
use App\Modules\Purchase\Services\PurchaseAccountResolverService;
use App\Shared\Costing\NetUnitCost;

class InventoryPurchaseIntegrationService
{
    public function __construct(
        private readonly StockMovementService $stockMovementService,
        private readonly PurchaseAccountResolverService $accountResolver,
    ) {}

    public function createPurchaseInFromGoodsReceipt(GoodsReceipt $goodsReceipt): ?StockMovement
    {
        $goodsReceipt->loadMissing('lines');
        $existing = StockMovement::query()
            ->where('source_type', 'goods_receipt')
            ->where('source_id', (int) $goodsReceipt->id)
            ->whereIn('status', ['draft', 'posted'])
            ->first();
        if ($existing) {
            return $existing;
        }

        $lines = [];
        foreach ($goodsReceipt->lines as $ln) {
            if (! $ln->product_id || ! $ln->warehouse_id) {
                continue;
            }
            $product = Product::query()->findOrFail((int) $ln->product_id);
            if (! (bool) $product->is_stock_item) {
                continue;
            }

            $unitCost = 0.0;
            if ($ln->purchase_order_line_id) {
                $poLine = PurchaseOrderLine::query()->find($ln->purchase_order_line_id);
                if ($poLine) {
                    // Setelah diskon, sama dengan nilai yang nanti ditagihkan; harga kotor membuat GRNI bersisa.
                    $poLine->loadMissing('purchaseOrder.lines');
                    $order = $poLine->purchaseOrder;
                    $unitCost = NetUnitCost::of(
                        (float) $poLine->subtotal_after_discount,
                        (float) $poLine->quantity,
                        (float) $order->lines->sum('subtotal_after_discount'),
                        (float) $order->subtotal_after_discount,
                    );
                }
            }
            // GR dari Finlite Gudang tanpa PO membawa harga beli yang dicatat petugas gudang.
            if ($unitCost <= 0 && isset($ln->metadata['gudang_unit_cost'])) {
                $unitCost = (float) $ln->metadata['gudang_unit_cost'];
            }
            // GR tanpa PO tidak membawa harga: nilai dengan rata-rata persediaan
            // saat ini, supaya jurnal persediaan tidak bernilai nol (ditolak).
            if ($unitCost <= 0) {
                $unitCost = (float) (StockBalance::query()
                    ->where('product_id', (int) $ln->product_id)
                    ->where('warehouse_id', (int) $ln->warehouse_id)
                    ->value('average_cost') ?? 0);
            }

            $lines[] = [
                'product_id' => (int) $ln->product_id,
                'inventory_account_id' => $this->accountResolver->getInventoryAccountIdForLine(['product_id' => $ln->product_id]),
                'inventory_interim_account_id' => $this->accountResolver->getInventoryInterimAccountIdForLine(['product_id' => $ln->product_id]),
                'warehouse_id' => (int) $ln->warehouse_id,
                'unit_id' => (int) $ln->unit_id,
                'quantity' => (float) $ln->quantity,
                'unit_cost' => $unitCost,
                'department_id' => $ln->department_id,
                'project_id' => $ln->project_id,
                'source_line_type' => 'goods_receipt_line',
                'source_line_id' => (int) $ln->id,
                'sort_order' => (int) ($ln->sort_order ?? 0),
            ];
        }

        if ($lines === []) {
            return null;
        }

        return $this->stockMovementService->createAndPost([
            'movement_date' => (string) $goodsReceipt->receipt_date,
            'movement_type' => 'purchase_in',
            'source_type' => 'goods_receipt',
            'source_id' => (int) $goodsReceipt->id,
            'source_number' => $goodsReceipt->receipt_number ?? null,
            'source_revision' => $goodsReceipt->revision_no ?? null,
            'description' => 'Purchase in from goods receipt '.($goodsReceipt->receipt_number ?? $goodsReceipt->id),
            'lines' => $lines,
        ]);
    }

    public function createPurchaseInFromVendorBill(VendorBill $bill): ?StockMovement
    {
        if (! $this->shouldCreateStockFromVendorBill($bill)) {
            return null;
        }

        $bill->loadMissing('lines');
        $existing = StockMovement::query()
            ->where('source_type', 'vendor_bill')
            ->where('source_id', (int) $bill->id)
            ->whereIn('status', ['draft', 'posted'])
            ->first();
        if ($existing) {
            return $existing;
        }

        $linesNetTotal = (float) $bill->lines->sum('subtotal_after_discount');
        $lines = [];
        foreach ($bill->lines as $ln) {
            if (! $ln->product_id || ! $ln->warehouse_id) {
                continue;
            }
            $product = Product::query()->findOrFail((int) $ln->product_id);
            if (! (bool) $product->is_stock_item) {
                continue;
            }
            $lines[] = [
                'product_id' => (int) $ln->product_id,
                'inventory_account_id' => $this->accountResolver->getInventoryAccountIdForLine($ln),
                'warehouse_id' => (int) $ln->warehouse_id,
                'unit_id' => (int) $ln->unit_id,
                'quantity' => (float) $ln->quantity,
                'unit_cost' => NetUnitCost::of((float) $ln->subtotal_after_discount, (float) $ln->quantity, $linesNetTotal, (float) $bill->subtotal_after_discount),
                'department_id' => $ln->department_id,
                'project_id' => $ln->project_id,
                'source_line_type' => 'vendor_bill_line',
                'source_line_id' => (int) $ln->id,
                'sort_order' => (int) ($ln->sort_order ?? 0),
            ];
        }

        if ($lines === []) {
            return null;
        }

        return $this->stockMovementService->createAndPost([
            'movement_date' => (string) $bill->bill_date,
            'movement_type' => 'purchase_in',
            'source_type' => 'vendor_bill',
            'source_id' => (int) $bill->id,
            'source_number' => $bill->bill_number ?? null,
            'source_revision' => $bill->revision_no ?? null,
            'description' => 'Purchase in from vendor bill '.($bill->bill_number ?? $bill->id),
            'lines' => $lines,
        ]);
    }

    public function createPurchaseReturnOut(PurchaseReturn $return): ?StockMovement
    {
        $return->loadMissing('lines');
        $existing = StockMovement::query()
            ->where('source_type', 'purchase_return')
            ->where('source_id', (int) $return->id)
            ->whereIn('status', ['draft', 'posted'])
            ->first();
        if ($existing) {
            return $existing;
        }

        $lines = [];
        foreach ($return->lines as $ln) {
            if (! $ln->product_id || ! $ln->warehouse_id) {
                continue;
            }
            $product = Product::query()->findOrFail((int) $ln->product_id);
            if (! (bool) $product->is_stock_item) {
                continue;
            }
            $lines[] = [
                'product_id' => (int) $ln->product_id,
                'inventory_account_id' => $this->accountResolver->getInventoryAccountIdForLine(['product_id' => $ln->product_id]),
                'warehouse_id' => (int) $ln->warehouse_id,
                'unit_id' => (int) $ln->unit_id,
                'quantity' => (float) $ln->quantity,
                'unit_cost' => 0,
                'department_id' => $ln->department_id,
                'project_id' => $ln->project_id,
                'source_line_type' => 'purchase_return_line',
                'source_line_id' => (int) $ln->id,
                'sort_order' => (int) ($ln->sort_order ?? 0),
            ];
        }

        if ($lines === []) {
            return null;
        }

        return $this->stockMovementService->createAndPost([
            'movement_date' => (string) $return->return_date,
            'movement_type' => 'purchase_return_out',
            'source_type' => 'purchase_return',
            'source_id' => (int) $return->id,
            'source_number' => $return->return_number ?? null,
            'source_revision' => $return->revision_no ?? null,
            'description' => 'Purchase return stock out '.($return->return_number ?? $return->id),
            'lines' => $lines,
        ]);
    }

    public function shouldCreateStockFromVendorBill(VendorBill $bill): bool
    {
        if (! (bool) config('inventory.allow_vendor_bill_direct_stock_receipt', true)) {
            return false;
        }
        if (! empty($bill->goods_receipt_id)) {
            return false;
        }

        return true;
    }
}
