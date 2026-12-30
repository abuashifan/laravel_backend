<?php

namespace Tests\Feature\Reports;

use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Settings\Models\Tax;
use App\Shared\Models\CompanyModuleSetting;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Sales\SalesTestCase;

/**
 * Selisih antara pendapatan di Laba Rugi dan DPP di laporan PPN Keluaran selalu terurai habis per penyebab.
 */
class IncomeVatDifferenceTest extends SalesTestCase
{
    private const PERIOD = '?start_date=2026-05-01&end_date=2026-05-31';

    private array $ctx;

    private int $customer;

    /** @var array<string,int> */
    private array $accounts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->ctx = $this->setUpTenant();
        CompanyModuleSetting::query()->updateOrCreate(['company_id' => $this->ctx['company']->id], ['tax_enabled' => true]);
        $this->customer = $this->createCustomer(['name' => 'Bu Sari']);
        foreach ([
            'cash' => ['1000', 'asset', 'debit', null], 'ar' => ['1100', 'asset', 'debit', 'sales.accounts_receivable'],
            'revenue' => ['4100', 'revenue', 'credit', 'sales.revenue'], 'return' => ['4110', 'revenue', 'credit', 'sales.return'],
            'discount' => ['4120', 'revenue', 'credit', 'sales.discount'], 'interest' => ['7100', 'revenue', 'credit', null],
            'tax' => ['2120', 'liability', 'credit', 'sales.tax_output'],
        ] as $name => [$code, $type, $balance, $mapping]) {
            $this->accounts[$name] = (int) ChartOfAccount::query()->create(['account_code' => $code, 'account_name' => $name, 'account_type' => $type, 'normal_balance' => $balance, 'is_cash_bank' => $name === 'cash', 'is_postable' => true, 'is_active' => true])->id;
            if ($mapping !== null) {
                AccountMapping::query()->create(['mapping_key' => $mapping, 'module' => 'sales', 'account_id' => $this->accounts[$name], 'is_required' => false, 'is_active' => true]);
            }
        }
    }

    public function test_every_cause_is_listed_and_the_amounts_add_up_to_the_vat_base(): void
    {
        $lpg = (int) $this->postJson('/api/master-data/products', [
            'product_name' => 'LPG 3 kg', 'product_code' => 'LPG3', 'product_type' => 'non_inventory',
            'tax_id' => Tax::query()->where('method', Tax::METHOD_MARGIN)->value('id'),
            'reference_prices' => [['price' => 12750, 'effective_from' => '2026-01-01']],
        ], $this->ctx['headers'])->assertCreated()->json('data.id');

        // Kena PPN, diskon 10%, lalu separuhnya diretur.
        $taxed = $this->invoice(['is_taxable' => true], [[1000000, 2, null, 0, 10]]);
        $gas = $this->invoice(['is_taxable' => true], [[14000, 100, $lpg]]);
        $this->invoice(['untaxed_reason' => 'Buku pelajaran, PPN dibebaskan'], [[300000, 1]]);
        $plain = $this->invoice([], [[200000, 2]]);
        // Manual: satu barang 11%, satu barang tanpa PPN.
        $this->invoice([], [[100000, 1, null, 11], [50000, 1]]);
        // Kena PPN lalu diretur seluruhnya: pendapatan dan dasar PPN sama-sama kembali nol.
        $returned = $this->invoice(['is_taxable' => true], [[400000, 1]]);
        $this->returnInvoice($taxed, 1);
        $this->returnInvoice($returned, 1);
        $this->returnInvoice($plain, 1);
        $this->returnInvoice($gas, 40);
        $this->journal('cash_receipt', [['cash', 25000, 0], ['interest', 0, 25000]]);
        $this->journal('pos_shift', [['cash', 90000, 0], ['discount', 10000, 0], ['revenue', 0, 100000]]);
        $this->journal('sales_receipt', [['cash', 95000, 0], ['discount', 5000, 0], ['ar', 0, 100000]]);
        $this->journal('pos_shift', [['cash', 7777, 0], ['revenue', 0, 7777]], '2026-06-01');

        $report = $this->report();
        $lines = collect($report['lines'])->pluck('amount', 'key')->all();
        $lpgRevenue = 1400000 - 1360.04; // PPN 1,1/101,1 dari 125.000, dikeluarkan dari harga
        $this->assertEquals([
            // Retur 1 barang tanpa PPN dan 40 tabung (PPN 544,02); retur barang kena PPN biasa tidak menimbulkan selisih.
            'other_income' => -25000, 'pos_sales' => -90000, 'sales_returns' => 200000 + (560000 - 544.02 - 50000), 'settlement_discount' => 5000,
            'untaxed_with_reason' => -300000, 'untaxed_without_reason' => -400000,
            'lpg_margin' => -round($lpgRevenue - 125000, 2), 'untaxed_goods' => -50000,
        ], $lines);
        $this->assertEquals(900000 + 75000 + 100000, $report['vat_base']);
        $this->assertEquals($report['vat_base'], round($report['revenue'] + array_sum($lines), 2));
        $this->assertEquals(0.0, $report['unexplained']);
        $this->assertEquals(round($report['revenue'] - $report['vat_base'], 2), $report['difference']);
        $this->assertEquals([['taxed_returns', 900000 + 400000 + 50000], ['invoice_discount', 200000]], array_map(fn (array $n): array => [$n['key'], $n['amount']], $report['notes']));

        $profitLoss = $this->getJson('/api/reports/profit-loss'.self::PERIOD, $this->ctx['headers'])->assertOk()->json('data.totals.total_revenue');
        $this->assertEquals((float) $profitLoss, $report['revenue']);

        // Rincian tiap baris berjumlah sama dengan barisnya.
        foreach ($report['lines'] as $line) {
            $detail = $this->documents($line['key']);
            $this->assertEquals([$line['amount'], $line['document_count']], [$detail['total'], count($detail['rows'])], $line['key']);
        }
        $this->assertSame([['invoice', $plain, 'Bu Sari']], array_map(fn (array $r): array => [$r['type'], $r['id'], $r['description']], $this->documents('untaxed_without_reason')['rows']));
    }

    public function test_reason_can_be_added_to_a_posted_invoice_without_changing_its_numbers(): void
    {
        $id = $this->invoice([], [[200000, 1]]);
        $before = SalesInvoice::query()->findOrFail($id);
        $this->assertSame(['untaxed_without_reason'], array_column($this->report()['lines'], 'key'));
        $this->assertTrue($this->report()['lines'][0]['needs_check']);

        $this->patchJson("/api/sales/invoices/{$id}/untaxed-reason", ['untaxed_reason' => ' Ekspor '], $this->ctx['headers'])->assertOk()->assertJsonPath('data.untaxed_reason', 'Ekspor');
        $after = SalesInvoice::query()->findOrFail($id);
        $this->assertSame([$before->status, $before->journal_entry_id, $before->revision_no], [$after->status, $after->journal_entry_id, $after->revision_no]);
        $this->assertSame(['untaxed_with_reason'], array_column($this->report()['lines'], 'key'));

        $this->patchJson("/api/sales/invoices/{$id}/untaxed-reason", ['untaxed_reason' => null], $this->ctx['headers'])->assertOk()->assertJsonPath('data.untaxed_reason', null);
        $this->patchJson("/api/sales/invoices/{$id}/untaxed-reason", [], $this->ctx['headers'])->assertStatus(422);
        $taxed = $this->invoice(['is_taxable' => true, 'untaxed_reason' => 'Diabaikan'], [[1000, 1]]);
        $this->assertNull(SalesInvoice::query()->findOrFail($taxed)->untaxed_reason);
        $this->patchJson("/api/sales/invoices/{$taxed}/untaxed-reason", ['untaxed_reason' => 'x'], $this->ctx['headers'])->assertStatus(422)->assertJsonPath('code', 'UNTAXED_REASON_NOT_APPLICABLE');
    }

    public function test_reason_follows_the_draft_and_is_dropped_once_the_invoice_is_taxable(): void
    {
        $id = $this->invoice(['untaxed_reason' => 'Ekspor'], [[1000, 1]], post: false);
        $patch = fn (array $data) => $this->patchJson('/api/sales/invoices/'.$id, $data, $this->ctx['headers'])->assertOk();
        $patch(['notes' => 'ubah catatan'])->assertJsonPath('data.untaxed_reason', 'Ekspor');
        $patch(['is_taxable' => true])->assertJsonPath('data.untaxed_reason', null);
    }

    public function test_company_without_vat_status_is_not_told_to_check_its_untaxed_invoices(): void
    {
        CompanyModuleSetting::query()->where('company_id', $this->ctx['company']->id)->update(['tax_enabled' => false]);
        $this->invoice([], [[200000, 1]]);
        $report = $this->report();
        $this->assertFalse($report['is_taxable_company']);
        $this->assertFalse($report['lines'][0]['needs_check']);
    }

    public function test_ledger_that_no_longer_matches_the_invoices_is_shown_as_unexplained(): void
    {
        $id = $this->invoice(['is_taxable' => true], [[1000000, 1]]);
        $this->assertEquals([[], 0], [$this->report()['lines'], $this->report()['unexplained']]);

        $journalId = SalesInvoice::query()->findOrFail($id)->journal_entry_id;
        DB::connection('tenant')->table('journal_entry_lines')->where('journal_entry_id', $journalId)->where('account_id', $this->accounts['revenue'])->update(['credit' => 1000500]);
        $this->assertEquals(-500, $this->report()['unexplained']);
    }

    public function test_access_and_filters(): void
    {
        $this->getJson('/api/reports/tax/income-vat-difference', $this->ctx['headers'])->assertStatus(422);
        $this->getJson('/api/reports/tax/income-vat-difference/documents'.self::PERIOD, $this->ctx['headers'])->assertStatus(422);
        $this->getJson('/api/reports/tax/income-vat-difference/documents'.self::PERIOD.'&line=apa', $this->ctx['headers'])->assertStatus(422);
        $empty = $this->report();
        $this->assertEquals([0, 0, [], 0], [$empty['revenue'], $empty['vat_base'], $empty['lines'], $empty['unexplained']]);

        $other = $this->setUpTenant(role: 'noaccess');
        $this->getJson('/api/reports/tax/income-vat-difference'.self::PERIOD, $other['headers'])->assertStatus(403);
        $this->patchJson('/api/sales/invoices/1/untaxed-reason', ['untaxed_reason' => 'x'], $other['headers'])->assertStatus(403);
    }

    private function report(): array
    {
        return $this->getJson('/api/reports/tax/income-vat-difference'.self::PERIOD, $this->ctx['headers'])->assertOk()->json('data');
    }

    private function documents(string $line): array
    {
        return $this->getJson('/api/reports/tax/income-vat-difference/documents'.self::PERIOD.'&line='.$line, $this->ctx['headers'])->assertOk()->json('data');
    }

    /**
     * @param  list<array{0:float,1:float,2?:int|null,3?:float,4?:float}>  $lines  harga, jumlah, produk, pajak%, diskon%
     */
    private function invoice(array $header, array $lines, bool $post = true): int
    {
        $id = (int) $this->postJson('/api/sales/invoices', array_merge(['customer_id' => $this->customer, 'invoice_date' => '2026-05-20', 'due_date' => '2026-05-20'], $header, [
            'lines' => array_map(fn (array $l): array => ['description' => 'Barang', 'unit_price' => $l[0], 'quantity' => $l[1], 'product_id' => $l[2] ?? null, 'tax_rate' => $l[3] ?? 0, 'discount_type' => 'percent', 'discount_value' => $l[4] ?? 0], $lines),
        ]), $this->ctx['headers'])->assertCreated()->json('data.id');
        if ($post) {
            $this->patchJson('/api/sales/invoices/'.$id.'/post', [], $this->ctx['headers'])->assertOk();
        }

        return $id;
    }

    private function returnInvoice(int $invoiceId, float $quantity): void
    {
        $lineId = SalesInvoice::query()->with('lines')->findOrFail($invoiceId)->lines[0]->id;
        $return = $this->postJson('/api/sales/returns/from-invoice/'.$invoiceId, ['return_date' => '2026-05-25', 'lines' => [['sales_invoice_line_id' => $lineId, 'quantity' => $quantity]]], $this->ctx['headers'])->assertCreated()->json('data');
        if ($return['status'] !== 'posted') {
            $this->patchJson('/api/sales/returns/'.$return['id'].'/post', [], $this->ctx['headers'])->assertOk();
        }
    }

    /**
     * @param  list<array{0:string,1:float,2:float}>  $lines  akun, debit, kredit
     */
    private function journal(string $sourceType, array $lines, string $date = '2026-05-28'): void
    {
        $db = DB::connection('tenant');
        $id = $db->table('journal_entries')->insertGetId(['journal_number' => uniqid('J'), 'journal_date' => $date, 'description' => $sourceType, 'status' => 'posted', 'source_type' => $sourceType, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($lines as $order => [$account, $debit, $credit]) {
            $db->table('journal_entry_lines')->insert(['journal_entry_id' => $id, 'account_id' => $this->accounts[$account], 'debit' => $debit, 'credit' => $credit, 'line_order' => $order + 1, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
}
