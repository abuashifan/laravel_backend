<?php

namespace Tests\Feature\Purchase;

use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Purchase\Models\GoodsReceiptLine;
use App\Modules\Purchase\Models\VendorBill;
use App\Modules\Purchase\Models\VendorBillLine;
use Illuminate\Support\Facades\DB;

class PurchaseReturnTest extends PurchaseTestCase
{
    public function test_create_return_from_vendor_bill(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings();
        $bill = $this->postedBill($ctx);

        $this->postJson('/api/purchase/returns/from-bill/'.$bill['id'], [], $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.vendor_bill_id', $bill['id'])
            ->assertJsonPath('data.status', 'draft');
    }

    public function test_create_return_from_goods_receipt(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(['is_taxable' => false]), $ctx['headers'])->assertStatus(201)->json('data');
        $this->seedPurchaseMappings(interim: true);
        $receipt = $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201)->json('data');

        // Penerimaan yang belum diterima belum bisa diretur.
        $this->postJson('/api/purchase/returns/from-goods-receipt/'.$receipt['id'], [], $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'RETURN_SOURCE_NOT_POSTED');

        $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/receive', [], $ctx['headers'])->assertOk();
        $this->postJson('/api/purchase/returns/from-goods-receipt/'.$receipt['id'], [], $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.goods_receipt_id', $receipt['id']);
    }

    public function test_cannot_return_more_than_billed_quantity(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings();
        $bill = $this->postedBill($ctx);
        $line = VendorBillLine::query()->where('vendor_bill_id', $bill['id'])->firstOrFail();

        $this->postJson('/api/purchase/returns', [
            'return_date' => '2026-05-20',
            'vendor_id' => $bill['vendor_id'],
            'vendor_bill_id' => $bill['id'],
            'lines' => [[
                'vendor_bill_line_id' => $line->id,
                'description' => $line->description,
                'quantity' => 3,
                'unit_price' => $line->unit_price,
            ]],
        ], $ctx['headers'])->assertStatus(422);
    }

    public function test_post_return_creates_ap_journal_and_updates_bill_balance(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings();
        $bill = $this->postedBill($ctx);
        $return = $this->postJson('/api/purchase/returns/from-bill/'.$bill['id'], [
            'lines' => [[
                'vendor_bill_line_id' => $bill['lines'][0]['id'],
                'description' => $bill['lines'][0]['description'],
                'quantity' => 1,
                'unit_price' => 100,
                'tax_amount' => 11,
                'line_total' => 111,
            ]],
        ], $ctx['headers'])->assertStatus(201)->json('data');

        $this->patchJson('/api/purchase/returns/'.$return['id'].'/post', [], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'posted');

        $freshBill = VendorBill::query()->findOrFail($bill['id']);
        $this->assertSame(111.0, (float) $freshBill->returned_amount);
        $this->assertSame(111.0, (float) $freshBill->balance_due);
        $this->assertSame(1.0, (float) VendorBillLine::query()->findOrFail($bill['lines'][0]['id'])->returned_quantity);
        $this->assertSame(1, DB::connection('tenant')->table('journal_entries')->where('source_type', 'purchase_return')->count());
        // Baris retur membawa produk dari tagihan, jadi barang yang diretur juga keluar dari stok.
        $this->assertSame(1, StockMovement::query()->where('source_type', 'purchase_return')->count());
    }

    public function test_post_goods_receipt_return_updates_returned_quantity_and_takes_stock_out(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings(interim: true);
        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(['is_taxable' => false]), $ctx['headers'])->assertStatus(201)->json('data');
        $receipt = $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/receive', [], $ctx['headers'])->assertOk();
        $stockMovementsBefore = StockMovement::query()->where('source_type', 'purchase_return')->count();
        $return = $this->postJson('/api/purchase/returns/from-goods-receipt/'.$receipt['id'], [
            'lines' => [[
                'goods_receipt_line_id' => $receipt['lines'][0]['id'],
                'description' => $receipt['lines'][0]['description'],
                'quantity' => 1,
            ]],
        ], $ctx['headers'])->assertStatus(201)->json('data');

        $this->patchJson('/api/purchase/returns/'.$return['id'].'/post', [], $ctx['headers'])->assertStatus(200);

