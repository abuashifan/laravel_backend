<?php

namespace Tests\Feature\Sales;

use App\Modules\Inventory\Models\StockMovement;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Models\Unit;
use App\Modules\MasterData\Models\Warehouse;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesOrderLine;
use App\Shared\Models\CompanyAccountingSetting;
use Illuminate\Support\Facades\DB;

class DeliveryOrderTest extends SalesTestCase
{
    public function test_create_delivery_order_directly(): void
    {
        $ctx = $this->setUpTenant();

        $this->postJson('/api/sales/delivery-orders', $this->deliveryPayload(), $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.lines.0.quantity', 2);

        $this->assertDatabaseCount('delivery_orders', 1, 'tenant');
        $this->assertDatabaseCount('delivery_order_lines', 1, 'tenant');
    }

    public function test_create_delivery_order_from_sales_order(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->createSalesOrder($ctx);

        $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order['id'], [], $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.sales_order_id', $order['id'])
            ->assertJsonPath('data.lines.0.sales_order_line_id', $order['lines'][0]['id']);
    }

    public function test_delivery_needs_a_warehouse_and_uses_the_chosen_one(): void
    {
        $ctx = $this->setUpTenant();
        $unit = Unit::query()->create(['code' => 'PCS', 'name' => 'Pcs', 'is_active' => true]);
        $product = Product::query()->create(['product_code' => 'AP-1', 'product_name' => 'Gula', 'product_type' => 'goods', 'is_stock_item' => true, 'unit_id' => $unit->id, 'is_active' => true]);
        $line = ['product_id' => $product->id, 'description' => 'Gula', 'quantity' => 2];
        $order = $this->createSalesOrder($ctx, ['lines' => [$line]])['id'];

        $this->postJson('/api/sales/delivery-orders', $this->deliveryPayload(['lines' => [$line]]), $ctx['headers'])
            ->assertUnprocessable()->assertJsonValidationErrors(['warehouse_id', 'lines.0.warehouse_id']);
        $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order, [], $ctx['headers'])
            ->assertUnprocessable()->assertJsonPath('code', 'WAREHOUSE_REQUIRED');
        $this->assertDatabaseCount('delivery_orders', 0, 'tenant');

        // Gudang yang dipilih menang atas gudang default yang tercatat di baris pesanan.
        Warehouse::query()->create(['code' => 'W1', 'name' => 'Utama', 'is_default' => true, 'is_active' => true]);
        $chosen = Warehouse::query()->create(['code' => 'W2', 'name' => 'Cabang', 'is_default' => false, 'is_active' => true]);
        $order = $this->createSalesOrder($ctx, ['lines' => [$line]])['id'];
        $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order, ['warehouse_id' => $chosen->id], $ctx['headers'])
            ->assertCreated()->assertJsonPath('data.warehouse_id', $chosen->id)->assertJsonPath('data.lines.0.warehouse_id', $chosen->id);
    }

    public function test_simple_auto_post_without_approval_delivers_on_create(): void
    {
        $ctx = $this->setUpTenant();
        CompanyAccountingSetting::query()->where('company_id', $ctx['company']->id)->update([
            'transaction_workflow_mode' => 'simple_auto_post',
            'auto_post_transactions' => true,
            'approval_enabled' => false,
        ]);
        $order = $this->createSalesOrder($ctx, ['lines' => [['description' => 'Goods', 'quantity' => 10, 'unit_price' => 100]]]);

        $delivery = $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order['id'], [
            'lines' => [['sales_order_line_id' => $order['lines'][0]['id'], 'description' => 'Goods', 'quantity' => 4]],
        ], $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'delivered')
            ->json('data');

        $this->assertNotNull($delivery['delivered_by']);
        $this->assertNotNull($delivery['delivered_at']);
        $this->assertSame(4.0, (float) SalesOrderLine::query()->find($order['lines'][0]['id'])->delivered_quantity);
        $this->assertSame('partially_delivered', SalesOrder::query()->find($order['id'])->status);
    }

    public function test_delivery_order_stays_draft_when_approval_is_enabled_even_in_simple_mode(): void
    {
        $ctx = $this->setUpTenant();
        CompanyAccountingSetting::query()->where('company_id', $ctx['company']->id)->update([
            'transaction_workflow_mode' => 'simple_auto_post',
            'auto_post_transactions' => true,
            'approval_enabled' => true,
        ]);
        $order = $this->createSalesOrder($ctx);

        $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order['id'], [], $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.delivered_by', null);
        $this->assertSame(0.0, (float) SalesOrderLine::query()->find($order['lines'][0]['id'])->delivered_quantity);
    }

    public function test_partial_delivery_works(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->createSalesOrder($ctx, ['lines' => [['description' => 'Goods', 'quantity' => 10, 'unit_price' => 100]]]);

        $delivery = $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order['id'], [
            'lines' => [[
                'sales_order_line_id' => $order['lines'][0]['id'],
                'description' => 'Goods',
                'quantity' => 4,
            ]],
        ], $ctx['headers'])->assertStatus(201)->json('data');

        $this->patchJson('/api/sales/delivery-orders/'.$delivery['id'].'/deliver', [], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'delivered');

        $this->assertSame(4.0, (float) SalesOrderLine::query()->find($order['lines'][0]['id'])->delivered_quantity);
        $this->assertSame('partially_delivered', SalesOrder::query()->find($order['id'])->status);
    }

    public function test_multiple_delivery_orders_from_one_sales_order_work(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->createSalesOrder($ctx, ['lines' => [['description' => 'Goods', 'quantity' => 10, 'unit_price' => 100]]]);
        $lineId = $order['lines'][0]['id'];

        foreach ([4, 6] as $quantity) {
            $delivery = $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order['id'], [
                'lines' => [['sales_order_line_id' => $lineId, 'description' => 'Goods', 'quantity' => $quantity]],
            ], $ctx['headers'])->assertStatus(201)->json('data');

            $this->patchJson('/api/sales/delivery-orders/'.$delivery['id'].'/deliver', [], $ctx['headers'])->assertStatus(200);
        }

        $this->assertSame(10.0, (float) SalesOrderLine::query()->find($lineId)->delivered_quantity);
        $this->assertSame('delivered', SalesOrder::query()->find($order['id'])->status);
    }

    public function test_cannot_deliver_more_than_remaining_sales_order_quantity(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->createSalesOrder($ctx, ['lines' => [['description' => 'Goods', 'quantity' => 5, 'unit_price' => 100]]]);

        $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order['id'], [
            'lines' => [['sales_order_line_id' => $order['lines'][0]['id'], 'description' => 'Goods', 'quantity' => 6]],
        ], $ctx['headers'])->assertStatus(422);
    }

    public function test_second_full_delivery_of_the_same_order_is_rejected(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->createSalesOrder($ctx, ['lines' => [['description' => 'Goods', 'quantity' => 5, 'unit_price' => 100]]]);
        $first = $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $second = $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201)->json('data');

        $this->patchJson('/api/sales/delivery-orders/'.$first['id'].'/deliver', [], $ctx['headers'])->assertStatus(200);
        $this->patchJson('/api/sales/delivery-orders/'.$second['id'].'/deliver', [], $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'DELIVERY_QUANTITY_EXCEEDS_REMAINING');
        $this->assertSame(5.0, (float) SalesOrderLine::query()->find($order['lines'][0]['id'])->delivered_quantity);
    }

    public function test_delivered_quantity_updates_sales_order_line_and_status(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->createSalesOrder($ctx, ['lines' => [['description' => 'Goods', 'quantity' => 3, 'unit_price' => 100]]]);

        $delivery = $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/delivery-orders/'.$delivery['id'].'/deliver', [], $ctx['headers'])->assertStatus(200);

        $this->assertSame(3.0, (float) SalesOrderLine::query()->find($order['lines'][0]['id'])->delivered_quantity);
        $this->assertSame('delivered', SalesOrder::query()->find($order['id'])->status);
    }

    public function test_delivery_order_does_not_create_stock_movement_or_journal(): void
    {
        $ctx = $this->setUpTenant();
        $delivery = $this->postJson('/api/sales/delivery-orders', $this->deliveryPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/delivery-orders/'.$delivery['id'].'/deliver', [], $ctx['headers'])->assertStatus(200);

        $this->assertSame(0, DB::connection('tenant')->table('journal_entries')->count());
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_cancel_and_void_delivery_order(): void
    {
        $ctx = $this->setUpTenant();
        $cancelled = $this->postJson('/api/sales/delivery-orders', $this->deliveryPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/delivery-orders/'.$cancelled['id'].'/cancel', ['reason' => 'Hold'], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled');

        $voided = $this->postJson('/api/sales/delivery-orders', $this->deliveryPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/delivery-orders/'.$voided['id'].'/void', ['reason' => 'Wrong'], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'void');
    }

    public function test_permission_denied_for_viewer(): void
    {
        $ctx = $this->setUpTenant('viewer');

        $this->postJson('/api/sales/delivery-orders', $this->deliveryPayload(), $ctx['headers'])
            ->assertStatus(403);
    }

    public function test_tenant_isolation(): void
    {
        $ctxA = $this->setUpTenant();
        $this->postJson('/api/sales/delivery-orders', $this->deliveryPayload(), $ctxA['headers'])->assertStatus(201);

        $ctxB = $this->setUpTenant();
        $this->getJson('/api/sales/delivery-orders', $ctxB['headers'])
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    public function test_deleting_delivery_returns_sales_order_to_confirmed_each_time(): void
    {
        $ctx = $this->setUpTenant();
        $this->patchJson('/api/settings/company/accounting', ['transaction_edit_mode' => 'open'], $ctx['headers'])->assertOk();
        $order = $this->createSalesOrder($ctx);

        foreach ([1, 2] as $round) {
            $delivery = $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
            $this->patchJson('/api/sales/delivery-orders/'.$delivery['id'].'/deliver', [], $ctx['headers'])->assertOk();
            $this->assertSame('delivered', SalesOrder::query()->find($order['id'])->status);

            $this->deleteJson('/api/sales/delivery-orders/'.$delivery['id'], ['reason' => 'salah'], $ctx['headers'])->assertOk();

            $this->assertSame(0.0, (float) SalesOrderLine::query()->where('sales_order_id', $order['id'])->sum('delivered_quantity'), "putaran {$round}");
            $this->assertSame('confirmed', SalesOrder::query()->find($order['id'])->status, "putaran {$round}");
        }
    }

    public function test_voiding_one_of_two_partial_deliveries_leaves_order_partially_delivered(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->createSalesOrder($ctx);
        $lineId = $order['lines'][0]['id'];
        $first = $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order['id'], ['lines' => [['sales_order_line_id' => $lineId, 'quantity' => 1]]], $ctx['headers'])->assertStatus(201)->json('data');
        $second = $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order['id'], ['lines' => [['sales_order_line_id' => $lineId, 'quantity' => 1]]], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/delivery-orders/'.$first['id'].'/deliver', [], $ctx['headers'])->assertOk();
        $this->patchJson('/api/sales/delivery-orders/'.$second['id'].'/deliver', [], $ctx['headers'])->assertOk();
        $this->assertSame('delivered', SalesOrder::query()->find($order['id'])->status);

        $this->patchJson('/api/sales/delivery-orders/'.$second['id'].'/void', ['reason' => 'salah'], $ctx['headers'])->assertOk();
        $this->assertSame('partially_delivered', SalesOrder::query()->find($order['id'])->status);

        $this->patchJson('/api/sales/delivery-orders/'.$first['id'].'/void', ['reason' => 'salah'], $ctx['headers'])->assertOk();
        $this->assertSame('confirmed', SalesOrder::query()->find($order['id'])->status);
    }

    private function createSalesOrder(array $ctx, array $overrides = []): array
    {
        return $this->postJson('/api/sales/orders', array_replace_recursive([
            'customer_id' => $this->createCustomer(),
            'order_date' => '2026-05-20',
            'lines' => [['description' => 'Goods', 'quantity' => 2, 'unit_price' => 100]],
        ], $overrides), $ctx['headers'])->assertStatus(201)->json('data');
    }

    private function deliveryPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'customer_id' => $this->createCustomer(),
            'delivery_date' => '2026-05-20',
            'lines' => [
                [
                    'description' => 'Goods',
                    'quantity' => 2,
                ],
            ],
        ], $overrides);
    }
}
