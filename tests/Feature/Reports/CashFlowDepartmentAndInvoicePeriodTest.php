<?php

namespace Tests\Feature\Reports;

use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\Department;
use App\Modules\Sales\Models\CustomerDeposit;
use Tests\Feature\Sales\SalesTestCase;

/**
 * Arus kas per departemen dan uang masuk menurut periode faktur.
 */
class CashFlowDepartmentAndInvoicePeriodTest extends SalesTestCase
{
    public function test_department_report_splits_invoice_collections_by_invoice_line_and_ties_to_the_plain_report(): void
    {
        $ctx = $this->setUpTenant();
        $cash = $this->seedMappings();
        $d1 = Department::query()->create(['code' => 'D1', 'name' => 'Kelas', 'is_active' => true])->id;
        $d2 = Department::query()->create(['code' => 'D2', 'name' => 'Kantin', 'is_active' => true])->id;

        // Faktur 400: 300 untuk Kelas, 100 untuk Kantin, lunas.
        $a = $this->invoice($ctx, '2026-05-10', [['Kelas', 300, $d1], ['Kantin', 100, $d2]]);
        $this->receipt($ctx, $cash, $a, '2026-05-12', 400);
        // Faktur 100 tanpa departemen, dibayar separuh.
        $b = $this->invoice($ctx, '2026-05-11', [['Lain', 100, null]]);
        $this->receipt($ctx, $cash, $b, '2026-05-13', 50);
        // Uang muka 60 belum dialokasikan -> tanpa departemen.
        $this->postJson('/api/sales/customer-deposits', ['deposit_date' => '2026-05-14', 'customer_id' => $this->createCustomer(), 'cash_bank_account_id' => $cash, 'amount' => 60], $ctx['headers'])->assertStatus(201);
        $this->patchJson('/api/sales/customer-deposits/'.CustomerDeposit::query()->value('id').'/post', [], $ctx['headers'])->assertOk();

        $q = '?start_date=2026-05-01&end_date=2026-05-31';
        $plain = $this->getJson('/api/reports/cash-flow-direct'.$q, $ctx['headers'])->assertOk();
        $res = $this->getJson('/api/reports/cash-flow-department'.$q, $ctx['headers'])->assertOk();

        // Total sama dengan laporan tanpa pemisahan.
        $this->assertEquals((float) $plain->json('data.summary.cash_in'), (float) $res->json('data.summary.cash_in'));
        $this->assertEquals(510.0, (float) $res->json('data.summary.cash_in'));

        $dept = $res->json('data.summary.by_department');
        $this->assertEquals(300.0, (float) $dept[(string) $d1]['cash_in']);
        $this->assertEquals(100.0, (float) $dept[(string) $d2]['cash_in']);
        $this->assertEquals(110.0, (float) $dept['none']['cash_in']); // 50 pelunasan tanpa dept + 60 uang muka

        // Tiap baris: jumlah kolom departemen = total baris, dan sama dengan baris di laporan biasa.
        $plainLines = collect($plain->json('data.sections'))->flatMap(fn ($s) => $s['lines'])->keyBy('account_name');
        foreach ($res->json('data.sections') as $section) {
            foreach ($section['lines'] as $line) {
                $this->assertEqualsWithDelta($line['cash_in'], array_sum(array_column($line['by_department'], 'cash_in')), 0.01);
                $this->assertEqualsWithDelta((float) $plainLines[$line['account_name']]['cash_in'], (float) $line['cash_in'], 0.01);
            }
        }

        // Nama kolom: departemen berkode urut, "Tanpa departemen" paling akhir.
        $names = array_column($res->json('data.departments'), 'name');
        $this->assertSame(['Kelas', 'Kantin', 'Tanpa departemen'], $names);

        // Filter satu departemen hanya memuat departemen itu.
        $only = $this->getJson('/api/reports/cash-flow-department'.$q.'&department_id='.$d1, $ctx['headers'])->assertOk();
        $this->assertSame(['Kelas'], array_column($only->json('data.departments'), 'name'));
        $this->assertEquals(300.0, (float) $only->json('data.summary.by_department')[(string) $d1]['cash_in']);
    }

    public function test_department_report_requires_permission_and_dates(): void
    {
        $this->getJson('/api/reports/cash-flow-department')->assertStatus(401);
        $ctx = $this->setUpTenant();
        $this->getJson('/api/reports/cash-flow-department', $ctx['headers'])->assertStatus(422);
    }

