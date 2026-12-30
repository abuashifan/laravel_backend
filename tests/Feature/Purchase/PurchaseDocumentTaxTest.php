<?php

namespace Tests\Feature\Purchase;

use App\Modules\MasterData\Models\Product;
use App\Modules\Purchase\Models\VendorBill;
use App\Modules\Settings\Models\Tax;
use Illuminate\Support\Facades\DB;

/**
 * Pesanan dan faktur pembelian kena PPN memakai tarif dari pengaturan sesuai tanggal dokumen.
 */
class PurchaseDocumentTaxTest extends PurchaseTestCase
{
    public function test_order_and_its_bill_use_the_rate_in_force_on_their_own_date(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings();
        $tax = Tax::query()->where('is_default', true)->firstOrFail();
        $tax->rates()->create(['rate' => 12, 'effective_from' => '2026-06-01']);

        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(['lines' => [
            ['discount_type' => 'percent', 'discount_value' => 50, 'tax_id' => $tax->id, 'tax_rate' => 5],
        ]]), $ctx['headers'])->assertCreated()->json('data');
        $this->assertEquals([11.0, 111.0], [$order['tax_total'], $order['grand_total']]);

        $bill = $this->postJson('/api/purchase/bills/from-purchase-order/'.$order['id'], ['bill_date' => '2026-06-02'], $ctx['headers'])->assertCreated()->json('data');
        $this->assertTrue($bill['is_taxable']);
        $this->assertEquals(12.0, $bill['tax_total']);
        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])->assertOk();
        $this->assertEquals(12.0, $this->getJson('/api/reports/tax/input-vat?start_date=2026-06-01&end_date=2026-06-30', $ctx['headers'])->assertOk()->json('data.totals.ppn'));
    }

    public function test_tax_that_cannot_be_credited_becomes_part_of_the_cost(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings();
        $ppn = Tax::query()->where('is_default', true)->value('id');
        Product::query()->whereKey($this->defaultStockProductId)->update(['tax_id' => Tax::query()->where('method', Tax::METHOD_MARGIN)->value('id')]);
        $other = Product::factory()->create(['product_code' => 'LPG12', 'product_type' => 'goods', 'unit_id' => $this->defaultUnitId, 'is_stock_item' => true, 'is_active' => true]);

        $payload = fn (array $lines): array => ['vendor_id' => $this->createVendor(), 'bill_date' => '2026-05-20', 'is_taxable' => true, 'lines' => array_map(
            fn (int $productId): array => ['product_id' => $productId, 'description' => 'Tabung', 'quantity' => 10, 'unit_price' => 100, 'unit_id' => $this->defaultUnitId, 'warehouse_id' => $this->defaultWarehouseId, 'tax_id' => $ppn],
            $lines,
        )];
        $post = function (array $lines) use ($payload, $ctx): VendorBill {
            $id = $this->postJson('/api/purchase/bills', $payload($lines), $ctx['headers'])->assertCreated()->json('data.id');
            $this->patchJson('/api/purchase/bills/'.$id.'/post', [], $ctx['headers'])->assertOk();

            return VendorBill::query()->with('lines')->findOrFail($id);
        };

        // LPG 3 kg dan 12 kg dalam satu tagihan: hanya PPN tabung 12 kg yang masuk PPN Masukan.
        $bill = $post([$this->defaultStockProductId, $other->id]);
        $this->assertEquals([2110.0, 110.0, 110.0, 2220.0], [(float) $bill->subtotal_after_discount, (float) $bill->tax_total, (float) $bill->non_creditable_tax_total, (float) $bill->grand_total]);
        $this->assertBalanced($bill->journal_entry_id);
        $this->assertEquals([111.0, 100.0], [$this->averageCost($this->defaultStockProductId), $this->averageCost($other->id)]);
        $report = fn (): array => $this->getJson('/api/reports/tax/input-vat?start_date=2026-05-01&end_date=2026-05-31', $ctx['headers'])->assertOk()->json('data.totals');
        $this->assertEquals([1000.0, 110.0, 1110.0], [$report()['dpp'], $report()['ppn'], $report()['total']]);

        // Perusahaan bukan PKP: seluruh PPN masuk harga pokok dan tidak muncul di laporan PPN.
        $this->patchJson('/api/settings/company/modules', ['tax_enabled' => false], $ctx['headers'])->assertOk();
        $bill = $post([$other->id]);
        $this->assertEquals([1110.0, 0.0, 1110.0], [(float) $bill->subtotal_after_discount, (float) $bill->tax_total, (float) $bill->grand_total]);
        $this->assertBalanced($bill->journal_entry_id);
        $this->assertEquals(105.5, $this->averageCost($other->id));
        $this->assertEquals(110.0, $report()['ppn']);
    }

    public function test_receipt_and_bill_clear_the_interim_account_when_tax_is_part_of_the_cost(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings(interim: true);
        $this->patchJson('/api/settings/company/modules', ['tax_enabled' => false], $ctx['headers'])->assertOk();
        $tax = Tax::query()->where('is_default', true)->value('id');

        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(['is_taxable' => true, 'lines' => [['tax_id' => $tax]]]), $ctx['headers'])->assertCreated()->json('data');
        $receipt = $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order['id'], ['receipt_date' => '2026-05-21'], $ctx['headers'])->assertCreated()->json('data');
        if ($receipt['status'] === 'draft') {
            $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/receive', [], $ctx['headers'])->assertOk();
        }
        $bill = $this->postJson('/api/purchase/bills/from-goods-receipt/'.$receipt['id'], ['bill_date' => '2026-05-22'], $ctx['headers'])->assertCreated()->json('data');
        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])->assertOk();

        $this->assertEquals($order['grand_total'], $bill['grand_total']);
        $interim = DB::connection('tenant')->table('journal_entry_lines')->whereIn('account_id', DB::connection('tenant')->table('account_mappings')->where('mapping_key', 'like', '%interim%')->pluck('account_id'))
            ->selectRaw('SUM(debit) as debit, SUM(credit) as credit')->first();
        $this->assertGreaterThan(0, (float) $interim->credit);
        $this->assertEquals((float) $interim->credit, (float) $interim->debit);
    }

    /** Harga pemasok sudah termasuk PPN: stok dicatat tanpa PPN bila bisa dikreditkan, seharga penuh bila tidak. */
    public function test_price_that_already_includes_tax_sets_the_stock_cost(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings(interim: true);
        $tax = Tax::query()->where('is_default', true)->value('id');
        $flow = function () use ($ctx, $tax): VendorBill {
            $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(['is_taxable' => true, 'tax_included' => true, 'lines' => [['quantity' => 10, 'unit_price' => 16000, 'tax_id' => $tax]]]), $ctx['headers'])->assertCreated()->json('data');
            $this->assertEquals([true, 160000.0], [$order['tax_included'], $order['grand_total']]);
            $receipt = $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order['id'], ['receipt_date' => '2026-05-21'], $ctx['headers'])->assertCreated()->json('data');
            if ($receipt['status'] === 'draft') {
                $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/receive', [], $ctx['headers'])->assertOk();
            }
            $id = $this->postJson('/api/purchase/bills/from-goods-receipt/'.$receipt['id'], ['bill_date' => '2026-05-22'], $ctx['headers'])->assertCreated()->json('data.id');
            $this->patchJson('/api/purchase/bills/'.$id.'/post', [], $ctx['headers'])->assertOk();

            return VendorBill::query()->with('lines')->findOrFail($id);
        };

        $bill = $flow();
        $this->assertTrue($bill->tax_included);
        $this->assertEquals([144144.14, 15855.86, 160000.0], [(float) $bill->subtotal_after_discount, (float) $bill->tax_total, (float) $bill->grand_total]);
        $this->assertBalanced($bill->journal_entry_id);
        $this->assertEquals(14414.41, $this->averageCost($this->defaultStockProductId));
        $report = $this->getJson('/api/reports/tax/input-vat?start_date=2026-05-01&end_date=2026-05-31', $ctx['headers'])->assertOk()->json('data.totals');
        $this->assertEquals([144144.14, 15855.86, 160000.0], [$report['dpp'], $report['ppn'], $report['total']]);

        // Bukan PKP: seluruh 16.000 menjadi harga pokok. Rata-rata dari 14.414,41 dan 16.000.
        $this->patchJson('/api/settings/company/modules', ['tax_enabled' => false], $ctx['headers'])->assertOk();
        $bill = $flow();
        $this->assertEquals([160000.0, 0.0, 15855.86, 160000.0], [(float) $bill->subtotal_after_discount, (float) $bill->tax_total, (float) $bill->non_creditable_tax_total, (float) $bill->grand_total]);
        $this->assertBalanced($bill->journal_entry_id);
        $this->assertEquals(15207.21, $this->averageCost($this->defaultStockProductId));
        $interim = DB::connection('tenant')->table('journal_entry_lines')->whereIn('account_id', DB::connection('tenant')->table('account_mappings')->where('mapping_key', 'like', '%interim%')->pluck('account_id'))
            ->selectRaw('SUM(debit) as debit, SUM(credit) as credit')->first();
        $this->assertEqualsWithDelta((float) $interim->credit, (float) $interim->debit, 0.005);

        $bill = VendorBill::query()->with('lines')->findOrFail($this->postJson('/api/purchase/bills', [
            'vendor_id' => $this->createVendor(), 'bill_date' => '2026-05-23', 'is_taxable' => true, 'tax_included' => true, 'header_discount_type' => 'fixed_amount', 'header_discount_value' => 10000,
            'lines' => [['product_id' => $this->defaultStockProductId, 'description' => 'x', 'quantity' => 1, 'unit_price' => 121000, 'unit_id' => $this->defaultUnitId, 'warehouse_id' => $this->defaultWarehouseId, 'tax_id' => $tax]],
        ], $ctx['headers'])->assertCreated()->json('data.id'));
        $this->assertEquals([111000.0, 11000.0, 111000.0], [(float) $bill->subtotal_after_discount, (float) $bill->non_creditable_tax_total, (float) $bill->grand_total]);
    }

    private function averageCost(int $productId): float
    {
        return round((float) DB::connection('tenant')->table('stock_balances')->where('product_id', $productId)->value('average_cost'), 2);
    }

    private function assertBalanced(int $journalId): void
    {
        $sum = DB::connection('tenant')->table('journal_entry_lines')->where('journal_entry_id', $journalId)->selectRaw('SUM(debit) as debit, SUM(credit) as credit')->first();
        $this->assertEquals((float) $sum->debit, (float) $sum->credit);
    }
}
