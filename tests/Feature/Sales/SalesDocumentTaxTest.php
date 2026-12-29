<?php

namespace Tests\Feature\Sales;

use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Settings\Models\Tax;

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