    public function test_invoice_period_report_buckets_receipts_by_invoice_month_and_traces_deposits(): void
    {
        $ctx = $this->setUpTenant();
        $cash = $this->seedMappings();
        $customer = $this->createCustomer(['name' => 'Bu Sari']);

        $april = $this->invoice($ctx, '2026-04-10', [['SPP April', 200, null]], $customer);
        $may = $this->invoice($ctx, '2026-05-20', [['SPP Mei', 300, null]], $customer);
        $june = $this->invoice($ctx, '2026-06-05', [['SPP Juni', 100, null]], $customer);
        $juneOpen = $this->invoice($ctx, '2026-05-22', [['Seragam', 150, null]], $customer);

        $this->receipt($ctx, $cash, $april, '2026-05-25', 200);   // piutang bulan lalu
        $this->receipt($ctx, $cash, $may, '2026-05-25', 300);     // bulan yang sama
        $this->receipt($ctx, $cash, $june, '2026-05-25', 100);    // dibayar di muka

        // Uang muka 500: 150 dipakai untuk faktur Seragam, sisa 350 belum dialokasikan.
        $dep = $this->postJson('/api/sales/customer-deposits', ['deposit_date' => '2026-05-26', 'customer_id' => $customer, 'cash_bank_account_id' => $cash, 'amount' => 500], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/customer-deposits/'.$dep['id'].'/post', [], $ctx['headers'])->assertOk();
        $this->postJson('/api/sales/customer-deposits/'.$dep['id'].'/allocate-to-invoice/'.$juneOpen['id'], ['amount' => 150], $ctx['headers'])->assertOk();

        $res = $this->getJson('/api/reports/cash-flow-invoice-period?type=sales&start_date=2026-05-01&end_date=2026-05-31', $ctx['headers'])->assertOk();

        $s = $res->json('data.summary');
        $this->assertEquals(300.0, (float) $s['invoice_same_month']);
        $this->assertEquals(200.0, (float) $s['invoice_earlier']);
        $this->assertEquals(100.0, (float) $s['invoice_later']);
        $this->assertEquals(150.0, (float) $s['deposit_allocated']);
        $this->assertEquals(350.0, (float) $s['deposit_unallocated']);
        $this->assertEquals(1100.0, (float) $s['total']);

        // Total uang masuk = kas masuk di laporan arus kas langsung.
        $plain = $this->getJson('/api/reports/cash-flow-direct?start_date=2026-05-01&end_date=2026-05-31', $ctx['headers'])->json('data.summary.cash_in');
        $this->assertEquals((float) $plain, (float) $s['total']);

        $month = $res->json('data.months.0');
        $this->assertSame('2026-05', $month['month']);
        $byMonth = collect($month['by_invoice_month'])->keyBy('invoice_month');
        $this->assertEquals(200.0, (float) $byMonth['2026-04']['invoice_amount']);
        $this->assertSame('earlier', $byMonth['2026-04']['timing']);
        $this->assertEquals(100.0, (float) $byMonth['2026-06']['invoice_amount']);
        $this->assertEquals(150.0, (float) $byMonth['2026-05']['deposit_amount']);

        $row = collect($res->json('data.rows'))->firstWhere('invoice_number', $april['invoice_number']);
        $this->assertSame('Bu Sari', $row['party_name']);
        $this->assertSame('2026-04-10', $row['invoice_date']);
    }

    public function test_invoice_period_report_includes_a_deposit_that_is_fully_allocated(): void
    {
        $ctx = $this->setUpTenant();
        $cash = $this->seedMappings();
        $customer = $this->createCustomer(['name' => 'Bu Sari']);
        $invoice = $this->invoice($ctx, '2026-05-20', [['SPP', 300, null, 0]], $customer);

        // Uang muka 300 dipakai habis untuk satu faktur -> status fully_allocated.
        $dep = $this->postJson('/api/sales/customer-deposits', ['deposit_date' => '2026-05-10', 'customer_id' => $customer, 'cash_bank_account_id' => $cash, 'amount' => 300], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/customer-deposits/'.$dep['id'].'/post', [], $ctx['headers'])->assertOk();
        $this->postJson('/api/sales/customer-deposits/'.$dep['id'].'/allocate-to-invoice/'.$invoice['id'], ['amount' => 300], $ctx['headers'])->assertOk();
        $this->assertSame('fully_allocated', $this->getJson('/api/sales/customer-deposits/'.$dep['id'], $ctx['headers'])->json('data.status'));

        $res = $this->getJson('/api/reports/cash-flow-invoice-period?type=sales&start_date=2026-05-01&end_date=2026-05-31', $ctx['headers'])->assertOk();
        $this->assertEquals(300.0, (float) $res->json('data.summary.deposit_allocated'));
        $this->assertEquals(0.0, (float) $res->json('data.summary.deposit_unallocated'));

        // Total uang masuk = kas masuk di arus kas langsung.
        $plain = (float) $this->getJson('/api/reports/cash-flow-direct?start_date=2026-05-01&end_date=2026-05-31', $ctx['headers'])->json('data.summary.cash_in');
        $this->assertEquals($plain, (float) $res->json('data.summary.total'));
    }

    public function test_invoice_period_report_validates_type(): void
    {
        $ctx = $this->setUpTenant();
        $this->getJson('/api/reports/cash-flow-invoice-period?type=x&start_date=2026-05-01&end_date=2026-05-31', $ctx['headers'])->assertStatus(422);
        $this->getJson('/api/reports/cash-flow-invoice-period?type=purchase&start_date=2026-05-01&end_date=2026-05-31', $ctx['headers'])
            ->assertOk()->assertJsonPath('data.summary.total', 0)->assertJsonPath('data.rows', []);
    }

    /**
     * @param  list<array{0:string,1:float,2:int|null}>  $lines
     * @return array<string,mixed>
     */
    private function invoice(array $ctx, string $date, array $lines, ?int $customer = null): array
    {
        $payload = ['customer_id' => $customer ?? $this->createCustomer(), 'invoice_date' => $date, 'lines' => array_map(
            fn ($l) => array_filter(['description' => $l[0], 'quantity' => 1, 'unit_price' => $l[1], 'department_id' => $l[2]], fn ($v) => $v !== null),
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
        foreach (['sales.accounts_receivable' => $ar, 'sales.revenue' => $revenue, 'sales.customer_deposit' => $deposit] as $key => $id) {
            AccountMapping::query()->create(['mapping_key' => $key, 'module' => 'sales', 'account_id' => $id, 'is_required' => true, 'is_active' => true]);
        }

        return $cash;
    }

    private function account(string $code, string $name, string $type, string $normal, bool $cash = false): int
    {
        return (int) ChartOfAccount::query()->create(['account_code' => $code, 'account_name' => $name, 'account_type' => $type, 'normal_balance' => $normal, 'is_cash_bank' => $cash, 'is_active' => true, 'is_postable' => true])->id;
    }
}
