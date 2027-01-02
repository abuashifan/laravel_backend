<?php

namespace Tests\Feature\Purchase;

use App\Modules\MasterData\Models\Warehouse;
use App\Modules\Purchase\Models\GoodsReceipt;
use App\Modules\Purchase\Models\GoodsReceiptLine;
use App\Modules\Purchase\Models\PurchaseOrder;
use App\Modules\Purchase\Models\PurchaseOrderLine;
use App\Modules\Purchase\Models\VendorBillLine;
use Illuminate\Support\Facades\DB;

/** Dokumen hasil "Ambil dari Dokumen" disimpan lagi dari formulir, yang hanya mengirim isian yang terlihat. */
class PurchaseSourceLineLinkTest extends PurchaseTestCase
{
    /** @var array<string,string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->headers = $this->setUpTenant()['headers'];
        $this->seedPurchaseMappings(interim: true);
        // Formulir tidak mengirim gudang per baris.
        Warehouse::query()->whereKey($this->defaultWarehouseId)->update(['is_default' => true]);
    }

    public function test_saving_receipt_and_bill_keeps_them_linked_so_a_receipt_is_billed_once(): void
    {
        [$order, $receipt] = $this->receivedOrder();
        $this->assertSame(2.0, (float) PurchaseOrderLine::query()->findOrFail($order['lines'][0]['id'])->received_quantity);

        $bill = $this->postJson('/api/purchase/bills/from-goods-receipt/'.$receipt['id'], [], $this->headers)->assertStatus(201)->json('data');
        $this->save('bills', $bill['id'], [$this->typed($bill['lines'][0])]);
        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $this->headers)->assertOk();

        $this->assertSame('billed', GoodsReceipt::query()->findOrFail($receipt['id'])->status);
        $this->assertSame('billed', PurchaseOrder::query()->findOrFail($order['id'])->status);
        $this->postJson('/api/purchase/bills/from-goods-receipt/'.$receipt['id'], [], $this->headers)
            ->assertStatus(422);
    }

    /** Halaman yang masih terbuka dari versi lama belum mengirim `id` baris. */
    public function test_links_survive_when_the_form_does_not_send_line_ids(): void
    {
        [, $receipt] = $this->receivedOrder();
        $bill = $this->postJson('/api/purchase/bills/from-goods-receipt/'.$receipt['id'], [], $this->headers)->assertStatus(201)->json('data');
        $line = $this->typed($bill['lines'][0]);
        unset($line['id']);

        $this->save('bills', $bill['id'], [$line]);

        $this->assertSame([$receipt['lines'][0]['id']], $this->receiptLinks($bill['id']));
    }

    public function test_added_repeated_or_replaced_lines_do_not_take_over_the_link(): void
    {
        [, $receipt] = $this->receivedOrder();
        $bill = $this->postJson('/api/purchase/bills/from-goods-receipt/'.$receipt['id'], [], $this->headers)->assertStatus(201)->json('data');
        $line = $this->typed($bill['lines'][0]);

        $this->save('bills', $bill['id'], [$line, $line, array_diff_key($line, ['id' => 0])]);
        $this->assertSame([$receipt['lines'][0]['id'], null, null], $this->receiptLinks($bill['id']));

        $current = VendorBillLine::query()->where('vendor_bill_id', $bill['id'])->orderBy('id')->firstOrFail();
        $other = (int) DB::connection('tenant')->table('products')->insertGetId([...collect((array) DB::connection('tenant')->table('products')->find($this->defaultStockProductId))->except('id')->all(), 'product_code' => 'LAIN']);
        $this->save('bills', $bill['id'], [[...$line, 'id' => $current->id, 'product_id' => $other]]);
        $this->assertSame([null], $this->receiptLinks($bill['id']));
    }

