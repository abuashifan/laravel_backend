<?php

namespace Tests\Feature\Tax;

use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\Contact;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Tax\Models\TaxProfile;
use App\Modules\Tax\Models\TaxRule;
use App\Modules\Tax\Models\TaxWithholding;
use App\Shared\Models\Company;
use App\Shared\Models\CompanyAccountingSetting;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Sales\SalesTestCase;

/** Modul Pajak, Fase 3: pemotongan PPh di Kas Keluar dan Penerimaan Penjualan, dengan contoh di rencana. */
class WithholdingTest extends SalesTestCase
{
    /** @var array<string,string> */
    private array $headers;

    /** @var array<string,int> */
    private array $accounts = [];

    private int $vendor;

    private int $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-10 10:00:00');
        $context = $this->setUpTenant();
        $this->headers = $context['headers'];
        Company::query()->whereKey($context['company']->id)->update(['tax_number' => '0123456789012345']);
        $this->vendor = $this->createCustomer(['name' => 'CV Servis Jaya', 'contact_type' => 'vendor', 'tax_number' => '3171234567890123', 'tax_id_type' => 'npwp']);
        $this->customer = $this->createCustomer(['name' => 'PT Pembeli']);
        foreach ([
            'cash' => ['1101', 'Kas Toko', 'asset', null],
            'ar' => ['1120', 'Piutang Usaha', 'asset', 'sales.accounts_receivable'],
            'prepaid' => ['1150', 'PPh 23 Dibayar di Muka', 'asset', 'tax.pph23_prepaid'],
            'vat_in' => ['1160', 'PPN Masukan', 'asset', null],
            'pph23' => ['2172', 'Hutang PPh 23', 'liability', 'tax.pph23_payable'],
            'pph42' => ['2173', 'Hutang PPh 4(2)', 'liability', 'tax.pph42_payable'],
            'vat_out' => ['2180', 'PPN Keluaran', 'liability', 'sales.tax_output'],
            'sales' => ['4100', 'Pendapatan Jasa', 'revenue', 'sales.revenue'],
            'discount' => ['4120', 'Diskon Penjualan', 'revenue', 'sales.discount'],
            'expense' => ['6100', 'Beban Jasa', 'expense', null],
            'final' => ['8300', 'Beban PPh Final', 'expense', 'tax.pph_final_expense'],
        ] as $key => [$code, $name, $type, $mapping]) {
            $account = ChartOfAccount::query()->create([
                'account_code' => $code, 'account_name' => $name, 'account_type' => $type, 'is_cash_bank' => $key === 'cash',
                'normal_balance' => in_array($type, ['asset', 'expense'], true) ? 'debit' : 'credit', 'is_active' => true,
            ]);
            $this->accounts[$key] = (int) $account->id;
            if ($mapping) {
                AccountMapping::query()->create(['mapping_key' => $mapping, 'module' => explode('.', $mapping)[0], 'account_id' => $account->id, 'is_required' => false, 'is_active' => true]);
            }
        }
    }

    /** Contoh A: jasa 10 juta, PPN 1,1 juta. Dengan NPWP dipotong 200 ribu, tanpa NPWP 400 ribu. */
    public function test_cash_payment_withholds_pph_23_and_records_the_slip(): void
    {
        $id = $this->payment(10_900_000)->assertCreated()->json('data.id');
        $this->assertDatabaseCount('tax_withholdings', 0, 'tenant');
        $this->patchJson("/api/cash-bank/cash-payments/{$id}/post", [], $this->headers)->assertOk();

        $this->assertEquals(['expense' => 10_000_000, 'vat_in' => 1_100_000, 'pph23' => -200_000, 'cash' => -10_900_000], $this->journal('cash_payment', $id));
        $slip = TaxWithholding::query()->sole();
        $this->assertEquals(['made', 'pph_23', 10_000_000, 2, 200_000, '2026-12', 'CV Servis Jaya', '3171234567890123'],
            [$slip->direction, $slip->tax_type, $slip->base_amount, $slip->rate, $slip->tax_amount, $slip->period, $slip->contact_name, $slip->contact_tax_number]);

        // Arus kas metode langsung hanya memuat uang yang benar-benar keluar.
        $flow = $this->getJson('/api/reports/cash-flow-direct?start_date=2026-12-01&end_date=2026-12-31', $this->headers)->assertOk()->json('data');
        $this->assertStringContainsString('10900000', json_encode($flow));

        Contact::query()->whereKey($this->vendor)->update(['tax_number' => null]);
        $this->payment(10_900_000)->assertStatus(422)->assertJsonPath('code', 'AMOUNT_MISMATCH');
        $other = $this->payment(10_700_000)->assertCreated()->json('data.id');
        $this->patchJson("/api/cash-bank/cash-payments/{$other}/post", [], $this->headers)->assertOk();
        $this->assertEquals(-400_000, $this->journal('cash_payment', $other)['pph23']);
    }

    public function test_auto_posted_cash_payment_records_the_slip_once(): void
    {
        CompanyAccountingSetting::query()->update(['transaction_workflow_mode' => 'simple_auto_post', 'auto_post_transactions' => true, 'approval_enabled' => false]);

        $id = $this->payment(10_900_000)->assertCreated()->assertJsonPath('data.status', 'posted')->json('data.id');
        $this->patchJson("/api/cash-bank/cash-payments/{$id}/post", [], $this->headers)->assertOk();

        $this->assertSame(1, TaxWithholding::query()->count());
        $this->assertEquals(-200_000, $this->journal('cash_payment', $id)['pph23']);
    }

    public function test_rate_follows_the_date_and_final_tax_does_not_double_without_npwp(): void
    {
        TaxRule::query()->create(['code' => 'pph_23.service', 'category' => 'pph_23', 'name' => 'Jasa', 'value' => 3, 'unit' => 'percent', 'effective_from' => '2026-12-05', 'source' => 'Uji']);
        $this->payment(10_900_000, ['payment_date' => '2026-12-04'])->assertCreated();
        $this->payment(10_800_000, ['payment_date' => '2026-12-05'])->assertCreated();

        Contact::query()->whereKey($this->vendor)->update(['tax_number' => null]);
        $id = $this->payment(9_000_000, ['lines' => [['account_id' => $this->accounts['expense'], 'amount' => 10_000_000, 'withholding_code' => 'pph_4_2.land_building_rent']]])->assertCreated()->json('data.id');
        $this->patchJson("/api/cash-bank/cash-payments/{$id}/post", [], $this->headers)->assertOk();
        $this->assertEquals(-1_000_000, $this->journal('cash_payment', $id)['pph42']);

        $options = collect($this->getJson('/api/tax/withholding-options?date=2026-12-10', $this->headers)->assertOk()->json('data.options'))->keyBy('code');
        $this->assertEquals([3, 6], [$options['pph_23.service']['rate'], $options['pph_23.service']['rate_without_tax_number']]);
        $this->assertEquals([10, 10], [$options['pph_4_2.land_building_rent']['rate'], $options['pph_4_2.land_building_rent']['rate_without_tax_number']]);
        $this->assertFalse($options->has('pph_23.no_npwp_factor'));
    }

    public function test_smaller_base_and_missing_data_are_explained(): void
    {
        $line = ['account_id' => $this->accounts['expense'], 'amount' => 10_000_000, 'withholding_code' => 'pph_23.service'];
        // Upah dan barang dipisah di kuitansi, jadi dasarnya hanya jasanya: 3.000.050 x 2% = 60.001.
        $this->payment(9_939_999, ['lines' => [$line + ['withholding_base' => 3_000_050]]])->assertCreated();
        $this->payment(9_800_000, ['lines' => [$line + ['withholding_base' => 11_000_000]]])->assertStatus(422)->assertJsonPath('code', 'WITHHOLDING_BASE_TOO_LARGE');
        $this->payment(9_800_000, ['lines' => [$line], 'contact_id' => null])->assertStatus(422)->assertJsonPath('code', 'WITHHOLDING_CONTACT_REQUIRED');
        $this->payment(9_800_000, ['lines' => [['withholding_code' => 'pph_23.no_npwp_factor'] + $line]])->assertStatus(422)->assertJsonPath('code', 'WITHHOLDING_CODE_INVALID');

        // NPWP dihapus setelah draf disimpan: tarifnya berubah, jadi posting ditolak sampai draf disimpan ulang.
        $id = $this->payment(9_800_000, ['lines' => [$line]])->assertCreated()->json('data.id');
        Contact::query()->whereKey($this->vendor)->update(['tax_number' => null]);
        $this->patchJson("/api/cash-bank/cash-payments/{$id}/post", [], $this->headers)->assertStatus(409)->assertJsonPath('code', 'WITHHOLDING_CHANGED');
        $this->patchJson("/api/cash-bank/cash-payments/{$id}", $this->paymentPayload(9_600_000, ['lines' => [$line]]), $this->headers)->assertOk();
        $this->patchJson("/api/cash-bank/cash-payments/{$id}/post", [], $this->headers)->assertOk();
    }

    public function test_void_is_refused_once_the_slip_has_an_official_number(): void
    {
        $id = $this->payment(10_900_000)->json('data.id');
        $this->patchJson("/api/cash-bank/cash-payments/{$id}/post", [], $this->headers)->assertOk();
        $slip = TaxWithholding::query()->sole()->id;
        $this->putJson("/api/tax/withholdings/{$slip}/proof", ['proof_number' => '2600ABC12', 'proof_date' => '2026-12-10'], $this->headers)->assertOk()
            ->assertJsonPath('data.made.0.proof_number', '2600ABC12');

        $void = fn () => $this->patchJson("/api/cash-bank/cash-payments/{$id}/void", ['reason' => 'Salah'], $this->headers);
        $void()->assertStatus(409)->assertJsonPath('code', 'WITHHOLDING_PROOF_ISSUED');
        $this->assertNotEmpty($this->journal('cash_payment', $id));

        $this->putJson("/api/tax/withholdings/{$slip}/proof", ['proof_number' => null, 'proof_date' => null], $this->headers)->assertOk();
        $void()->assertOk();
        $this->assertSame('void', TaxWithholding::query()->sole()->status);
        $this->getJson('/api/tax/withholdings/2026', $this->headers)->assertOk()->assertJsonCount(0, 'data.made')->assertJsonCount(0, 'data.obligations');
    }

    public function test_monthly_deposit_clears_the_payable(): void
    {
        $id = $this->payment(10_900_000)->json('data.id');
        $this->patchJson("/api/cash-bank/cash-payments/{$id}/post", [], $this->headers)->assertOk();
        $this->getJson('/api/tax/withholdings/2026', $this->headers)->assertOk()
            ->assertJsonPath('data.obligations.0.due_date', '2027-01-15')->assertJsonPath('data.obligations.0.remaining', 200_000);

        $pay = fn (int $amount, string $type = 'pph_23') => $this->postJson("/api/tax/withholdings/2026-12/{$type}/payments",
            ['payment_date' => '2026-12-10', 'amount' => $amount, 'cash_bank_account_id' => $this->accounts['cash'], 'ntpn' => 'ABCDEF0123456789'], $this->headers);
        $pay(1, 'pph_4_2')->assertStatus(422)->assertJsonPath('code', 'TAX_NOTHING_DUE');
        $pay(200_001)->assertStatus(422)->assertJsonPath('code', 'TAX_PAYMENT_TOO_LARGE');
        $payment = $pay(200_000)->assertOk()->assertJsonPath('data.obligations.0.remaining', 0)->json('data.obligations.0.payments.0.id');
        $this->assertEquals(['pph23' => 200_000, 'cash' => -200_000], $this->journal('tax_payment', $payment));

        // Dokumennya batal setelah disetor: setorannya tetap terlihat sebagai kelebihan, tidak hilang.
        $this->patchJson("/api/cash-bank/cash-payments/{$id}/void", ['reason' => 'Salah'], $this->headers)->assertOk();
        $this->getJson('/api/tax/withholdings/2026', $this->headers)->assertOk()->assertJsonPath('data.obligations.0.overpaid', 200_000);
        $this->postJson("/api/tax/withholdings/payments/{$payment}/void", ['reason' => 'Salah'], $this->headers)->assertOk()->assertJsonCount(0, 'data.obligations');
    }

    /** Contoh B: faktur 10 juta, pelanggan membayar 9,8 juta. Fakturnya lunas dan PPh-nya bukan diskon. */
    public function test_receipt_with_tax_withheld_settles_the_invoice(): void
    {
        $invoice = $this->invoice(10_000_000);
        $receipt = $this->receipt([[$invoice, 9_800_000, 'pph_23.service', 200_000]]);

        $this->assertEquals(['cash' => 9_800_000, 'ar' => -10_000_000, 'prepaid' => 200_000], $this->journal('sales_receipt', $receipt));
        $this->assertEquals(['paid', 0, 9_800_000, 200_000, 0], $this->balances($invoice));

        $row = $this->getJson('/api/sales/ar/settlement-summary?start_date=2026-12-01&end_date=2026-12-31', $this->headers)->assertOk()->json('data');
        $this->assertEquals([200_000, 0, 0], [$row['totals']['withheld'], $row['totals']['settlement_discount'], $row['totals']['outstanding']]);

        $bridge = $this->getJson('/api/reports/accrual-cash-bridge?start_date=2026-12-01&end_date=2026-12-31', $this->headers)->assertOk()->json('data');
        $lines = collect($bridge['lines'])->keyBy('key');
        $this->assertEquals([-200_000, 0, 9_800_000], [$lines['withheld_tax']['amount'], $lines['settlement_discount']['amount'], $lines['cash_from_invoices']['amount']]);
        $this->assertTrue((bool) $bridge['check']['balanced']);

        $slip = $this->getJson('/api/tax/withholdings/2026', $this->headers)->assertOk()->assertJsonCount(0, 'data.obligations')->json('data.received.0');
        $this->assertEquals([10_000_000, 200_000, null], [$slip['base_amount'], $slip['tax_amount'], $slip['proof_number']]);

        $this->patchJson("/api/sales/receipts/{$receipt}/void", ['reason' => 'Salah'], $this->headers)->assertOk();
        $this->assertEquals(['posted', 10_000_000, 0, 0, 0], $this->balances($invoice));
        $this->assertSame('void', TaxWithholding::query()->sole()->status);
    }

    public function test_partial_receipt_over_several_invoices(): void
    {
        [$first, $second] = [$this->invoice(10_000_000), $this->invoice(5_000_000)];
        $this->receipt([[$first, 4_900_000, 'pph_23.service', 100_000], [$second, 4_975_000, 'pph_4_2.umkm', 25_000]]);

        $this->assertEquals(['partially_paid', 5_000_000, 4_900_000, 100_000, 0], $this->balances($first));
        $this->assertEquals(['paid', 0, 4_975_000, 25_000, 0], $this->balances($second));
        $this->assertSame(2, TaxWithholding::query()->count());
        $this->receipt([[$first, 4_900_000, 'pph_23.service', 100_001]], 422);
        $this->receipt([[$first, 4_900_000, 'pph_23.service', 100_000]]);
        $this->assertEquals(['paid', 0, 9_800_000, 200_000, 0], $this->balances($first));

        // Saldo per tanggal lampau dihitung mundur termasuk PPh-nya, dan kartu piutang tertutup.
        $aging = fn (string $date) => $this->getJson("/api/sales/ar/aging?as_of_date={$date}", $this->headers)->assertOk()->json('data.total');
        $this->assertEquals([15_000_000, 0], [$aging('2026-12-09'), $aging('2026-12-10')]);
        $card = $this->getJson("/api/sales/ar/customers/{$this->customer}/ledger", $this->headers)->assertOk()->json('data');
        $this->assertEquals(0, end($card['movements'])['balance'] ?? null);
    }

    /** PPh yang dipotong sudah di kas negara, jadi retur penuh hanya mengembalikan uang yang diterima. */
    public function test_return_does_not_refund_the_withheld_tax(): void
    {
        AccountMapping::query()->create(['mapping_key' => 'sales.return', 'module' => 'sales', 'account_id' => $this->accounts['sales'], 'is_required' => false, 'is_active' => true]);
        $invoice = $this->invoice(10_000_000);
        $this->receipt([[$invoice, 9_800_000, 'pph_23.service', 200_000]]);
        $line = SalesInvoice::query()->with('lines')->findOrFail($invoice)->lines[0]->id;
        $return = $this->postJson("/api/sales/returns/from-invoice/{$invoice}", ['return_date' => '2026-12-10', 'lines' => [['sales_invoice_line_id' => $line, 'quantity' => 1]]], $this->headers)->assertCreated()->json('data');
        if ($return['status'] !== 'posted') {
            $this->patchJson("/api/sales/returns/{$return['id']}/post", [], $this->headers)->assertOk();
        }
        $this->assertEquals(9_800_000, $this->getJson("/api/sales/returns/{$return['id']}", $this->headers)->assertOk()->json('data.refundable_amount'));
    }

    /** PPN diterima penuh, jadi potongan PPh mengurangi pendapatan basis kas, bukan PPN-nya. */
    public function test_cash_basis_income_keeps_the_vat_whole(): void
    {
        $invoice = $this->invoice(10_000_000, 11);
        $this->receipt([[$invoice, 10_900_000, 'pph_23.service', 200_000]]);
        $rows = collect($this->getJson('/api/reports/cash-basis-income?start_date=2026-12-01&end_date=2026-12-31', $this->headers)->assertOk()->json('data.rows'))->keyBy('key');
        $this->assertEqualsWithDelta(1_100_000, $rows['receipt_tax']['total'], 0.01);
        $this->assertEqualsWithDelta(9_800_000, $rows['receipt_current']['total'], 0.01);
    }

    /** Potongan 0,5% dari pelanggan otomatis mengurangi setoran PPh final UMKM bulan itu. */
    public function test_final_tax_withheld_by_customers_reduces_the_umkm_deposit(): void
    {
        TaxProfile::query()->create(['entity_type' => 'sole_company', 'income_tax_scheme' => 'final', 'final_started_year' => 2025]);
        $this->receipt([[$this->invoice(10_000_000), 9_950_000, 'pph_4_2.umkm', 50_000]]);
        $this->invoice(4_000_000);
        $this->getJson('/api/tax/umkm/2026-12', $this->headers)->assertOk()
            ->assertJsonPath('data.tax', 70_000)->assertJsonPath('data.withheld_recorded', 50_000)->assertJsonPath('data.due', 20_000);
    }

    public function test_edited_receipt_keeps_the_proof_number_and_input_is_checked(): void
    {
        $this->patchJson('/api/settings/company/accounting', ['transaction_edit_mode' => 'open'], $this->headers)->assertOk();
        $invoice = $this->invoice(10_000_000);
        $receipt = $this->receipt([[$invoice, 9_800_000, 'pph_23.service', 200_000]]);
        $slip = TaxWithholding::query()->sole();
        $this->putJson("/api/tax/withholdings/{$slip->id}/proof", ['proof_number' => 'BP-9', 'proof_date' => '2026-12-12'], $this->headers)->assertOk();
        $this->patchJson("/api/sales/receipts/{$receipt}", ['notes' => 'Diedit'] + $this->receiptPayload([[$invoice, 9_800_000, 'pph_23.service', 200_000]]), $this->headers)->assertOk();
        $this->assertSame('BP-9', TaxWithholding::query()->where('status', 'posted')->sole()->proof_number);
        $this->assertEquals(['paid', 0, 9_800_000, 200_000, 0], $this->balances($invoice));

        $this->postJson('/api/sales/receipts', $this->receiptPayload([[$invoice, 1, null, 5]]), $this->headers)->assertStatus(422);
    }

    private function payment(int $amount, array $overrides = []): TestResponse
    {
        return $this->postJson('/api/cash-bank/cash-payments', $this->paymentPayload($amount, $overrides), $this->headers);
    }

    private function paymentPayload(int $amount, array $overrides = []): array
    {
        return array_merge([
            'payment_date' => '2026-12-10', 'cash_bank_account_id' => $this->accounts['cash'], 'contact_id' => $this->vendor, 'amount' => $amount,
            'lines' => [
                ['account_id' => $this->accounts['expense'], 'amount' => 10_000_000, 'description' => 'Servis mesin', 'withholding_code' => 'pph_23.service'],
                ['account_id' => $this->accounts['vat_in'], 'amount' => 1_100_000, 'description' => 'PPN'],
            ],
        ], $overrides);
    }

    private function invoice(int $amount, float $taxRate = 0): int
    {
        $id = $this->postJson('/api/sales/invoices', [
            'customer_id' => $this->customer, 'invoice_date' => '2026-12-05', 'is_taxable' => $taxRate > 0,
            'lines' => [['description' => 'Jasa', 'quantity' => 1, 'unit_price' => $amount, 'tax_rate' => $taxRate]],
        ], $this->headers)->assertCreated()->json('data.id');
        if (SalesInvoice::query()->findOrFail($id)->status === 'draft') {
            $this->patchJson("/api/sales/invoices/{$id}/post", [], $this->headers)->assertOk();
        }

        return $id;
    }

    /** @param  list<array{int,int,?string,int}>  $rows */
    private function receiptPayload(array $rows): array
    {
        return [
            'customer_id' => $this->customer, 'receipt_date' => '2026-12-10', 'cash_bank_account_id' => $this->accounts['cash'], 'amount' => array_sum(array_column($rows, 1)),
            'lines' => array_map(fn (array $row): array => ['sales_invoice_id' => $row[0], 'amount' => $row[1], 'withholding_code' => $row[2], 'withholding_amount' => $row[3]], $rows),
        ];
    }

    /** @param  list<array{int,int,?string,int}>  $rows */
    private function receipt(array $rows, int $status = 200): int
    {
        $receipt = $this->postJson('/api/sales/receipts', $this->receiptPayload($rows), $this->headers)->assertCreated()->json('data');
        if ($receipt['status'] === 'draft') {
            $this->patchJson("/api/sales/receipts/{$receipt['id']}/post", [], $this->headers)->assertStatus($status);
        }

        return $receipt['id'];
    }

    /** @return list<mixed> status, sisa, dibayar, PPh dipotong, potongan */
    private function balances(int $invoice): array
    {
        $row = SalesInvoice::query()->findOrFail($invoice);

        return [$row->status, (float) $row->balance_due, (float) $row->paid_amount, (float) $row->withheld_amount, (float) $row->settlement_discount_amount];
    }

    /** @return array<string,float> debit dikurangi kredit per akun */
    private function journal(string $source, int $id): array
    {
        $names = array_flip($this->accounts);

        return JournalEntry::query()->with('lines')->where('source_type', $source)->where('source_id', $id)->where('status', 'posted')->get()
            ->flatMap->lines->groupBy(fn ($line): string => $names[$line->account_id])->map(fn ($lines): float => (float) $lines->sum(fn ($line): float => $line->debit - $line->credit))->all();
    }
}
