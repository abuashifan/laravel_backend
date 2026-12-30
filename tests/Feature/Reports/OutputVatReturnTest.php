<?php

namespace Tests\Feature\Reports;

use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\Reports\Services\Tax\EfakturSalesExportService;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Settings\Models\Tax;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Sales\SalesTestCase;

/**
 * Retur mengurangi PPN Keluaran pada bulan barang dikembalikan, dan fakturnya tetap tampil utuh di bulannya.
 */
class OutputVatReturnTest extends SalesTestCase
{
    private array $ctx;

    private int $customer;

    private int $taxAccount;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ctx = $this->setUpTenant();
        $this->customer = $this->createCustomer(['name' => 'Bu Sari']);
        foreach (['sales.accounts_receivable' => ['1100', 'asset', 'debit'], 'sales.revenue' => ['4100', 'revenue', 'credit'], 'sales.return' => ['4110', 'revenue', 'credit'], 'sales.tax_output' => ['2120', 'liability', 'credit']] as $key => [$code, $type, $balance]) {
            $account = ChartOfAccount::query()->create(['account_code' => $code, 'account_name' => $key, 'account_type' => $type, 'normal_balance' => $balance, 'is_postable' => true, 'is_active' => true]);
            AccountMapping::query()->create(['mapping_key' => $key, 'module' => 'sales', 'account_id' => $account->id, 'is_required' => true, 'is_active' => true]);
        }
        $this->taxAccount = (int) ChartOfAccount::query()->where('account_code', '2120')->value('id');
    }

    public function test_return_in_a_later_month_reduces_the_tax_of_that_month_only(): void
    {
        $invoice = $this->invoice([['quantity' => 2, 'unit_price' => 1000000]]);
        $return = $this->returnLines($invoice, [2], '2026-06-10');
        $this->assertSame('returned', SalesInvoice::query()->findOrFail($invoice)->status);

        $may = $this->report('2026-05-01', '2026-05-31');
        $this->assertEquals([['invoice', 2000000, 220000, 2220000]], $this->numbers($may));

        $june = $this->report('2026-06-01', '2026-06-30');
        $this->assertEquals([['return', -2000000, -220000, -2220000]], $this->numbers($june));
        $this->assertSame([$return['return_number'], SalesInvoice::query()->findOrFail($invoice)->invoice_number, 'Bu Sari'], [$june['rows'][0]['invoice_number'], $june['rows'][0]['source_invoice_number'], $june['rows'][0]['customer_name']]);
        $this->assertEquals([0, 1, -220000], [$june['totals']['invoice_count'], $june['totals']['return_count'], $june['totals']['ppn']]);

        $both = $this->report('2026-05-01', '2026-06-30')['totals'];
        $this->assertEquals([0, 0, 0], [$both['dpp'], $both['ppn'], $both['total']]);
        $this->assertEquals([220000, -220000], [$both['invoices']['ppn'], $both['returns']['ppn']]);

        // Faktur pajaknya tetap harus dibuat walau barangnya kemudian dikembalikan semua.
        $export = app(EfakturSalesExportService::class)->export(['start_date' => '2026-05-01', 'end_date' => '2026-06-30']);
        $this->assertCount(1, $export['rows']);

        $this->patchJson('/api/sales/returns/'.$return['id'].'/void', ['reason' => 'Salah input retur'], $this->ctx['headers'])->assertOk();
        $this->assertSame([], $this->report('2026-06-01', '2026-06-30')['rows']);
    }

    public function test_partial_return_takes_only_the_taxed_part_and_matches_the_ledger(): void
    {
        $lpg = (int) $this->postJson('/api/master-data/products', [
            'product_name' => 'LPG 3 kg', 'product_code' => 'LPG3', 'product_type' => 'non_inventory',
            'tax_id' => Tax::query()->where('method', Tax::METHOD_MARGIN)->value('id'),
            'reference_prices' => [['price' => 12750, 'effective_from' => '2026-01-01']],
        ], $this->ctx['headers'])->assertCreated()->json('data.id');

        // LPG 3 kg dan barang biasa dalam satu faktur; 1.000 dari 3.000 tabung dan 1 dari 4 barang dikembalikan.
        $mixed = $this->invoice([['quantity' => 3000, 'unit_price' => 14000, 'product_id' => $lpg], ['quantity' => 4, 'unit_price' => 50000]]);
        $this->returnLines($mixed, [1000, 1], '2026-05-25');
        // Pajak manual: satu barang 11%, satu tanpa PPN. Yang dikembalikan hanya barang tanpa PPN.
        $manual = $this->invoice([['quantity' => 1, 'unit_price' => 100000, 'tax_rate' => 11], ['quantity' => 2, 'unit_price' => 50000]], false);
        $this->returnLines($manual, [0, 1], '2026-05-26');
        // Faktur tanpa PPN: returnya tidak muncul.
        $untaxed = $this->invoice([['quantity' => 2, 'unit_price' => 70000]], false);
        $this->returnLines($untaxed, [1], '2026-05-27');

        $report = $this->report('2026-05-01', '2026-05-31');
        $returns = array_values(array_filter($this->numbers($report), fn (array $row): bool => $row[0] === 'return'));
        $gasTax = round(40801 / 3, 2); // PPN 3.000 tabung = 1,1/101,1 x 3.750.000 dibulatkan ke bawah
        $this->assertEquals([
            ['return', -(1250000 + 50000), -round($gasTax + 5500, 2), -(14000000 + 55500)],
            ['return', 0, 0, -50000],
        ], $returns);

        $ledger = DB::connection('tenant')->table('journal_entry_lines')->where('account_id', $this->taxAccount)->selectRaw('SUM(credit) - SUM(debit) as net')->value('net');
        $this->assertEquals(round((float) $ledger, 2), $report['totals']['ppn']);
    }

    private function report(string $start, string $end): array
    {
        return $this->getJson("/api/reports/tax/output-vat?start_date={$start}&end_date={$end}", $this->ctx['headers'])->assertOk()->json('data');
    }

    /** @return list<array{0:string,1:float,2:float,3:float}> */
    private function numbers(array $report): array
    {
        return array_map(fn (array $row): array => [$row['type'], $row['dpp'], $row['ppn'], $row['total']], $report['rows']);
    }

    private function invoice(array $lines, bool $taxable = true): int
    {
        $id = (int) $this->postJson('/api/sales/invoices', [
            'customer_id' => $this->customer, 'invoice_date' => '2026-05-20', 'due_date' => '2026-05-20', 'is_taxable' => $taxable,
            'lines' => array_map(fn (array $line): array => ['description' => 'Barang', 'tax_id' => $taxable ? Tax::query()->where('is_default', true)->value('id') : null, ...$line], $lines),
        ], $this->ctx['headers'])->assertCreated()->json('data.id');
        $this->patchJson('/api/sales/invoices/'.$id.'/post', [], $this->ctx['headers'])->assertOk();

        return $id;
    }

    /** @param  list<float>  $quantities  jumlah retur per baris faktur; 0 = baris itu tidak diretur */
    private function returnLines(int $invoiceId, array $quantities, string $date): array
    {
        $invoiceLines = SalesInvoice::query()->with('lines')->findOrFail($invoiceId)->lines;
        $lines = [];
        foreach ($quantities as $i => $quantity) {
            if ($quantity > 0) {
                $lines[] = ['sales_invoice_line_id' => $invoiceLines[$i]->id, 'quantity' => $quantity];
            }
        }
        $return = $this->postJson('/api/sales/returns/from-invoice/'.$invoiceId, ['return_date' => $date, 'lines' => $lines], $this->ctx['headers'])->assertCreated()->json('data');
        if ($return['status'] !== 'posted') {
            $this->patchJson('/api/sales/returns/'.$return['id'].'/post', [], $this->ctx['headers'])->assertOk();
        }

        return $return;
    }
}
