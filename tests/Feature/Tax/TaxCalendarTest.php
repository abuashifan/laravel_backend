<?php

namespace Tests\Feature\Tax;

use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\Contact;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Tax\Models\TaxProfile;
use App\Modules\Tax\Services\TaxRuleCatalog;
use App\Shared\Models\Company;
use App\Shared\Models\CompanyModuleSetting;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Sales\SalesTestCase;

/** Modul Pajak, Fase 4: tenggat, pengingat, tanda sudah lapor, dan kelengkapan data bukti potong. */
class TaxCalendarTest extends SalesTestCase
{
    /** @var array<string,string> */
    private array $headers;

    /** @var array<string,int> */
    private array $accounts = [];

    private int $companyId;

    private int $vendor;

    private int $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-20 10:00:00');
        $context = $this->setUpTenant();
        $this->headers = $context['headers'];
        $this->companyId = (int) $context['company']->id;
        $this->vendor = $this->createCustomer(['name' => 'CV Servis Jaya', 'contact_type' => 'vendor']);
        $this->customer = $this->createCustomer(['name' => 'PT Pembeli']);
        foreach ([
            'cash' => ['1101', 'Kas Toko', 'asset', null],
            'ar' => ['1120', 'Piutang Usaha', 'asset', 'sales.accounts_receivable'],
            'pph23' => ['2172', 'Hutang PPh 23', 'liability', 'tax.pph23_payable'],
            'final' => ['2174', 'Hutang PPh Final UMKM', 'liability', 'tax.pph_final_payable'],
            'vat_out' => ['2180', 'PPN Keluaran', 'liability', 'sales.tax_output'],
            'sales' => ['4100', 'Pendapatan Jasa', 'revenue', 'sales.revenue'],
            'expense' => ['6100', 'Beban Jasa', 'expense', null],
            'final_expense' => ['8300', 'Beban PPh Final', 'expense', 'tax.pph_final_expense'],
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

    /** PMK 81/2024 Pasal 100 dan 173: Sabtu, Minggu, libur nasional, dan cuti bersama mundur ke hari kerja berikutnya. */
    #[DataProvider('dueDates')]
    public function test_deadlines_move_to_the_next_working_day(string $period, int $day, string $expected): void
    {
        $this->assertSame($expected, app(TaxRuleCatalog::class)->dueDate($period, $day));
    }

    /** @return array<string,array{string,int,string}> */
    public static function dueDates(): array
    {
        return [
            'hari kerja' => ['2026-12', 15, '2027-01-15'],
            'Minggu' => ['2026-10', 15, '2026-11-16'],
            'libur panjang Idulfitri' => ['2026-02', 20, '2026-03-25'],
            'cuti bersama' => ['2027-02', 15, '2027-03-16'],
            'akhir bulan pendek, Minggu' => ['2027-01', 31, '2027-03-01'],
            'akhir bulan 30 hari' => ['2026-08', 31, '2026-09-30'],
        ];
    }

    public function test_withheld_tax_is_deposited_and_then_reported_together(): void
    {
        $this->profile('company', 'general');
        $this->withhold();
        $this->travelTo('2026-12-05 10:00:00');

        $deposit = $this->item('pph_23', '2026-11');
        $this->assertEquals(['pay', 400_000, 400_000, '2026-12-15', false], [$deposit['status'], $deposit['amount'], $deposit['remaining'], $deposit['due_date'], $deposit['is_late']]);
        // 20 Desember 2026 hari Minggu.
        $report = $this->item('spt_unifikasi', '2026-11');
        $this->assertEquals(['report', 400_000, '2026-12-21'], [$report['status'], $report['amount'], $report['due_date']]);
        $this->assertSame(['pph_23'], $this->reminders());

        $this->travelTo('2026-12-16 10:00:00');
        $this->assertTrue($this->item('pph_23', '2026-11')['is_late']);
        $this->assertSame(['pph_23', 'spt_unifikasi'], $this->reminders());

        $this->postJson('/api/tax/withholdings/2026-11/pph_23/payments', ['payment_date' => '2026-12-16', 'amount' => 400_000, 'cash_bank_account_id' => $this->accounts['cash']], $this->headers)->assertOk();
        $this->file('spt_unifikasi', '2026-11', '2026-12-16')->assertOk();
        $calendar = $this->calendar();
        $this->assertSame([['pph_23', '2026-11', 400_000]], array_map(fn (array $row): array => [$row['tax_type'], $row['period'], (int) $row['amount']], $calendar['payments']));
        $this->assertSame('done', $this->item('pph_23', '2026-11')['status']);
        $this->assertSame([], $this->reminders());
    }

    public function test_a_change_after_reporting_is_shown_and_the_mark_can_be_removed(): void
    {
        $this->profile('company', 'general');
        $payment = $this->withhold();
        $this->travelTo('2026-12-16 10:00:00');
        $this->file('spt_unifikasi', '2026-11', '2026-12-16')->assertOk();
        // Mengubah nomornya saja tidak mengubah angka yang sudah dilaporkan.
        $this->patchJson("/api/cash-bank/cash-payments/{$payment}/void", ['reason' => 'Salah'], $this->headers)->assertOk();
        $this->file('spt_unifikasi', '2026-11', '2026-12-16', 'BPE-1')->assertOk();

        $item = $this->item('spt_unifikasi', '2026-11');
        $this->assertEquals([0, -400_000, 400_000, 'BPE-1'], [$item['amount'], $item['difference'], $item['filing']['amount'], $item['filing']['receipt_number']]);

        $this->deleteJson('/api/tax/calendar/filings/spt_unifikasi/2026-11', [], $this->headers)->assertOk();
        $this->assertNull($this->item('spt_unifikasi', '2026-11'));
    }

    public function test_vat_is_reported_every_month_while_registered(): void
    {
        $this->profile('company', 'general');
        $this->invoice('2026-09-10', 1_000_000, 11);
        $this->assertNull($this->item('ppn', '2026-09'));

        CompanyModuleSetting::query()->updateOrCreate(['company_id' => $this->companyId], ['tax_enabled' => true]);
        $this->travelTo('2026-12-05 10:00:00');
        // September sebelum Profil Pajak dibuat: tampil, tetapi tidak disebut terlambat karena Finlite tidak tahu.
        $september = $this->item('ppn', '2026-09');
        $this->assertEquals([110_000, false, false, 'report'], [$september['amount'], $september['is_tracked'], $september['is_late'], $september['status']]);
        // Bulan tanpa transaksi tetap wajib dilaporkan.
        $october = $this->item('ppn', '2026-10');
        $this->assertEquals([0, '2026-11-30', true, true], [$october['amount'], $october['due_date'], $october['is_tracked'], $october['is_late']]);
        $this->assertSame('running', $this->item('ppn', '2026-12')['status']);
        $this->assertSame(['ppn'], $this->reminders());
    }

    public function test_final_tax_follows_its_month_and_has_no_separate_report(): void
    {
        $this->profile('sole_company', 'final');
        $this->invoice('2026-11-10', 10_000_000);
        $this->travelTo('2026-12-05 10:00:00');
        $this->assertEquals(['calculate', 50_000], [$this->item('pph_final_umkm', '2026-11')['status'], $this->item('pph_final_umkm', '2026-11')['amount']]);

        $this->postJson('/api/tax/umkm/2026-11/post', [], $this->headers)->assertOk();
        $this->assertEquals(['pay', 50_000], [$this->item('pph_final_umkm', '2026-11')['status'], $this->item('pph_final_umkm', '2026-11')['remaining']]);
        $this->postJson('/api/tax/umkm/2026-11/payments', ['payment_date' => '2026-12-05', 'amount' => 50_000, 'cash_bank_account_id' => $this->accounts['cash']], $this->headers)->assertOk();
        $this->assertSame('done', $this->item('pph_final_umkm', '2026-11')['status']);
        $this->assertNull($this->item('spt_unifikasi', '2026-11'));

        $this->invoice('2026-11-25', 2_000_000);
        $this->assertEquals(10_000, $this->item('pph_final_umkm', '2026-11')['difference']);
    }

    public function test_annual_return_follows_the_type_of_business(): void
    {
        $this->invoice('2026-11-10', 1_000_000);
        $this->assertNull($this->item('spt_tahunan', '2026'));
        $this->profile('individual', 'final');
        $this->assertEquals(['running', '2027-03-31', null], [$this->item('spt_tahunan', '2026')['status'], $this->item('spt_tahunan', '2026')['due_date'], $this->item('spt_tahunan', '2026')['amount']]);
        TaxProfile::query()->update(['entity_type' => 'company']);
        $this->assertSame('2027-04-30', $this->item('spt_tahunan', '2026')['due_date']);

        $this->travelTo('2027-04-20 10:00:00');
        $this->assertContains('spt_tahunan', $this->reminders());
        $this->file('spt_tahunan', '2026', '2027-04-20')->assertOk();
        $this->assertNotContains('spt_tahunan', $this->reminders());
    }

    public function test_refuses_marks_that_cannot_be_true(): void
    {
        $this->profile('company', 'general');
        $this->withhold();
        $this->file('spt_unifikasi', '2026-11', '2026-11-20')->assertStatus(422)->assertJsonPath('code', 'TAX_PERIOD_NOT_FINISHED');
        $this->file('spt_unifikasi', '2026-10', '2026-11-20')->assertStatus(422)->assertJsonPath('code', 'TAX_NOTHING_TO_FILE');
        $this->file('spt_unifikasi', '2026-11', '2026-12-20')->assertStatus(422);
        $this->deleteJson('/api/tax/calendar/filings/ppn/2026-11', [], $this->headers)->assertNotFound();
    }

    public function test_requires_permission(): void
    {
        $headers = $this->setUpTenant('sales')['headers'];

        $this->getJson('/api/tax/calendar/2026', $headers)->assertForbidden();
        $this->getJson('/api/tax/calendar/reminders', $headers)->assertForbidden();
        $this->putJson('/api/tax/calendar/filings/ppn/2026-10', [], $headers)->assertForbidden();
        $this->deleteJson('/api/tax/calendar/filings/ppn/2026-10', [], $headers)->assertForbidden();
    }

    /** Data yang diminta PER-11/PJ/2025 Pasal 18 di setiap bukti potong. */
    public function test_slips_list_what_is_still_missing(): void
    {
        $this->profile('company', 'general');
        Company::query()->whereKey($this->companyId)->update(['tax_number' => '01.234.567.8-901.234']);
        $this->withhold();
        $year = $this->getJson('/api/tax/withholdings/2026', $this->headers)->assertOk()->json('data');
        $this->assertCount(3, $year['company_issues']);
        $this->assertStringContainsString('15 angka', $year['company_issues'][0]);
        $this->assertSame(['NPWP atau NIK penerima belum diisi. Isi di data kontaknya.'], $year['made'][0]['issues']);

        Contact::query()->whereKey($this->vendor)->update(['tax_number' => '0123456789012345']);
        Company::query()->whereKey($this->companyId)->update(['tax_number' => '0123456789012345']);
        TaxProfile::query()->update(['nitku' => '0123456789012345000000', 'signer_name' => 'Budi']);
        $year = $this->getJson('/api/tax/withholdings/2026', $this->headers)->assertOk()->json('data');
        $this->assertSame([], $year['company_issues']);
        $this->assertStringContainsString('tarif tanpa NPWP', $year['made'][0]['issues'][0]);

        $this->putJson("/api/tax/withholdings/{$year['made'][0]['id']}/proof", ['proof_number' => 'BP-1', 'proof_date' => '2026-11-20'], $this->headers)->assertOk()->assertJsonPath('data.made.0.issues', []);
    }

    private function profile(string $entity, string $scheme): void
    {
        TaxProfile::query()->create(['entity_type' => $entity, 'income_tax_scheme' => $scheme, 'registered_year' => 2025]);
    }

    /** Jasa 10 juta dari penerima tanpa NPWP: PPh 23 4%. */
    private function withhold(): int
    {
        $id = $this->postJson('/api/cash-bank/cash-payments', [
            'payment_date' => '2026-11-20', 'cash_bank_account_id' => $this->accounts['cash'], 'contact_id' => $this->vendor, 'amount' => 9_600_000,
            'lines' => [['account_id' => $this->accounts['expense'], 'amount' => 10_000_000, 'description' => 'Servis', 'withholding_code' => 'pph_23.service']],
        ], $this->headers)->assertCreated()->json('data.id');
        $this->patchJson("/api/cash-bank/cash-payments/{$id}/post", [], $this->headers)->assertOk();

        return $id;
    }

    private function invoice(string $date, int $amount, float $rate = 0): void
    {
        $id = $this->postJson('/api/sales/invoices', [
            'customer_id' => $this->customer, 'invoice_date' => $date, 'is_taxable' => $rate > 0,
            'lines' => [['description' => 'Jasa', 'quantity' => 1, 'unit_price' => $amount, 'tax_rate' => $rate]],
        ], $this->headers)->assertCreated()->json('data.id');
        if (SalesInvoice::query()->findOrFail($id)->status === 'draft') {
            $this->patchJson("/api/sales/invoices/{$id}/post", [], $this->headers)->assertOk();
        }
    }

    private function file(string $kind, string $period, string $date, ?string $number = null)
    {
        return $this->putJson("/api/tax/calendar/filings/{$kind}/{$period}", ['filed_on' => $date, 'receipt_number' => $number, 'note' => null], $this->headers);
    }

    private function calendar(int $year = 2026): array
    {
        return $this->getJson("/api/tax/calendar/{$year}", $this->headers)->assertOk()->json('data');
    }

    private function item(string $type, string $period): ?array
    {
        return collect($this->calendar()['items'])->first(fn (array $item): bool => $item['type'] === $type && $item['period'] === $period);
    }

    /** @return list<string> */
    private function reminders(): array
    {
        return array_column($this->getJson('/api/tax/calendar/reminders', $this->headers)->assertOk()->json('data'), 'type');
    }
}
