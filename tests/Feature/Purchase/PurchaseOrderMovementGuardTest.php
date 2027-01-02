<?php

namespace Tests\Feature\Purchase;

use App\Modules\MasterData\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** Barang satu pesanan hanya boleh masuk stok sekali: lewat penerimaan, atau lewat faktur langsung. */
class PurchaseOrderMovementGuardTest extends PurchaseTestCase
{
    /** @var array<string,string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->headers = $this->setUpTenant()['headers'];
        $this->seedPurchaseMappings(interim: true);
        Warehouse::query()->whereKey($this->defaultWarehouseId)->update(['is_default' => true]);
    }

    public function test_order_with_a_receipt_can_only_be_billed_from_the_receipt(): void
    {
        $order = $this->order();
        $receipt = $this->send('goods-receipts/from-purchase-order/'.$order['id'])->assertStatus(201)->json('data');

        // Sejak penerimaannya dibuat, walaupun belum diterima.
        $this->send('bills/from-purchase-order/'.$order['id'])->assertStatus(422)
            ->assertJsonPath('code', 'ORDER_ALREADY_HAS_MOVEMENT')
            ->assertJsonFragment(['message' => "Pesanan ini sudah punya Penerimaan Barang ({$receipt['receipt_number']}). Buat fakturnya dari Penerimaan Barang setelah barangnya diterima, supaya stok tidak tercatat dua kali."]);
        $this->assertSame([], $this->offered('purchase.bills', 'purchase_order'));
        // Pesanannya tertutup: tidak ditagih langsung, dan tidak ditawarkan untuk diterima sekali lagi.
        $this->getJson('/api/purchase/orders/'.$order['id'], $this->headers)->assertJsonPath('data.can_bill_directly', false)->assertJsonPath('data.can_receive', false);
        $this->assertSame([], $this->offered('purchase.goods-receipts', 'purchase_order'));
        $this->assertSame([], $this->getJson('/api/purchase/orders?receivable=1&per_page=50', $this->headers)->json('data.data'));

        $this->act("goods-receipts/{$receipt['id']}/receive")->assertOk();
        $bill = $this->send('bills/from-goods-receipt/'.$receipt['id'])->assertStatus(201)->json('data');
        $this->act("bills/{$bill['id']}/post")->assertOk();
        $this->assertSame(2.0, $this->stock());
    }

    public function test_cancelled_receipt_does_not_block_billing_from_the_order(): void
    {
        $order = $this->order();
        $receipt = $this->send('goods-receipts/from-purchase-order/'.$order['id'])->json('data');
        $this->act("goods-receipts/{$receipt['id']}/cancel", ['reason' => 'batal'])->assertOk();

        $bill = $this->send('bills/from-purchase-order/'.$order['id'])->assertStatus(201)->json('data');
        $this->act("bills/{$bill['id']}/post")->assertOk();
        $this->assertSame(2.0, $this->stock());
    }

    public function test_goods_billed_directly_cannot_be_received_again(): void
    {
        $order = $this->order();
        $bill = $this->send('bills/from-purchase-order/'.$order['id'])->assertStatus(201)->json('data');
        $this->act("bills/{$bill['id']}/post")->assertOk();

        $this->send('goods-receipts/from-purchase-order/'.$order['id'])->assertStatus(422)->assertJsonPath('code', 'ORDER_ALREADY_BILLED_DIRECTLY');
        $this->assertSame([], $this->offered('purchase.goods-receipts', 'purchase_order'));
        $this->assertSame([], $this->getJson('/api/purchase/orders?receivable=1&per_page=50', $this->headers)->assertOk()->json('data.data'));
        $this->getJson('/api/purchase/orders/'.$order['id'], $this->headers)->assertJsonPath('data.can_receive', false);
        $this->assertSame(2.0, $this->stock());
    }

    /** Faktur langsung dibuat lebih dulu, lalu barangnya diterima: salah satunya saja yang boleh jadi. */
    public function test_draft_bill_and_draft_receipt_cannot_both_move_the_stock(): void
    {
        $order = $this->order();
        $bill = $this->send('bills/from-purchase-order/'.$order['id'])->json('data');
        $receipt = $this->send('goods-receipts/from-purchase-order/'.$order['id'])->assertStatus(201)->json('data');

        $this->act("bills/{$bill['id']}/post")->assertStatus(422)->assertJsonPath('code', 'ORDER_ALREADY_HAS_MOVEMENT');
        $this->act("goods-receipts/{$receipt['id']}/receive")->assertOk();
        $this->act("bills/{$bill['id']}/post")->assertStatus(422)->assertJsonPath('code', 'ORDER_ALREADY_HAS_MOVEMENT');
        $this->assertSame(2.0, $this->stock());
    }

    public function test_partly_billed_order_only_receives_the_rest(): void
    {
        $order = $this->order();
        $bill = $this->send('bills/from-purchase-order/'.$order['id'], ['lines' => [['purchase_order_line_id' => $order['lines'][0]['id'], 'quantity' => 1]]])->assertStatus(201)->json('data');
        $this->act("bills/{$bill['id']}/post")->assertOk();
        $this->assertSame([1.0], $this->offered('purchase.goods-receipts', 'purchase_order'));

        $receipt = $this->send('goods-receipts/from-purchase-order/'.$order['id'])->assertStatus(201)->json('data');
        $this->assertSame(1.0, (float) $receipt['lines'][0]['quantity']);
        $this->act("goods-receipts/{$receipt['id']}/receive")->assertOk();
        $rest = $this->send('bills/from-goods-receipt/'.$receipt['id'])->assertStatus(201)->json('data');
        $this->act("bills/{$rest['id']}/post")->assertOk();

        $this->assertSame(2.0, $this->stock());
        $this->assertSame('billed', DB::connection('tenant')->table('purchase_orders')->where('id', $order['id'])->value('status'));
    }

    /** @return array<string,mixed> */
    private function order(): array
    {
        $order = $this->send('orders', $this->purchaseOrderPayload())->assertStatus(201)->json('data');
        $this->act("orders/{$order['id']}/confirm");

        return $order;
    }

    /** @return array<int,float> jumlah yang ditawarkan di "Ambil dari Dokumen" */
    private function offered(string $target, string $source): array
    {
        $documents = $this->getJson("/api/purchase/source-documents?target_type={$target}&source_type={$source}", $this->headers)->assertOk()->json('data.data');

        return collect($documents)->pluck('lines')->flatten(1)->map(fn (array $line): float => (float) $line['quantity'])->all();
    }

    private function stock(): float
    {
        return (float) DB::connection('tenant')->table('stock_balances')->sum('quantity_on_hand');
    }

    private function send(string $path, array $data = []): TestResponse
    {
        return $this->postJson('/api/purchase/'.$path, $data, $this->headers);
    }

    private function act(string $path, array $data = []): TestResponse
    {
        return $this->patchJson('/api/purchase/'.$path, $data, $this->headers);
    }
}