        $this->assertSame(1.0, (float) GoodsReceiptLine::query()->findOrFail($receipt['lines'][0]['id'])->returned_quantity);
        // Barang yang diretur ke supplier keluar dari stok.
        $this->assertSame($stockMovementsBefore + 1, StockMovement::query()->where('source_type', 'purchase_return')->count());
    }

    public function test_void_return(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings();
        $bill = $this->postedBill($ctx);
        $return = $this->postJson('/api/purchase/returns/from-bill/'.$bill['id'], [], $ctx['headers'])->assertStatus(201)->json('data');

        $this->patchJson('/api/purchase/returns/'.$return['id'].'/void', ['reason' => 'Wrong return'], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'void');
    }

    public function test_return_lines_take_product_unit_and_price_from_the_bill_not_the_client(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings();
        $bill = $this->postedBill($ctx);
        $source = $bill['lines'][0];

        // Klien mencoba mengirim harga dan deskripsi lain: semuanya diabaikan.
        $return = $this->postJson('/api/purchase/returns', [
            'return_date' => '2026-05-20',
            'vendor_bill_id' => $bill['id'],
            'lines' => [[
                'vendor_bill_line_id' => $source['id'],
                'description' => 'Barang lain',
                'quantity' => 1,
                'unit_price' => 1,
                'tax_amount' => 0,
                'line_total' => 1,
            ]],
        ], $ctx['headers'])->assertStatus(201)->json('data');

        $this->assertSame($bill['vendor_id'], $return['vendor_id']);
        $this->assertSame($bill['id'], $return['vendor_bill_id']);
        $this->assertEquals((float) $source['unit_price'], (float) $return['lines'][0]['unit_price']);
        $this->assertSame($source['description'], $return['lines'][0]['description']);
        $this->assertEqualsWithDelta((float) $source['line_total'] / (float) $source['quantity'], (float) $return['grand_total'], 0.01);
    }

    public function test_return_without_a_source_document_is_rejected(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings();

        $this->postJson('/api/purchase/returns', $this->returnPayload($this->createVendor()), $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'RETURN_SOURCE_REQUIRED');
        $this->assertDatabaseCount('purchase_returns', 0, 'tenant');
    }

    public function test_return_from_unposted_bill_is_rejected_and_next_return_offers_only_the_remainder(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings();
        $draft = $this->postJson('/api/purchase/bills', $this->vendorBillPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->assertSame('draft', $draft['status']);
        $this->postJson('/api/purchase/returns/from-bill/'.$draft['id'], [], $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'RETURN_SOURCE_NOT_POSTED');

        $bill = $this->postedBill($ctx);
        $lineId = $bill['lines'][0]['id'];
        $first = $this->postJson('/api/purchase/returns/from-bill/'.$bill['id'], ['lines' => [['vendor_bill_line_id' => $lineId, 'quantity' => 1]]], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/returns/'.$first['id'].'/post', [], $ctx['headers'])->assertOk();

        $second = $this->postJson('/api/purchase/returns/from-bill/'.$bill['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->assertEquals((float) $bill['lines'][0]['quantity'] - 1, (float) $second['lines'][0]['quantity']);
    }

    public function test_posting_a_second_draft_that_exceeds_the_remaining_quantity_is_rejected(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings();
        $bill = $this->postedBill($ctx);
        $quantity = (float) $bill['lines'][0]['quantity'];

        // Dua draft sama-sama lolos saat dibuat, tetapi hanya satu yang boleh diposting.
        $a = $this->postJson('/api/purchase/returns/from-bill/'.$bill['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $b = $this->postJson('/api/purchase/returns/from-bill/'.$bill['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->assertEquals($quantity, (float) $b['lines'][0]['quantity']);

        $this->patchJson('/api/purchase/returns/'.$a['id'].'/post', [], $ctx['headers'])->assertOk();
        $this->patchJson('/api/purchase/returns/'.$b['id'].'/post', [], $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'RETURN_QUANTITY_EXCEEDS_BILLED');
    }

    public function test_permission_denied_for_viewer(): void
    {
        $ctx = $this->setUpTenant('viewer');
        $this->postJson('/api/purchase/returns', $this->returnPayload($this->createVendor()), $ctx['headers'])->assertStatus(403);
    }

    private function postedBill(array $ctx): array
    {
        $bill = $this->postJson('/api/purchase/bills', $this->vendorBillPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])->assertStatus(200);

        return $this->getJson('/api/purchase/bills/'.$bill['id'], $ctx['headers'])->assertStatus(200)->json('data');
    }

    private function returnPayload(int $vendorId): array
    {
        return [
            'return_date' => '2026-05-20',
            'vendor_id' => $vendorId,
            'lines' => [['description' => 'Direct return', 'quantity' => 1, 'unit_price' => 10]],
        ];
    }
}
