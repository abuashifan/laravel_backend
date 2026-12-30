<?php

namespace Tests\Feature\Tax;

use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Tax\Models\TaxProfile;
use App\Modules\Tax\Services\UmkmTaxCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Sales\SalesTestCase;

/** Modul Pajak, Fase 2: PPh final UMKM 0,5%, dengan contoh hitungan dari naskah peraturan. */
class UmkmTaxTest extends SalesTestCase
{
    /** @var array<string,string> */
    private array $headers;

    /** @var array<string,int> */
    private array $accounts = [];

    private int $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-10 10:00:00');
        $this->headers = $this->setUpTenant()['headers'];
        $this->customer = $this->createCustomer(['name' => 'Bu Sari']);
        foreach ([
            'cash' => ['1101', 'Kas Toko', 'asset', null],
            'ar' => ['1120', 'Piutang Usaha', 'asset', 'sales.accounts_receivable'],
            'sales' => ['4100', 'Pendapatan Penjualan', 'revenue', 'sales.revenue'],
            'returns' => ['4110', 'Retur Penjualan', 'revenue', 'sales.return'],
            'discount' => ['4120', 'Diskon Penjualan', 'revenue', 'sales.discount'],
            'interest' => ['7100', 'Pendapatan Bunga Bank', 'revenue', null],
            'payable' => ['2174', 'Hutang PPh Final UMKM', 'liability', 'tax.pph_final_payable'],
            'expense' => ['8300', 'Beban PPh Final', 'expense', 'tax.pph_final_expense'],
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
        $this->profile('individual');
    }

    /**
     * PP 55/2022 penjelasan Pasal 60 dan PMK 164/2023 Lampiran B contoh 2 (Tuan R) dan contoh 4 (Nyonya L).
     *
     * @param  list<int>  $turnover  juta rupiah per bulan
     * @param  list<int>  $tax  ribu rupiah per bulan
     */
    #[DataProvider('officialExamples')]
    public function test_matches_the_examples_in_the_regulations(array $turnover, array $tax): void
    {
        $months = [];
        foreach ($turnover as $i => $amount) {
            $months[sprintf('2026-%02d', $i + 1)] = ['turnover' => $amount * 1_000_000.0, 'withheld_tax' => 0.0];
        }
        $result = app(UmkmTaxCalculator::class)->year($months, 'individual');

        $this->assertEquals(array_map(fn (int $value): int => $value * 1000, $tax), array_column($result, 'tax'));
        $this->assertEquals(500_000_000, array_sum(array_column($result, 'free_used')));
    }

    /** @return array<string,array{list<int>,list<int>}> */
    public static function officialExamples(): array
    {
        return [
            'Tuan R' => [[70, 130, 80, 120, 100, 120, 80, 80, 60, 140, 100, 120], [0, 0, 0, 0, 0, 600, 400, 400, 300, 700, 500, 600]],
            'Nyonya L' => [[50, 50, 20, 80, 100, 60, 100, 40, 50, 50, 50, 100], [0, 0, 0, 0, 0, 0, 0, 0, 250, 250, 250, 500]],
        ];
    }

    /** Contoh di rencana Fase 2, dan contoh 1 PMK 164/2023: sebagian sudah dipotong pembeli. */
    public function test_free_part_ends_in_the_middle_of_a_month(): void
    {
        $this->revenue('2026-03-10', 480_000_000);
        $this->revenue('2026-09-10', 60_000_000);

        $september = $this->month('2026-09');
        $this->assertEquals([540_000_000, 20_000_000, 40_000_000, 200_000], [$september['cumulative'], $september['free_used'], $september['taxable'], $september['due']]);
        $this->assertSame(['ready', '2026-10-15'], [$september['status'], $september['due_date']]);
        $this->assertSame('nil', $this->month('2026-03')['status']);

        $this->profile('sole_company');
        $this->assertEquals([60_000_000, 300_000, null], [$this->month('2026-09')['taxable'], $this->month('2026-09')['due'], $this->month('2026-09')['free_limit']]);

        $this->revenue('2026-10-10', 140_000_000);
        $this->putJson('/api/tax/umkm/2026-10', ['outside_turnover' => 0, 'excluded_turnover' => 0, 'withheld_tax' => 300_000], $this->headers)->assertOk()
            ->assertJsonPath('data.tax', 700_000)->assertJsonPath('data.due', 400_000);
    }

    public function test_turnover_is_before_discounts_and_leaves_out_other_income(): void
    {
        $this->profile('sole_company');
        $invoice = $this->invoice('2026-05-20', [['description' => 'Barang', 'quantity' => 10, 'unit_price' => 1_000_000, 'discount_type' => 'percent', 'discount_value' => 10]]);
        $line = SalesInvoice::query()->with('lines')->findOrFail($invoice)->lines[0]->id;
        $return = $this->postJson("/api/sales/returns/from-invoice/{$invoice}", ['return_date' => '2026-05-25', 'lines' => [['sales_invoice_line_id' => $line, 'quantity' => 2]]], $this->headers)->assertCreated()->json('data');
        if ($return['status'] !== 'posted') {
            $this->patchJson('/api/sales/returns/'.$return['id'].'/post', [], $this->headers)->assertOk();
        }
        $this->revenue('2026-05-31', 50_000, 'interest');
        // Penjualan yang diretur atau dipotong langsung ke akun penjualan tetap dikenali dari jenis jurnalnya.
        $this->journal('2026-05-30', $this->accounts['sales'], $this->accounts['ar'], 300_000, 'sales_return');
        $this->journal('2026-05-30', $this->accounts['sales'], $this->accounts['ar'], 100_000, 'sales_receipt');
        $this->revenue('2026-05-01', 7_000_000, 'sales', 'opening_balance');

        $may = $this->month('2026-05');
        $lines = collect($may['breakdown'])->groupBy('line')->map->sum('amount');
        $this->assertEquals(10_000_000, $may['turnover']);
        $this->assertEquals(50_000, $may['tax']);
        $this->assertEquals([10_000_000, 50_000, 7_000_000, -1_100_000], [$lines['turnover'], $lines['not_turnover'], $lines['opening'], $lines['discounts']]);
        $this->assertLessThan(0, $lines['returns']);

        // Tiap baris bisa ditelusuri ke jurnalnya, dengan jumlah yang sama.
        foreach ($may['breakdown'] as $row) {
            $rows = $this->getJson("/api/tax/umkm/2026-05/transactions?line={$row['line']}&account_id={$row['account_id']}", $this->headers)->assertOk()->json('data');
            $this->assertEquals($row['amount'], array_sum(array_column($rows, 'amount')), $row['line']);
        }

        // Retur dikurangkan hanya bila pengguna memilihnya.
        $this->putJson('/api/tax/umkm/2026', ['previous_year_turnover' => null, 'deduct_returns' => true], $this->headers)->assertOk();
        $this->assertEquals(10_000_000 + $lines['returns'], $this->month('2026-05')['turnover']);

        // Akun bisa dipilih ulang: bunga dijadikan omzet, penjualan sudah kena PPh final lain.
        $this->putJson('/api/tax/umkm/accounts', ['accounts' => [
            ['account_id' => $this->accounts['interest'], 'treatment' => 'turnover'], ['account_id' => $this->accounts['sales'], 'treatment' => 'other_final'],
        ]], $this->headers)->assertOk();
        $this->assertEquals(50_000 + collect($this->month('2026-05')['breakdown'])->where('line', 'returns')->sum('amount'), $this->month('2026-05')['turnover']);
        $this->putJson('/api/tax/umkm/accounts', ['accounts' => [['account_id' => $this->accounts['cash'], 'treatment' => 'turnover']]], $this->headers)->assertStatus(422);
    }

    public function test_post_pay_and_reverse(): void
    {
        $this->profile('sole_company');
        $this->revenue('2026-10-05', 60_000_100);

        $posted = $this->postJson('/api/tax/umkm/2026-10/post', [], $this->headers)->assertOk()->json('data');
        // 0,5% x 60.000.100 = 300.000,5, dibulatkan ke atas (PER-11/PJ/2025 Pasal 129).
        $this->assertEquals([300_001, 'posted', 300_001], [$posted['posted_due'], $posted['status'], $posted['remaining']]);
        $this->assertSame('2026-10-31', JournalEntry::query()->findOrFail($posted['journal_entry_id'])->journal_date->toDateString());
        $this->assertEquals([300_001, -300_001], [$this->balance('expense'), $this->balance('payable')]);
        // Beban pajaknya tidak mengubah omzet.
        $this->assertEquals(60_000_100, $posted['turnover']);

        $this->postJson('/api/tax/umkm/2026-10/post', [], $this->headers)->assertStatus(409);
        $this->assertSame(1, JournalEntry::query()->where('source_type', 'tax_umkm')->count());

        $this->pay('2026-10', 400_000)->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->pay('2026-10', 100_001)->assertOk()->assertJsonPath('data.status', 'partial')->assertJsonPath('data.remaining', 200_000);
        $paid = $this->pay('2026-10', 200_000)->assertOk()->assertJsonPath('data.status', 'paid')->json('data');
        $this->pay('2026-10', 1)->assertStatus(422);
        $this->assertEquals([0, -300_001], [$this->balance('payable'), $this->balance('cash')]);

        $this->postJson('/api/tax/umkm/2026-10/void', ['reason' => 'Salah'], $this->headers)->assertStatus(409);
        foreach ($paid['payments'] as $payment) {
            $this->postJson("/api/tax/umkm/payments/{$payment['id']}/void", ['reason' => 'Salah catat'], $this->headers)->assertOk();
        }
        $this->postJson("/api/tax/umkm/payments/{$paid['payments'][0]['id']}/void", ['reason' => 'Lagi'], $this->headers)->assertStatus(409);
        $this->postJson('/api/tax/umkm/2026-10/void', ['reason' => 'Salah'], $this->headers)->assertOk()->assertJsonPath('data.status', 'ready')->assertJsonPath('data.payments', []);
        $this->assertEquals([0, 0, 0], [$this->balance('payable'), $this->balance('cash'), $this->balance('expense')]);
    }

    public function test_changes_after_posting_show_as_a_difference_until_recalculated(): void
    {
        $this->profile('sole_company');
        $invoice = $this->invoice('2026-10-05', [['description' => 'Barang', 'quantity' => 1, 'unit_price' => 20_000_000]]);
        $this->revenue('2026-10-06', 40_000_000);
        $this->postJson('/api/tax/umkm/2026-10/post', [], $this->headers)->assertOk();
        $this->pay('2026-10', 300_000)->assertOk();

        $this->patchJson("/api/sales/invoices/{$invoice}/void", ['reason' => 'Batal dibeli'], $this->headers)->assertOk();
        $month = $this->month('2026-10');
        $this->assertEquals([300_000, -100_000, 60_000_000, 'paid'], [$month['posted_due'], $month['difference'], $month['posted_calculation']['turnover'], $month['status']]);
        $this->assertEquals(300_000, $this->balance('expense'));

        $month = $this->postJson('/api/tax/umkm/2026-10/recalculate', [], $this->headers)->assertOk()->json('data');
        $this->assertEquals([200_000, 0, 100_000], [$month['posted_due'], $month['difference'], $month['overpaid']]);
        $this->assertEquals([200_000, 100_000], [$this->balance('expense'), $this->balance('payable')]);

        // Faktur mundur tanggal membuat kurang setor.
        $this->revenue('2026-10-20', 40_000_000);
        $this->assertEquals(200_000, $this->month('2026-10')['difference']);
        $month = $this->postJson('/api/tax/umkm/2026-10/recalculate', [], $this->headers)->assertOk()->json('data');
        $this->assertEquals([400_000, 100_000, 'partial'], [$month['posted_due'], $month['remaining'], $month['status']]);
        $this->assertSame(1, JournalEntry::query()->where('source_type', 'tax_umkm')->where('status', 'posted')->count());
    }

    public function test_refuses_what_would_make_the_figure_wrong(): void
    {
        $this->revenue('2026-10-05', 600_000_000);
        $this->revenue('2026-12-01', 100_000_000);

        $this->postJson('/api/tax/umkm/2026-12/post', [], $this->headers)->assertStatus(422)->assertJsonPath('code', 'TAX_PERIOD_NOT_FINISHED');
        $this->postJson('/api/tax/umkm/2026-09/post', [], $this->headers)->assertStatus(422)->assertJsonPath('code', 'TAX_NOTHING_DUE');
        $this->pay('2026-10', 1000)->assertStatus(409);

        $this->profile('individual', 'general');
        $this->getJson('/api/tax/umkm/2026', $this->headers)->assertOk()->assertJsonPath('data.problem', 'general_scheme');
        $this->postJson('/api/tax/umkm/2026-10/post', [], $this->headers)->assertStatus(422)->assertJsonPath('code', 'TAX_PROFILE_NOT_READY');

        $this->profile('individual');
        AccountMapping::query()->where('mapping_key', 'tax.pph_final_expense')->delete();
        $this->postJson('/api/tax/umkm/2026-10/post', [], $this->headers)->assertStatus(422)->assertJsonPath('code', 'TAX_ACCOUNT_MISSING')->assertJsonPath('message', 'Akun "Beban PPh Final" belum dipilih. Pilih dulu di Pengaturan, Pemetaan Akun.');
        $this->assertSame('ready', $this->month('2026-10')['status']);
        $this->getJson('/api/tax/umkm/2026-13', $this->headers)->assertNotFound();
    }

    public function test_requires_permission(): void
    {
        $headers = $this->setUpTenant('sales')['headers'];

        $this->getJson('/api/tax/umkm/2026', $headers)->assertForbidden();
        $this->putJson('/api/tax/umkm/2026', ['previous_year_turnover' => null, 'deduct_returns' => true], $headers)->assertForbidden();
        $this->postJson('/api/tax/umkm/2026-10/post', [], $headers)->assertForbidden();
    }

    public function test_locked_period_is_not_posted(): void
    {
        $this->profile('sole_company');
        $this->revenue('2026-08-05', 10_000_000);
        $this->patchJson('/api/accounting/period-locks', ['lock_until' => '2026-08-31', 'override_reason' => 'Tutup'], $this->headers)->assertOk();
        $status = $this->postJson('/api/tax/umkm/2026-08/post', [], $this->headers);
        $status->assertStatus(422)->assertJsonPath('code', 'TRANSACTION_PERIOD_LOCKED');
        $this->assertSame('ready', $this->month('2026-08')['status']);
    }

    /** Syarat hanya memberi peringatan; hitungan dan posting tetap bisa. */
    public function test_eligibility_warns_without_blocking(): void
    {
        $texts = fn (): array => array_column($this->getJson('/api/tax/umkm/2026', $this->headers)->assertOk()->json('data.checks'), 'level', 'text');
        $has = fn (string $level, string $part): bool => collect($texts())->contains(fn (string $l, string $text): bool => $l === $level && str_contains($text, $part));

        $this->assertTrue($has('check', 'Omzet tahun 2025 belum diketahui'));
        $this->putJson('/api/tax/umkm/2026', ['previous_year_turnover' => 4_800_000_000, 'deduct_returns' => false], $this->headers)->assertOk();
        $this->assertFalse($has('warning', 'Omzet tahun 2025'));
        $this->putJson('/api/tax/umkm/2026', ['previous_year_turnover' => 4_800_000_001, 'deduct_returns' => false], $this->headers)->assertOk();
        $this->assertTrue($has('warning', 'Omzet tahun 2025 di atas Rp4.800.000.000'));

        $this->revenue('2026-10-05', 4_900_000_000);
        $this->assertTrue($has('info', 'tetap dipakai sampai Desember 2026'));
        $this->postJson('/api/tax/umkm/2026-10/post', [], $this->headers)->assertOk()->assertJsonPath('data.posted_due', 22_000_000);

        // Koperasi: masa lama habis 2021 tidak diperpanjang, habis 2024 boleh sampai 2029 (PP 20/2026 Pasal II).
        $this->profile('cooperative', year: 2018);
        $this->assertTrue($has('warning', 'berakhir tahun 2021'));
        $this->profile('cooperative', year: 2021);
        $this->assertTrue($has('info', 'sampai tahun pajak 2029'));
        $this->profile('company', year: 2023);
        $this->assertTrue($has('warning', 'berakhir tahun 2025'));
        $this->profile('partnership', year: 2024);
        $this->assertTrue($has('check', 'menurut data Anda tahun 2027'));
        $this->profile('partnership', year: null);
        $this->assertTrue($has('check', 'Isi tahun terdaftar NPWP'));
    }

    public function test_due_date_skips_weekends_and_holidays(): void
    {
        $calculator = app(UmkmTaxCalculator::class);
        // 15 November 2026 hari Minggu. 15 Agustus 2026 hari Sabtu, dan 17 Agustus libur nasional.
        $this->assertSame(['2026-11-16', '2026-08-18', '2027-01-15'], [$calculator->dueDate('2026-10'), $calculator->dueDate('2026-07'), $calculator->dueDate('2026-12')]);
    }

    private function profile(string $entity, string $scheme = 'final', ?int $year = 2020): void
    {
        TaxProfile::query()->updateOrCreate(['id' => 1], ['entity_type' => $entity, 'income_tax_scheme' => $scheme, 'registered_year' => $year]);
    }

    private function month(string $period): array
    {
        return $this->getJson("/api/tax/umkm/{$period}", $this->headers)->assertOk()->json('data');
    }

    private function pay(string $period, float $amount): TestResponse
    {
        return $this->postJson("/api/tax/umkm/{$period}/payments", ['payment_date' => '2026-12-05', 'amount' => $amount, 'cash_bank_account_id' => $this->accounts['cash'], 'ntpn' => 'ABCD1234EFGH5678'], $this->headers);
    }

    private function revenue(string $date, float $amount, string $account = 'sales', string $source = 'manual_journal'): void
    {
        $this->journal($date, $this->accounts['ar'], $this->accounts[$account], $amount, $source);
    }

    private function journal(string $date, int $debit, int $credit, float $amount, string $source): void
    {
        static $number = 0;
        $journal = JournalEntry::query()->create(['journal_number' => 'T-'.++$number, 'journal_date' => $date, 'description' => 'Uji', 'status' => 'posted', 'source_type' => $source, 'posted_at' => now()]);
        $journal->lines()->createMany([
            ['account_id' => $debit, 'debit' => $amount, 'credit' => 0, 'line_order' => 1], ['account_id' => $credit, 'debit' => 0, 'credit' => $amount, 'line_order' => 2],
        ]);
    }

    private function balance(string $account): float
    {
        return round((float) DB::connection('tenant')->table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->where('j.status', 'posted')->whereIn('j.source_type', ['tax_umkm', 'tax_payment'])->where('l.account_id', $this->accounts[$account])->sum(DB::raw('l.debit - l.credit')), 2) + 0.0;
    }

    private function invoice(string $date, array $lines): int
    {
        $id = (int) $this->postJson('/api/sales/invoices', ['customer_id' => $this->customer, 'invoice_date' => $date, 'due_date' => $date, 'is_taxable' => false, 'lines' => $lines], $this->headers)->assertCreated()->json('data.id');
        $this->patchJson("/api/sales/invoices/{$id}/post", [], $this->headers)->assertOk();

        return $id;
    }
}
