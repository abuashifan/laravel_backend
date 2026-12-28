<?php

namespace Tests\Feature\Reports;

use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use Tests\Feature\Sales\SalesTestCase;

/**
 * Rekap faktur dan pelunasan per pelanggan: tunai, uang muka, diskon pelunasan, sisa.
 */
class InvoiceSettlementSummaryTest extends SalesTestCase
{
    public function test_splits_cash_deposit_and_settlement_discount_per_customer_and_invoice(): void
    {
        $ctx = $this->setUpTenant();
        $cash = $this->seedMappings();
        $discount = $this->account('6101', 'Potongan pelunasan', 'expense', 'debit');
        $sari = $this->createCustomer(['name' => 'Bu Sari']);
        $budi = $this->createCustomer(['name' => 'Pak Budi']);

        $first = $this->invoice($ctx, '2026-05-10', 400, $sari);
        $second = $this->invoice($ctx, '2026-05-11', 200, $sari);
        $this->invoice($ctx, '2026-05-12', 300, $budi, '2026-05-30');
        $this->invoice($ctx, '2026-06-02', 999, $sari); // di luar periode

        // Faktur 1: tunai 150 + diskon pelunasan 10 + uang muka 100 -> sisa 140.
        $receipt = $this->postJson('/api/sales/receipts', [
            'receipt_date' => '2026-05-20', 'customer_id' => $sari, 'cash_bank_account_id' => $cash, 'amount' => 150,
            'lines' => [['sales_invoice_id' => $first['id'], 'amount' => 150, 'settlement_discount_amount' => 10, 'settlement_discount_account_id' => $discount]],
        ], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/receipts/'.$receipt['id'].'/post', [], $ctx['headers'])->assertOk();

        $dep = $this->postJson('/api/sales/customer-deposits', ['deposit_date' => '2026-05-22', 'customer_id' => $sari, 'cash_bank_account_id' => $cash, 'amount' => 100], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/customer-deposits/'.$dep['id'].'/post', [], $ctx['headers'])->assertOk();
        $this->postJson('/api/sales/customer-deposits/'.$dep['id'].'/allocate-to-invoice/'.$first['id'], ['amount' => 100, 'allocation_date' => '2026-05-25'], $ctx['headers'])->assertOk();

        // Faktur 2: lunas tunai dalam 2 hari.
        $paid = $this->postJson('/api/sales/receipts', ['receipt_date' => '2026-05-13', 'customer_id' => $sari, 'sales_invoice_id' => $second['id'], 'cash_bank_account_id' => $cash, 'amount' => 200], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/receipts/'.$paid['id'].'/post', [], $ctx['headers'])->assertOk();

        $res = $this->getJson('/api/sales/ar/settlement-summary?start_date=2026-05-01&end_date=2026-05-31&as_of=2026-06-30', $ctx['headers'])->assertOk();

        $parties = collect($res->json('data.parties'))->keyBy('party_name');
        $this->assertEquals(600.0, (float) $parties['Bu Sari']['grand_total']);
        $this->assertEquals(350.0, (float) $parties['Bu Sari']['cash_paid']);
        $this->assertEquals(100.0, (float) $parties['Bu Sari']['deposit_used']);
        $this->assertEquals(10.0, (float) $parties['Bu Sari']['settlement_discount']);
        $this->assertEquals(140.0, (float) $parties['Bu Sari']['outstanding']);
        $this->assertEquals(2.0, (float) $parties['Bu Sari']['average_days_to_pay']);
        $this->assertEquals(300.0, (float) $parties['Pak Budi']['outstanding']);
        $this->assertEquals(300.0, (float) $parties['Pak Budi']['overdue']);   // jatuh tempo 30 Mei, per 30 Juni

        // Faktur di luar periode tidak ikut; total = jumlah semua pelanggan.
        $t = $res->json('data.totals');
        $this->assertEquals(900.0, (float) $t['grand_total']);
        $this->assertEquals(440.0, (float) $t['outstanding']);
        $this->assertSame(3, $t['document_count']);

        // Tiap faktur: total = tunai + uang muka + diskon + retur + sisa.
        foreach ($res->json('data.parties') as $p) {
            foreach ($p['documents'] as $d) {
                $this->assertEqualsWithDelta($d['grand_total'], $d['cash_paid'] + $d['deposit_used'] + $d['settlement_discount'] + $d['returned'] - $d['refunded'] + $d['outstanding'], 0.01);
            }
        }

        // Dengan as_of sebelum pembayaran, semuanya masih terutang.
        $early = $this->getJson('/api/sales/ar/settlement-summary?start_date=2026-05-01&end_date=2026-05-31&as_of=2026-05-12', $ctx['headers'])->assertOk();
        $this->assertEquals(900.0, (float) $early->json('data.totals.outstanding'));
        $this->assertEquals(0.0, (float) $early->json('data.totals.cash_paid'));

    }

    public function test_direct_cash_flow_does_not_let_a_settlement_discount_absorb_cash_and_bridge_labels_it_separately(): void
    {
        $ctx = $this->setUpTenant();
        $cash = $this->seedMappings();
        $discount = $this->account('4120', 'Diskon Penjualan', 'revenue', 'debit');
        $customer = $this->createCustomer(['name' => 'Bu Sari']);
        $invoice = $this->invoice($ctx, '2026-05-10', 900, $customer);

        // Tunai 880 + diskon pelunasan 20 melunasi faktur 900.
        $receipt = $this->postJson('/api/sales/receipts', [
            'receipt_date' => '2026-05-20', 'customer_id' => $customer, 'cash_bank_account_id' => $cash, 'amount' => 880,
            'lines' => [['sales_invoice_id' => $invoice['id'], 'amount' => 880, 'settlement_discount_amount' => 20, 'settlement_discount_account_id' => $discount]],
        ], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/receipts/'.$receipt['id'].'/post', [], $ctx['headers'])->assertOk();

        $q = '?start_date=2026-05-01&end_date=2026-05-31';
        $report = $this->getJson('/api/reports/cash-flow-direct'.$q, $ctx['headers'])->assertOk();
        $lines = collect($report->json('data.sections'))->flatMap(fn ($s) => $s['lines'])->keyBy('account_name');
        $this->assertEquals(880.0, (float) $lines['AR']['cash_in']);          // sebesar uang yang diterima
        $this->assertFalse($lines->has('Diskon Penjualan'));                  // diskon bukan kas
        $this->assertEquals(880.0, (float) $report->json('data.summary.cash_in'));

        // Per departemen: total kolom tetap sama dengan laporan biasa.
        $dept = $this->getJson('/api/reports/cash-flow-department'.$q, $ctx['headers'])->assertOk();
        $this->assertEquals(880.0, (float) $dept->json('data.summary.cash_in'));
        $this->assertEquals(880.0, (float) collect($dept->json('data.sections'))->flatMap(fn ($s) => $s['lines'])->sum('cash_in'));

        // Jembatan: diskon pelunasan yang sudah mengurangi pendapatan punya baris sendiri, dan tetap seimbang.
        $bridge = $this->getJson('/api/reports/accrual-cash-bridge'.$q, $ctx['headers'])->assertOk();
        $b = collect($bridge->json('data.lines'))->keyBy('key');
        $this->assertEquals(880.0, (float) $b['profit_loss_revenue']['amount']);   // 900 - 20
        $this->assertEquals(0.0, (float) $b['non_invoice_revenue']['amount']);
        $this->assertEquals(20.0, (float) $b['receipt_discount_revenue']['amount']);
        $this->assertEquals(900.0, (float) $b['invoice_revenue']['amount']);
        $this->assertEquals(880.0, (float) $b['total_cash']['amount']);
        $this->assertTrue((bool) $bridge->json('data.check.balanced'));
    }

    public function test_requires_dates_and_permission(): void
    {
        $this->getJson('/api/sales/ar/settlement-summary')->assertStatus(401);
        $ctx = $this->setUpTenant();
        $this->getJson('/api/sales/ar/settlement-summary', $ctx['headers'])->assertStatus(422);
    }

    /**
     * @return array<string,mixed>
     */
    private function invoice(array $ctx, string $date, float $price, int $customer, ?string $due = null): array
    {
        $payload = array_filter(['customer_id' => $customer, 'invoice_date' => $date, 'due_date' => $due, 'lines' => [['description' => 'Jasa', 'quantity' => 1, 'unit_price' => $price]]], fn ($v) => $v !== null);
        $invoice = $this->postJson('/api/sales/invoices', $payload, $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/invoices/'.$invoice['id'].'/post', [], $ctx['headers'])->assertOk();

        return $invoice;
    }

    private function seedMappings(): int
    {
        $cash = $this->account('1000', 'Cash', 'asset', 'debit', true);
        $ar = $this->account('1100', 'AR', 'asset', 'debit');
        $revenue = $this->account('4100', 'Revenue', 'revenue', 'credit');
        $deposit = $this->account('2200', 'Customer Deposit', 'liability', 'credit');
        foreach (['sales.accounts_receivable' => $ar, 'sales.revenue' => $revenue, 'sales.customer_deposit' => $deposit] as $key => $id) {
            AccountMapping::query()->create(['mapping_key' => $key, 'module' => 'sales', 'account_id' => $id, 'is_required' => true, 'is_active' => true]);
        }

        return $cash;
    }

    private function account(string $code, string $name, string $type, string $normal, bool $cash = false): int
    {
        return (int) ChartOfAccount::query()->create(['account_code' => $code, 'account_name' => $name, 'account_type' => $type, 'normal_balance' => $normal, 'is_cash_bank' => $cash, 'is_active' => true])->id;
    }
}
