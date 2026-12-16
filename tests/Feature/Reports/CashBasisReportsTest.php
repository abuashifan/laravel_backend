<?php

namespace Tests\Feature\Reports;

use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\Department;
use Tests\Feature\Sales\SalesTestCase;

/**
 * Pendapatan basis kas dan jembatan akrual ke kas.
 */
class CashBasisReportsTest extends SalesTestCase
{
    public function test_cash_basis_income_separates_advance_deposit_and_tax_and_bridge_ties_to_cash(): void
    {
        $ctx = $this->setUpTenant();
        $cash = $this->seedMappings();
        $d1 = Department::query()->create(['code' => 'D1', 'name' => 'Kelas', 'is_active' => true])->id;
        $d2 = Department::query()->create(['code' => 'D2', 'name' => 'Kantin', 'is_active' => true])->id;
        $customer = $this->createCustomer(['name' => 'Bu Sari']);

        $april = $this->invoice($ctx, '2026-04-10', [['SPP April', 200, null, 0]], $customer);
        $may = $this->invoice($ctx, '2026-05-10', [['Kelas', 300, $d1, 11], ['Kantin', 100, $d2, 11]], $customer);
        $june = $this->invoice($ctx, '2026-06-05', [['SPP Juni', 100, null, 0]], $customer);

        $this->receipt($ctx, $cash, $april, '2026-05-25', 200);
        $this->receipt($ctx, $cash, $may, '2026-05-25', (float) $may['grand_total']);
        $this->receipt($ctx, $cash, $june, '2026-05-25', 100);

        $dep = $this->postJson('/api/sales/customer-deposits', ['deposit_date' => '2026-05-26', 'customer_id' => $customer, 'cash_bank_account_id' => $cash, 'amount' => 500], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/customer-deposits/'.$dep['id'].'/post', [], $ctx['headers'])->assertOk();

        $this->assertEquals(444.0, (float) $may['grand_total']);

        $q = '?start_date=2026-05-01&end_date=2026-05-31';
        $res = $this->getJson('/api/reports/cash-basis-income'.$q, $ctx['headers'])->assertOk();
        $rows = collect($res->json('data.rows'))->keyBy('key');

        $this->assertEquals(600.0, (float) $rows['receipt_current']['total']);   // 200 + 400 tanpa PPN
        $this->assertEquals(44.0, (float) $rows['receipt_tax']['total']);        // PPN dititipkan
        $this->assertEquals(100.0, (float) $rows['receipt_advance']['total']);   // faktur Juni dibayar di Mei
        $this->assertEquals(500.0, (float) $rows['deposit']['total']);

        // Dua subtotal: tanpa dan dengan pembayaran di muka.
        $this->assertEquals(600.0, (float) $res->json('data.income_without_advance.total'));
        $this->assertEquals(1200.0, (float) $res->json('data.income_with_advance.total'));

        // Per departemen mengikuti baris faktur.
        $byDept = $res->json('data.income_without_advance.by_department');
        $this->assertEquals(300.0, (float) $byDept[(string) $d1]);
        $this->assertEquals(100.0, (float) $byDept[(string) $d2]);
        $this->assertEquals(200.0, (float) $byDept['none']);

        $this->assertSame(['2026-05'], $res->json('data.months'));

        // Jembatan: pendapatan Laba Rugi Mei = 400 (faktur Mei), kas dari pelanggan = 744 + 500.
        $bridge = $this->getJson('/api/reports/accrual-cash-bridge'.$q, $ctx['headers'])->assertOk();
        $lines = collect($bridge->json('data.lines'))->keyBy('key');
        $this->assertEquals(400.0, (float) $lines['profit_loss_revenue']['amount']);
        $this->assertEquals(44.0, (float) $lines['tax']['amount']);
        $this->assertEquals(444.0, (float) $lines['billed']['amount']);
        $this->assertEquals(300.0, (float) $lines['ar_increase']['amount']);        // piutang turun 300 -> menambah kas
        $this->assertEquals(744.0, (float) $lines['cash_from_invoices']['amount']);
        $this->assertEquals(500.0, (float) $lines['deposit_received']['amount']);
        $this->assertEquals(1244.0, (float) $lines['total_cash']['amount']);
        $this->assertTrue((bool) $bridge->json('data.check.balanced'));
        $this->assertEquals(0.0, (float) $bridge->json('data.check.difference'));

        // Saldo piutang: awal 200 (faktur April), akhir -100 (faktur Juni sudah terbayar sebelum terbit).
        $this->assertEquals(200.0, (float) $bridge->json('data.receivable.opening_balance'));
        $this->assertEquals(-100.0, (float) $bridge->json('data.receivable.closing_balance'));
    }

    public function test_cash_basis_reports_require_dates(): void
    {
        $this->getJson('/api/reports/cash-basis-income')->assertStatus(401);
        $ctx = $this->setUpTenant();
        $this->getJson('/api/reports/cash-basis-income', $ctx['headers'])->assertStatus(422);
        $this->getJson('/api/reports/accrual-cash-bridge', $ctx['headers'])->assertStatus(422);
    }

    /**
     * @param  list<array{0:string,1:float,2:int|null,3:int}>  $lines
     * @return array<string,mixed>
     */
    private function invoice(array $ctx, string $date, array $lines, int $customer): array
    {
        $payload = ['customer_id' => $customer, 'invoice_date' => $date, 'lines' => array_map(
            fn ($l) => array_filter(['description' => $l[0], 'quantity' => 1, 'unit_price' => $l[1], 'department_id' => $l[2], 'tax_rate' => $l[3]], fn ($v) => $v !== null),
            $lines,
        )];
        $invoice = $this->postJson('/api/sales/invoices', $payload, $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/invoices/'.$invoice['id'].'/post', [], $ctx['headers'])->assertOk();

        return $this->getJson('/api/sales/invoices/'.$invoice['id'], $ctx['headers'])->json('data');
    }

    /**
     * @param  array<string,mixed>  $invoice
     */
    private function receipt(array $ctx, int $cash, array $invoice, string $date, float $amount): void
    {
        $receipt = $this->postJson('/api/sales/receipts', ['receipt_date' => $date, 'customer_id' => $invoice['customer_id'], 'sales_invoice_id' => $invoice['id'], 'cash_bank_account_id' => $cash, 'amount' => $amount], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/receipts/'.$receipt['id'].'/post', [], $ctx['headers'])->assertOk();
    }

    private function seedMappings(): int
    {
        $cash = $this->account('1000', 'Cash', 'asset', 'debit', true);
        $ar = $this->account('1100', 'AR', 'asset', 'debit');
        $revenue = $this->account('4100', 'Revenue', 'revenue', 'credit');
        $deposit = $this->account('2200', 'Customer Deposit', 'liability', 'credit');
        $tax = $this->account('2100', 'Output Tax', 'liability', 'credit');
        foreach (['sales.accounts_receivable' => $ar, 'sales.revenue' => $revenue, 'sales.customer_deposit' => $deposit, 'sales.tax_output' => $tax] as $key => $id) {
            AccountMapping::query()->create(['mapping_key' => $key, 'module' => 'sales', 'account_id' => $id, 'is_required' => true, 'is_active' => true]);
        }

        return $cash;
    }

    private function account(string $code, string $name, string $type, string $normal, bool $cash = false): int
    {
        return (int) ChartOfAccount::query()->create(['account_code' => $code, 'account_name' => $name, 'account_type' => $type, 'normal_balance' => $normal, 'is_cash_bank' => $cash, 'is_active' => true])->id;
    }
}
