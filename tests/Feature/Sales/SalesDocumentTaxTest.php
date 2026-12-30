<?php

namespace Tests\Feature\Sales;

use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\Reports\Services\Tax\EfakturSalesExportService;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Settings\Models\Tax;
use Illuminate\Support\Facades\DB;

/**
 * Dokumen kena PPN memakai tarif dari pengaturan sesuai tanggal dokumen; dokumen lain memakai persen manual.
 */
class SalesDocumentTaxTest extends SalesTestCase
{
    private array $ctx;

    private int $ppn;

    private int $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ctx = $this->setUpTenant();
        $tax = Tax::query()->where('is_default', true)->firstOrFail();
        $tax->rates()->create(['rate' => 12, 'effective_from' => '2026-06-01']);
        $this->ppn = $tax->id;
        $this->customer = $this->createCustomer();
        foreach (['sales.accounts_receivable' => ['1100', 'asset', 'debit'], 'sales.revenue' => ['4100', 'revenue', 'credit'], 'sales.tax_output' => ['2120', 'liability', 'credit']] as $key => [$code, $type, $balance]) {
            $account = ChartOfAccount::query()->create(['account_code' => $code, 'account_name' => $key, 'account_type' => $type, 'normal_balance' => $balance, 'is_postable' => true, 'is_active' => true]);
            AccountMapping::query()->create(['mapping_key' => $key, 'module' => 'sales', 'account_id' => $account->id, 'is_required' => true, 'is_active' => true]);
        }
    }

    public function test_taxable_invoice_uses_the_rate_in_force_on_its_date(): void
    {
        // Persen yang dikirim (5) diabaikan: tarif ditentukan server.
        $id = $this->invoice(['is_taxable' => true], ['tax_id' => $this->ppn, 'tax_rate' => 5], '2026-05-31');
        $invoice = SalesInvoice::query()->with('lines')->findOrFail($id);
        $this->assertEquals([11.0, 22.0, 222.0], [(float) $invoice->lines[0]->tax_rate, (float) $invoice->tax_total, (float) $invoice->grand_total]);

        // Tanggalnya digeser ke setelah tarif baru berlaku.
        $this->patchJson('/api/sales/invoices/'.$id, $this->payload(['is_taxable' => true], ['tax_id' => $this->ppn], '2026-06-01'), $this->ctx['headers'])->assertOk();
        $this->assertEquals(24.0, (float) $invoice->refresh()->tax_total);
    }

    public function test_manual_tax_is_kept_and_still_appears_in_the_vat_reports(): void
    {
        $id = $this->invoice(['is_taxable' => false], ['tax_id' => $this->ppn, 'tax_rate' => 5], '2026-05-20');
        $invoice = SalesInvoice::query()->with('lines')->findOrFail($id);
        $this->assertNull($invoice->lines[0]->tax_id);
        $this->assertEquals(10.0, (float) $invoice->tax_total);
        $withoutTax = $this->invoice(['is_taxable' => false], ['tax_rate' => 0], '2026-05-20');
        foreach ([$id, $withoutTax] as $draft) {
            $this->patchJson('/api/sales/invoices/'.$draft.'/post', [], $this->ctx['headers'])->assertOk();
        }

        $report = $this->getJson('/api/reports/tax/output-vat?start_date=2026-05-01&end_date=2026-05-31', $this->ctx['headers'])->assertOk()->json('data');
        $this->assertSame([$id], array_column($report['rows'], 'id'));
        $this->assertEquals(10.0, $report['totals']['ppn']);
    }

    public function test_order_made_before_a_rate_change_is_invoiced_at_the_new_rate(): void
    {
        $order = $this->postJson('/api/sales/orders', ['customer_id' => $this->customer, 'order_date' => '2026-05-20', 'is_taxable' => true, 'lines' => [
            ['description' => 'Jasa', 'quantity' => 2, 'unit_price' => 100, 'tax_id' => $this->ppn],
        ]], $this->ctx['headers'])->assertCreated()->json('data');
        $this->assertEquals(22.0, $order['tax_total']);

        $invoice = $this->postJson('/api/sales/invoices/from-sales-order/'.$order['id'], ['invoice_date' => '2026-06-02'], $this->ctx['headers'])->assertCreated()->json('data');
        $this->assertTrue($invoice['is_taxable']);
        $this->assertEquals(24.0, $invoice['tax_total']);
    }

    public function test_invoice_from_a_delivery_keeps_the_taxable_mark_of_the_order(): void
    {
        $order = $this->postJson('/api/sales/orders', ['customer_id' => $this->customer, 'order_date' => '2026-05-20', 'is_taxable' => true, 'lines' => [
            ['description' => 'Jasa', 'quantity' => 2, 'unit_price' => 100, 'tax_id' => $this->ppn],
        ]], $this->ctx['headers'])->assertCreated()->json('data');
        $delivery = $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order['id'], ['delivery_date' => '2026-05-21'], $this->ctx['headers'])->assertCreated()->json('data');
        if ($delivery['status'] !== 'delivered') {
            $this->patchJson('/api/sales/delivery-orders/'.$delivery['id'].'/deliver', [], $this->ctx['headers'])->assertOk();
        }
        $invoice = $this->postJson('/api/sales/invoices/from-delivery-order/'.$delivery['id'], ['invoice_date' => '2026-05-22'], $this->ctx['headers'])->assertCreated()->json('data');
        $this->assertTrue($invoice['is_taxable']);
        $this->assertEquals(22.0, $invoice['tax_total']);
    }

    public function test_unknown_tax_and_date_without_a_rate_are_rejected(): void
    {
        $this->postJson('/api/sales/invoices', $this->payload(['is_taxable' => true], ['tax_id' => 9999], '2026-05-20'), $this->ctx['headers'])->assertStatus(422)->assertJsonValidationErrors(['lines.0.tax_id']);
        $future = Tax::query()->create(['name' => 'Pajak Baru', 'is_active' => true]);
        $future->rates()->create(['rate' => 3, 'effective_from' => '2026-07-01']);
        $this->postJson('/api/sales/invoices', $this->payload(['is_taxable' => true], ['tax_id' => $future->id], '2026-05-20'), $this->ctx['headers'])->assertStatus(422)->assertJsonPath('code', 'TAX_RATE_NOT_AVAILABLE');
    }

    public function test_lpg_tax_is_taken_from_the_margin_and_already_in_the_price(): void
    {
        $lpg = $this->lpg();
        // Contoh lampiran PMK 62/2022: 5.000 tabung, harga agen 14.000, HJE 12.750. Di sana 68.001 (dibulatkan ke bawah);
        // Finlite membulatkan biasa ke dua angka di belakang koma.
        $id = $this->invoice(['is_taxable' => true], ['product_id' => $lpg, 'quantity' => 5000, 'unit_price' => 14000, 'tax_id' => $this->ppn], '2026-05-20');
        $this->patchJson('/api/sales/invoices/'.$id.'/post', [], $this->ctx['headers'])->assertOk();
        $invoice = SalesInvoice::query()->with('lines')->findOrFail($id);
        $this->assertEquals([69931998.02, 68001.98, 70000000.0, 6250000.0], [(float) $invoice->subtotal_after_discount, (float) $invoice->tax_total, (float) $invoice->grand_total, (float) $invoice->tax_base_total]);
        $this->assertEquals([1.1, 12750.0], [(float) $invoice->lines[0]->tax_rate, (float) $invoice->lines[0]->tax_reference_price]);
        $journal = DB::connection('tenant')->table('journal_entry_lines')->where('journal_entry_id', $invoice->journal_entry_id)->orderBy('line_order')->get();
        $this->assertEquals([[70000000.0, 0.0], [0.0, 69931998.02], [0.0, 68001.98]], $journal->map(fn ($l) => [(float) $l->debit, (float) $l->credit])->all());

        // HJE yang naik setelahnya hanya berlaku untuk dokumen sejak tanggal itu.
        $later = $this->invoice(['is_taxable' => true], ['product_id' => $lpg, 'quantity' => 1, 'unit_price' => 15500], '2026-06-02');
        $this->assertEquals(16.32, (float) SalesInvoice::query()->findOrFail($later)->tax_total);

        // Retur sebagian membalik PPN sebanding.
        $return = $this->postJson('/api/sales/returns/from-invoice/'.$id, ['return_date' => '2026-05-21', 'lines' => [['sales_invoice_line_id' => $invoice->lines[0]->id, 'quantity' => 2500]]], $this->ctx['headers'])->assertCreated()->json('data');
        $this->assertEquals([35000000.0, 34000.99, 34965999.01], [$return['grand_total'], $return['tax_total'], $return['subtotal_before_discount']]);
    }

    public function test_lpg_sold_at_or_below_the_reference_price_has_no_tax(): void
    {
        $lpg = $this->lpg();
        foreach ([12750, 12000] as $price) {
            $id = $this->invoice(['is_taxable' => true], ['product_id' => $lpg, 'quantity' => 10, 'unit_price' => $price], '2026-05-20');
            $invoice = SalesInvoice::query()->findOrFail($id);
            $this->assertEquals([0.0, 10.0 * $price], [(float) $invoice->tax_total, (float) $invoice->grand_total]);
        }
        $this->assertEquals(0.0, (float) SalesInvoice::query()->findOrFail($this->invoice(['is_taxable' => false], ['product_id' => $lpg, 'quantity' => 10, 'unit_price' => 14000], '2026-05-20'))->tax_total);

        $this->postJson('/api/sales/invoices', $this->payload(['is_taxable' => true], ['product_id' => $lpg, 'unit_price' => 14000], '2025-12-31'), $this->ctx['headers'])
            ->assertStatus(422)->assertJsonPath('code', 'REFERENCE_PRICE_NOT_AVAILABLE');
    }

    public function test_lpg_mixed_with_other_goods_and_a_document_discount(): void
    {
        $lpg = $this->lpg();
        // LPG 3 kg 100 x 14.000 = 1.400.000 dan barang lain 600.000, diskon dokumen 10%.
        $payload = $this->payload(['is_taxable' => true, 'header_discount_type' => 'percent', 'header_discount_value' => 10], ['product_id' => $lpg, 'quantity' => 100, 'unit_price' => 14000], '2026-05-20');
        $payload['lines'][] = ['description' => 'LPG 12 kg', 'quantity' => 3, 'unit_price' => 200000, 'tax_id' => $this->ppn];
        $id = $this->postJson('/api/sales/invoices', $payload, $this->ctx['headers'])->assertCreated()->json('data.id');
        $invoice = SalesInvoice::query()->findOrFail($id);
        // LPG dibayar 1.260.000, di bawah HJE 1.275.000: tidak ada PPN. Barang lain 540.000 x 11%.
        $this->assertEquals([1800000.0, 59400.0, 1859400.0, 540000.0], [(float) $invoice->subtotal_after_discount, (float) $invoice->tax_total, (float) $invoice->grand_total, (float) $invoice->tax_base_total]);

        $payload['header_discount_value'] = 5;
        $this->patchJson('/api/sales/invoices/'.$id, $payload, $this->ctx['headers'])->assertOk();
        $invoice->refresh();
        // LPG dibayar 1.330.000, selisih 55.000 -> 598,42; barang lain 570.000 x 11% = 62.700.
        $this->assertEquals([63298.42, 1962700.0, 625000.0], [(float) $invoice->tax_total, (float) $invoice->grand_total, (float) $invoice->tax_base_total]);
        $this->assertEquals((float) $invoice->grand_total, (float) $invoice->subtotal_after_discount + (float) $invoice->tax_total);
        $account = ChartOfAccount::query()->create(['account_code' => '4120', 'account_name' => 'Diskon', 'account_type' => 'revenue', 'normal_balance' => 'debit', 'is_postable' => true, 'is_active' => true]);
        AccountMapping::query()->create(['mapping_key' => 'sales.discount', 'module' => 'sales', 'account_id' => $account->id, 'is_required' => false, 'is_active' => true]);
        $this->patchJson('/api/sales/invoices/'.$id.'/post', [], $this->ctx['headers'])->assertOk();
        $sum = DB::connection('tenant')->table('journal_entry_lines')->where('journal_entry_id', $invoice->refresh()->journal_entry_id)->selectRaw('SUM(debit) as debit, SUM(credit) as credit')->first();
        $this->assertEquals((float) $sum->debit, (float) $sum->credit);

        $report = $this->getJson('/api/reports/tax/output-vat?start_date=2026-05-01&end_date=2026-05-31', $this->ctx['headers'])->assertOk()->json('data.totals');
        $this->assertEquals([625000.0, 63298.42, 1962700.0], [$report['dpp'], $report['ppn'], $report['total']]);
        // Kode transaksinya berbeda, jadi dua baris e-Faktur.
        $rows = app(EfakturSalesExportService::class)->export([])['rows'];
        $this->assertSame([['570000', '62700', '632700', $invoice->invoice_number, ''], ['55000', '598', '1330000', $invoice->invoice_number, '05']], array_map(fn (array $row): array => array_slice($row, 6), $rows));
    }

    public function test_product_with_margin_tax_needs_a_reference_price(): void
    {
        $lpg = $this->lpg();
        $this->patchJson('/api/master-data/products/'.$lpg, ['reference_prices' => []], $this->ctx['headers'])->assertStatus(422)->assertJsonPath('code', 'REFERENCE_PRICE_REQUIRED');
        $this->assertCount(2, $this->getJson('/api/master-data/products/'.$lpg, $this->ctx['headers'])->assertOk()->json('data.reference_prices'));

        $products = $this->getJson('/api/settings/taxes', $this->ctx['headers'])->assertOk()->json('data.products');
        $this->assertSame([$lpg], array_column($products, 'id'));
        $this->assertSame('2026-06-01', $products[0]['reference_prices'][0]['effective_from']);
    }

    /** Barang biasa, barang mewah, dan LPG 3 kg di satu faktur: masing-masing memakai jenis PPN produknya. */
    public function test_each_product_brings_its_own_kind_of_tax_to_one_invoice(): void
    {
        $product = fn (string $code, ?int $taxId): int => (int) $this->postJson('/api/master-data/products', [
            'product_name' => $code, 'product_code' => $code, 'product_type' => 'non_inventory', 'tax_id' => $taxId,
        ], $this->ctx['headers'])->assertCreated()->json('data.id');
        $line = fn (int $id, float $price): array => ['product_id' => $id, 'description' => 'x', 'quantity' => 1, 'unit_price' => $price, 'tax_id' => $this->ppn];

        $id = $this->invoice(['is_taxable' => true], [], '2026-05-20');
        $this->patchJson('/api/sales/invoices/'.$id, ['customer_id' => $this->customer, 'invoice_date' => '2026-05-20', 'due_date' => '2026-05-20', 'is_taxable' => true, 'lines' => [
            $line($product('BIASA', null), 100000), $line($product('MEWAH', (int) Tax::query()->where('name', 'PPN Barang Mewah')->value('id')), 100000), $line($this->lpg(), 14000),
        ]], $this->ctx['headers'])->assertOk();

        $invoice = SalesInvoice::query()->with('lines')->findOrFail($id);
        $this->assertEquals([11.0, 12.0, 1.1], $invoice->lines->map(fn ($l) => (float) $l->tax_rate)->all());
        // 11.000 + 12.000 + 1,1/101,1 dari (14.000 - 12.750); PPN LPG sudah di dalam harganya.
        $this->assertEquals([23013.6, 237000.0], [(float) $invoice->tax_total, (float) $invoice->grand_total]);
    }

    private function lpg(): int
    {
        return (int) $this->postJson('/api/master-data/products', [
            'product_name' => 'LPG 3 kg', 'product_code' => 'LPG3', 'product_type' => 'non_inventory',
            'tax_id' => Tax::query()->where('method', Tax::METHOD_MARGIN)->value('id'),
            'reference_prices' => [['price' => 12750, 'effective_from' => '2026-01-01'], ['price' => 14000, 'effective_from' => '2026-06-01']],
        ], $this->ctx['headers'])->assertCreated()->json('data.id');
    }

    private function invoice(array $header, array $line, string $date): int
    {
        return (int) $this->postJson('/api/sales/invoices', $this->payload($header, $line, $date), $this->ctx['headers'])->assertCreated()->json('data.id');
    }

    private function payload(array $header, array $line, string $date): array
    {
        return array_merge(['customer_id' => $this->customer, 'invoice_date' => $date, 'due_date' => $date], $header, [
            'lines' => [array_merge(['description' => 'Jasa', 'quantity' => 2, 'unit_price' => 100], $line)],
        ]);
    }
}
