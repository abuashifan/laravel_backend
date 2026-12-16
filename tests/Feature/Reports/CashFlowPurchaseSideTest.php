<?php

namespace Tests\Feature\Reports;

use App\Modules\MasterData\Models\Department;
use Tests\Feature\Purchase\PurchaseTestCase;

/**
 * Sisi pembelian: pembayaran ke pemasok per departemen dan per bulan tagihan.
 */
class CashFlowPurchaseSideTest extends PurchaseTestCase
{
    public function test_vendor_payment_follows_bill_line_department_and_bill_month(): void
    {
        $ctx = $this->setUpTenant();
        $accounts = $this->seedPurchaseMappings();
        $dept = Department::query()->create(['code' => 'D1', 'name' => 'Dapur', 'is_active' => true])->id;

        $bill = $this->postJson('/api/purchase/bills', $this->vendorBillPayload(['bill_date' => '2026-05-20', 'lines' => [[
            'product_id' => $this->defaultStockProductId, 'description' => 'Bahan', 'quantity' => 2, 'unit_id' => $this->defaultUnitId,
            'unit_price' => 100, 'warehouse_id' => $this->defaultWarehouseId, 'tax_rate' => 11, 'department_id' => $dept,
        ]]]), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])->assertOk();
        $grand = (float) $this->getJson('/api/purchase/bills/'.$bill['id'], $ctx['headers'])->json('data.grand_total');

        // Dibayar bulan berikutnya.
        $payment = $this->postJson('/api/purchase/payments', ['vendor_id' => $bill['vendor_id'], 'vendor_bill_id' => $bill['id'], 'payment_date' => '2026-06-10', 'cash_bank_account_id' => $accounts['cash'], 'amount' => $grand], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/payments/'.$payment['id'].'/post', [], $ctx['headers'])->assertOk();

        $q = '?start_date=2026-06-01&end_date=2026-06-30';
        $dep = $this->getJson('/api/reports/cash-flow-department'.$q, $ctx['headers'])->assertOk();
        $this->assertEqualsWithDelta($grand, (float) $dep->json('data.summary.by_department.'.$dept.'.cash_out'), 0.01);
        $this->assertSame(['Dapur'], array_column($dep->json('data.departments'), 'name'));

        $res = $this->getJson('/api/reports/cash-flow-invoice-period?type=purchase&start_date=2026-06-01&end_date=2026-06-30', $ctx['headers'])->assertOk();
        $this->assertEqualsWithDelta($grand, (float) $res->json('data.summary.invoice_earlier'), 0.01);
        $this->assertSame('2026-05', $res->json('data.rows.0.invoice_month'));
        $this->assertSame($bill['bill_number'], $res->json('data.rows.0.invoice_number'));
    }
}
