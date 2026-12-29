<?php

namespace Tests\Feature\Purchase;

use App\Modules\Settings\Models\Tax;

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
}
