<?php

namespace Tests\Feature\Reports;

use Tests\Feature\Purchase\PurchaseTestCase;

/**
 * Sisi pembelian: tagihan, pembayaran ke pemasok, dan sisa hutang per pemasok.
 */
class InvoiceSettlementSummaryPurchaseTest extends PurchaseTestCase
{
    public function test_shows_paid_and_outstanding_per_vendor(): void
    {
        $ctx = $this->setUpTenant();
        $accounts = $this->seedPurchaseMappings();

        $bill = $this->postJson('/api/purchase/bills', $this->vendorBillPayload(['bill_date' => '2026-05-20']), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])->assertOk();
        $grand = (float) $this->getJson('/api/purchase/bills/'.$bill['id'], $ctx['headers'])->json('data.grand_total');

        $payment = $this->postJson('/api/purchase/payments', ['vendor_id' => $bill['vendor_id'], 'vendor_bill_id' => $bill['id'], 'payment_date' => '2026-05-25', 'cash_bank_account_id' => $accounts['cash'], 'amount' => 100], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/payments/'.$payment['id'].'/post', [], $ctx['headers'])->assertOk();

        $res = $this->getJson('/api/purchase/ap/settlement-summary?start_date=2026-05-01&end_date=2026-05-31&as_of=2026-06-30', $ctx['headers'])->assertOk();
        $this->assertEquals('purchase', $res->json('data.filter.type'));
        $this->assertEqualsWithDelta($grand, (float) $res->json('data.totals.grand_total'), 0.01);
        $this->assertEquals(100.0, (float) $res->json('data.totals.cash_paid'));
        $this->assertEqualsWithDelta($grand - 100, (float) $res->json('data.totals.outstanding'), 0.01);
        $this->assertSame(1, $res->json('data.totals.document_count'));
    }
}