    public function test_billing_more_than_received_is_refused_with_a_clear_message(): void
    {
        [, $receipt] = $this->receivedOrder();
        $bill = $this->postJson('/api/purchase/bills/from-goods-receipt/'.$receipt['id'], [], $this->headers)->assertStatus(201)->json('data');
        $this->save('bills', $bill['id'], [[...$this->typed($bill['lines'][0]), 'quantity' => 3]]);

        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $this->headers)
            ->assertStatus(422)
            ->assertJsonPath('code', 'BILL_QUANTITY_EXCEEDS_REMAINING')
            ->assertJsonFragment(['message' => 'Jumlah di faktur melebihi sisa pesanan pembelian yang belum ditagih.']);
    }

    public function test_migration_relinks_documents_that_lost_their_link(): void
    {
        [$order, $receipt] = $this->receivedOrder();
        $bill = $this->postJson('/api/purchase/bills/from-goods-receipt/'.$receipt['id'], [], $this->headers)->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $this->headers)->assertOk();
        $right = $this->snapshot();

        // Keadaan yang ditinggalkan kesalahan lama.
        GoodsReceiptLine::query()->update(['purchase_order_line_id' => null, 'billed_quantity' => 0]);
        VendorBillLine::query()->update(['purchase_order_line_id' => null, 'goods_receipt_line_id' => null]);
        PurchaseOrderLine::query()->update(['received_quantity' => 0, 'billed_quantity' => 0]);
        PurchaseOrder::query()->whereKey($order['id'])->update(['status' => 'confirmed', 'billed_amount' => 0]);
        GoodsReceipt::query()->whereKey($receipt['id'])->update(['status' => 'received']);
        $this->assertNotEquals($right, $this->snapshot());

        $this->relink();
        $this->assertEquals($right, $this->snapshot());
        $this->relink();
        $this->assertEquals($right, $this->snapshot());
    }

    /** @return array{0: array<string,mixed>, 1: array<string,mixed>} */
    private function receivedOrder(): array
    {
        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(), $this->headers)->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/orders/'.$order['id'].'/confirm', [], $this->headers);
        $receipt = $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order['id'], [], $this->headers)->assertStatus(201)->json('data');
        $line = $receipt['lines'][0];
        $receipt = $this->save('goods-receipts', $receipt['id'], [['id' => $line['id'], 'product_id' => $line['product_id'], 'description' => $line['description'], 'quantity' => 2]]);
        $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/receive', [], $this->headers)->assertOk();

        return [$order, $receipt];
    }

    /**
     * @param  array<string,mixed>  $line
     * @return array<string,mixed>
     */
    private function typed(array $line): array
    {
        return ['id' => $line['id'], 'line_classification' => 'inventory', 'product_id' => $line['product_id'], 'description' => $line['description'], 'quantity' => 2, 'unit_price' => 100, 'tax_rate' => 0];
    }

    /** @param  array<int,array<string,mixed>>  $lines */
    private function save(string $path, int $id, array $lines): array
    {
        return $this->patchJson("/api/purchase/{$path}/{$id}", ['warehouse_id' => $this->defaultWarehouseId, 'lines' => $lines], $this->headers)->assertOk()->json('data');
    }

    /** @return array<int,int|null> */
    private function receiptLinks(int $billId): array
    {
        return VendorBillLine::query()->where('vendor_bill_id', $billId)->orderBy('id')->pluck('goods_receipt_line_id')->all();
    }

    private function snapshot(): array
    {
        return [
            PurchaseOrder::query()->get(['status', 'billed_amount'])->toArray(),
            PurchaseOrderLine::query()->get(['received_quantity', 'billed_quantity'])->toArray(),
            GoodsReceipt::query()->get(['status'])->toArray(),
            GoodsReceiptLine::query()->get(['purchase_order_line_id', 'billed_quantity'])->toArray(),
            VendorBillLine::query()->get(['purchase_order_line_id', 'goods_receipt_line_id'])->toArray(),
        ];
    }

    private function relink(): void
    {
        $default = config('database.default');
        config(['database.default' => 'tenant']);
        try {
            (require database_path('migrations/tenant/2027_01_02_000002_relink_document_lines_to_their_source.php'))->up();
        } finally {
            config(['database.default' => $default]);
        }
    }
}
