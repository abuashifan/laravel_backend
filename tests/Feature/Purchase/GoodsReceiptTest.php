<?php

namespace Tests\Feature\Purchase;

use App\Modules\Inventory\Models\StockMovement;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Models\Unit;
use App\Modules\MasterData\Models\Warehouse;
use App\Modules\Purchase\Models\GoodsReceipt;
use App\Modules\Purchase\Models\PurchaseOrder;
use App\Modules\Purchase\Models\PurchaseOrderLine;
use App\Shared\Models\CompanyAccountingSetting;
use Illuminate\Support\Facades\DB;

class GoodsReceiptTest extends PurchaseTestCase
{
    public function test_create_goods_receipt_directly(): void
    {
        $ctx = $this->setUpTenant();

        $this->postJson('/api/purchase/goods-receipts', $this->goodsReceiptPayload(), $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'draft');

        $this->assertDatabaseCount('goods_receipts', 1, 'tenant');
        $this->assertDatabaseCount('goods_receipt_lines', 1, 'tenant');
    }

    public function test_create_goods_receipt_from_purchase_order(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->createOrder($ctx);

        $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order['id'], [], $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.purchase_order_id', $order['id'])
            ->assertJsonPath('data.lines.0.purchase_order_line_id', $order['lines'][0]['id']);
    }

    public function test_simple_auto_post_without_approval_receives_on_create(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->createOrder($ctx);
        $line = ['purchase_order_line_id' => $order['lines'][0]['id'], 'description' => 'Goods', 'quantity' => 1];
        $path = '/api/purchase/goods-receipts/from-purchase-order/'.$order['id'];
        $mode = ['transaction_workflow_mode' => 'simple_auto_post', 'auto_post_transactions' => true];

        CompanyAccountingSetting::query()->where('company_id', $ctx['company']->id)->update($mode + ['approval_enabled' => true]);
        $draft = $this->postJson($path, ['lines' => [$line]], $ctx['headers'])->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
        $this->deleteJson('/api/purchase/goods-receipts/'.$draft, [], $ctx['headers'])->assertOk();

        CompanyAccountingSetting::query()->where('company_id', $ctx['company']->id)->update(['approval_enabled' => false]);
        $this->postJson($path, ['lines' => [$line]], $ctx['headers'])->assertCreated()->assertJsonPath('data.status', 'received');
        $this->assertSame(1.0, (float) PurchaseOrderLine::query()->find($order['lines'][0]['id'])->received_quantity);
        $this->assertSame('partially_received', PurchaseOrder::query()->find($order['id'])->status);
    }

    public function test_receipt_from_order_needs_a_warehouse_and_uses_the_chosen_one(): void
    {
        $ctx = $this->setUpTenant();
        $unit = Unit::query()->create(['code' => 'GPC', 'name' => 'Pcs gula', 'is_active' => true]);
        $product = Product::query()->create(['product_code' => 'AP-1', 'product_name' => 'Gula', 'product_type' => 'goods', 'is_stock_item' => true, 'unit_id' => $unit->id, 'is_active' => true]);
        $lines = ['is_taxable' => false, 'lines' => [['product_id' => $product->id, 'description' => 'Gula', 'quantity' => 2, 'unit_price' => 1000, 'warehouse_id' => null]]];
        Warehouse::query()->update(['is_default' => false]);
        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload($lines), $ctx['headers'])->assertCreated()->json('data.id');
        $path = '/api/purchase/goods-receipts/from-purchase-order/'.$order;

        $this->postJson($path, [], $ctx['headers'])->assertUnprocessable()->assertJsonPath('code', 'WAREHOUSE_REQUIRED');
        $this->assertDatabaseCount('goods_receipts', 0, 'tenant');

        // Gudang yang dipilih menang atas gudang default yang tercatat di baris pesanan.
        $default = Warehouse::query()->create(['code' => 'GW1', 'name' => 'Utama', 'is_default' => true, 'is_active' => true]);
        $chosen = Warehouse::query()->create(['code' => 'GW2', 'name' => 'Cabang', 'is_default' => false, 'is_active' => true]);
        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload($lines), $ctx['headers'])->assertCreated()
            ->assertJsonPath('data.lines.0.warehouse_id', $default->id)->json('data.id');
        $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order, ['warehouse_id' => $chosen->id], $ctx['headers'])->assertCreated()
            ->assertJsonPath('data.warehouse_id', $chosen->id)->assertJsonPath('data.lines.0.warehouse_id', $chosen->id);
    }

    public function test_partial_receipt_works_and_updates_purchase_order_status(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->createOrder($ctx);

        $receipt = $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order['id'], [
            'lines' => [[
                'purchase_order_line_id' => $order['lines'][0]['id'],
                'description' => $order['lines'][0]['description'],
                'quantity' => 1,
            ]],
        ], $ctx['headers'])->assertStatus(201)->json('data');

        $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/receive', [], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'received');

        $this->assertSame(1.0, (float) PurchaseOrderLine::query()->find($order['lines'][0]['id'])->received_quantity);
        $this->assertSame('partially_received', PurchaseOrder::query()->find($order['id'])->status);
    }

    public function test_multiple_goods_receipts_from_one_purchase_order_work(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->createOrder($ctx);

        foreach ([1, 1] as $qty) {
            $receipt = $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order['id'], [
                'lines' => [[
                    'purchase_order_line_id' => $order['lines'][0]['id'],
                    'description' => $order['lines'][0]['description'],
                    'quantity' => $qty,
                ]],
            ], $ctx['headers'])->assertStatus(201)->json('data');
            $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/receive', [], $ctx['headers'])->assertStatus(200);
        }

        $this->assertSame(2.0, (float) PurchaseOrderLine::query()->find($order['lines'][0]['id'])->received_quantity);
        $this->assertSame('received', PurchaseOrder::query()->find($order['id'])->status);
    }

    public function test_saving_a_receipt_requires_a_warehouse_for_stock_items_but_not_for_converted_drafts(): void
    {
        $ctx = $this->setUpTenant();

        // Form simpan: produk berstok tanpa gudang ditolak, ditandai di barisnya.
        $payload = $this->goodsReceiptPayload();
        unset($payload['lines'][0]['warehouse_id']);
        $this->postJson('/api/purchase/goods-receipts', $payload, $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['lines.0.warehouse_id', 'warehouse_id']);

        // Gudang di header cukup.
        $payload['warehouse_id'] = $this->defaultWarehouseId;
        $this->postJson('/api/purchase/goods-receipts', $payload, $ctx['headers'])->assertStatus(201);

        // Draft yang dibuat otomatis dari PO tetap boleh tanpa gudang agar bisa dilengkapi di form.
        $order = $this->createOrder($ctx);
        $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201);
    }

    public function test_purchase_order_list_can_be_limited_to_orders_with_quantity_left_to_receive(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings(interim: true);
        $open = $this->createOrder($ctx);
        $done = $this->createOrder($ctx);
        foreach ([$open, $done] as $order) {
            $this->patchJson('/api/purchase/orders/'.$order['id'].'/approve', [], $ctx['headers'])->assertOk();
            $this->patchJson('/api/purchase/orders/'.$order['id'].'/confirm', [], $ctx['headers'])->assertOk();
        }

        // Terima penuh PO kedua.
        $receipt = $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$done['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/receive', [], $ctx['headers'])->assertOk();

        $resp = $this->getJson('/api/purchase/orders?receivable=1&per_page=50&page=1', $ctx['headers'])->assertOk();
        $ids = collect($resp->json('data.data'))->pluck('id')->all();
        $this->assertContains($open['id'], $ids);
        $this->assertNotContains($done['id'], $ids);

        // Tanpa filter, keduanya tampil.
        $all = collect($this->getJson('/api/purchase/orders?per_page=50&page=1', $ctx['headers'])->json('data.data'))->pluck('id')->all();
        $this->assertContains($done['id'], $all);

        // Pesan penolakan berbahasa Indonesia.
        $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$done['id'], [], $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'PURCHASE_ORDER_ALREADY_RECEIVED');
    }

    public function test_cannot_receive_more_than_remaining_purchase_order_quantity(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->createOrder($ctx);

        $receipt = $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order['id'], [
            'lines' => [[
                'purchase_order_line_id' => $order['lines'][0]['id'],
                'description' => $order['lines'][0]['description'],
                'quantity' => 3,
            ]],
        ], $ctx['headers'])->assertStatus(201)->json('data');

        $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/receive', [], $ctx['headers'])->assertStatus(422);
    }

    public function test_goods_receipt_does_not_create_stock_movement_or_journal(): void
    {
        $ctx = $this->setUpTenant();
        // Baris non-stok: goods receipt tidak menyentuh persediaan → tanpa pergerakan stok/jurnal.
        $nonStock = (int) Product::query()->create([
            'product_code' => 'NS-GR', 'product_name' => 'Service Item', 'product_type' => 'service',
            'unit_id' => $this->defaultUnitId, 'is_stock_item' => false, 'is_active' => true,
        ])->id;
        $receipt = $this->postJson('/api/purchase/goods-receipts', $this->goodsReceiptPayload([
            'lines' => [['product_id' => $nonStock, 'description' => 'Service Item', 'quantity' => 2, 'unit_id' => $this->defaultUnitId]],
        ]), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/receive', [], $ctx['headers'])->assertStatus(200);

        $this->assertSame(0, DB::connection('tenant')->table('journal_entries')->count());
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_cancel_goods_receipt(): void
    {
        $ctx = $this->setUpTenant();
        $receipt = $this->postJson('/api/purchase/goods-receipts', $this->goodsReceiptPayload(), $ctx['headers'])->assertStatus(201)->json('data');

        $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/cancel', ['reason' => 'Duplicate'], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled');
    }

    public function test_void_goods_receipt_reverses_purchase_order_received_quantity(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings(interim: true);
        $order = $this->createOrder($ctx);
        $receipt = $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/receive', [], $ctx['headers'])->assertStatus(200);

        $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/void', ['reason' => 'Wrong receipt'], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'void');

        $this->assertSame(0.0, (float) PurchaseOrderLine::query()->find($order['lines'][0]['id'])->received_quantity);
    }

    public function test_deleting_receipt_returns_order_to_confirmed_each_time(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings(interim: true);
        $this->patchJson('/api/settings/company/accounting', ['transaction_edit_mode' => 'open'], $ctx['headers'])->assertOk();
        $order = $this->createOrder($ctx);

        foreach ([1, 2] as $round) {
            $receipt = $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
            $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/receive', [], $ctx['headers'])->assertOk();
            $this->assertSame('received', PurchaseOrder::query()->find($order['id'])->status, "putaran {$round}");

            $this->deleteJson('/api/purchase/goods-receipts/'.$receipt['id'], ['reason' => 'salah'], $ctx['headers'])->assertOk();

            $this->assertSame(0.0, (float) PurchaseOrderLine::query()->where('purchase_order_id', $order['id'])->sum('received_quantity'), "putaran {$round}");
            $this->assertSame('confirmed', PurchaseOrder::query()->find($order['id'])->status, "putaran {$round}");
        }
    }

    public function test_permission_denied_for_viewer(): void
    {
        $ctx = $this->setUpTenant('viewer');
        $this->postJson('/api/purchase/goods-receipts', $this->goodsReceiptPayload(), $ctx['headers'])->assertStatus(403);
    }

    public function test_tenant_isolation(): void
    {
        $ctxA = $this->setUpTenant();
        $this->postJson('/api/purchase/goods-receipts', $this->goodsReceiptPayload(), $ctxA['headers'])->assertStatus(201);

        $ctxB = $this->setUpTenant();
        $this->assertSame(0, GoodsReceipt::query()->count());

        $this->getJson('/api/purchase/goods-receipts', $ctxB['headers'])
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    private function createOrder(array $ctx): array
    {
        return $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload([
            'is_taxable' => false,
        ]), $ctx['headers'])->assertStatus(201)->json('data');
    }
}
