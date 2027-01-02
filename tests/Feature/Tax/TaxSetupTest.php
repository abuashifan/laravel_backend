<?php

namespace Tests\Feature\Tax;

use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\Tax\Models\TaxCorporateEntry;
use App\Modules\Tax\Models\TaxProfile;
use App\Shared\Models\FiscalYear;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Sales\SalesTestCase;

/** Panduan Mulai, dan PPh final yang sudah dibayar sebelum add-on Pajak dipakai. */
class TaxSetupTest extends SalesTestCase
{
    /** @var array<string,string> */
    private array $headers;

    /** @var array<string,int> */
    private array $accounts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-10 10:00:00');
        $this->headers = $this->setUpTenant()['headers'];
        FiscalYear::query()->create(['company_id' => (int) $this->headers['X-Company-ID'], 'year' => 2026, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open', 'is_active' => true]);
        foreach (['donation' => ['6180', 'Beban Sumbangan', 'expense'], 'ar' => ['1120', 'Piutang Usaha', 'asset'], 'sales' => ['4100', 'Pendapatan Penjualan', 'revenue'], 'payable' => ['2174', 'Hutang PPh Final UMKM', 'liability'], 'expense' => ['8300', 'Beban PPh Final', 'expense']] as $key => [$code, $name, $type]) {
            $this->accounts[$key] = (int) ChartOfAccount::query()->create(['account_code' => $code, 'account_name' => $name, 'account_type' => $type, 'normal_balance' => in_array($type, ['asset', 'expense'], true) ? 'debit' : 'credit', 'is_active' => true])->id;
        }
    }

    public function test_paid_months_are_marked_without_a_second_journal(): void
    {
        $this->profile('sole_company', 'final');
        $this->revenue('2026-08-05', 40_000_000);
        $this->revenue('2026-09-05', 60_000_000);
        $this->revenue('2026-10-05', 80_000_000);
        // Menandai tidak membuat jurnal, jadi tetap bisa di tahun buku yang sudah ditutup.
        FiscalYear::query()->where('year', 2026)->update(['status' => 'closed']);
        $before = JournalEntry::query()->count();

        $year = $this->settle([['2026-09', 300_000, 'NTPN ABCD'], ['2026-08', 150_000]])->assertOk()->json('data');
        $months = collect($year['months'])->keyBy('period');
        $this->assertSame(['settled', 'settled', 'ready'], [$months['2026-08']['status'], $months['2026-09']['status'], $months['2026-10']['status']]);
        $this->assertEquals([50_000, 150_000, 0, null], [$months['2026-08']['settled_gap'], $months['2026-08']['paid'], $months['2026-08']['remaining'], $months['2026-08']['posted_due']]);
        $this->assertEquals([0, 'NTPN ABCD', 450_000], [$months['2026-09']['settled_gap'], $months['2026-09']['settled_note'], $year['totals']['paid']]);
        $this->assertSame($before, JournalEntry::query()->count());

        $calendar = collect($this->getJson('/api/tax/calendar/2026', $this->headers)->assertOk()->json('data.items'))->where('type', 'pph_final_umkm')->pluck('status', 'period');
        $this->assertSame(['done', 'calculate'], [$calendar['2026-09'], $calendar['2026-10']]);

        $this->postJson('/api/tax/umkm/2026-09/post', [], $this->headers)->assertStatus(409)->assertJsonPath('code', 'TAX_ALREADY_SETTLED');
        // Bulan lain yang tidak disebut tidak ikut berubah.
        $months = collect($this->settle([['2026-09', null]])->assertOk()->json('data.months'))->keyBy('period');
        $this->assertSame(['settled', 'ready', null], [$months['2026-08']['status'], $months['2026-09']['status'], $months['2026-09']['settled_note']]);
    }

    public function test_refuses_marks_that_make_no_sense(): void
    {
        $this->profile('sole_company', 'final');
        $this->mapFinalAccounts();
        $this->revenue('2026-09-05', 60_000_000);
        $this->revenue('2026-10-05', 60_000_000);
        $this->revenue('2026-12-05', 60_000_000);

        $this->settle([['2026-12', 300_000]])->assertStatus(422)->assertJsonPath('code', 'TAX_PERIOD_NOT_FINISHED');
        $this->settle([['2026-05', 1000]])->assertStatus(422)->assertJsonPath('code', 'TAX_NOTHING_DUE');
        $this->settle([['2025-09', 1000]])->assertStatus(422)->assertJsonValidationErrors('months.0.period');
        $this->settle([['2026-09', 0]])->assertStatus(422)->assertJsonValidationErrors('months.0.amount');
        // Satu bulan ditolak, semuanya batal.
        $this->postJson('/api/tax/umkm/2026-10/post', [], $this->headers)->assertOk();
        $this->settle([['2026-09', 300_000], ['2026-10', 300_000]])->assertStatus(409)->assertJsonPath('code', 'TAX_ALREADY_POSTED');
        $this->assertSame('ready', $this->getJson('/api/tax/umkm/2026-09', $this->headers)->json('data.status'));

        $this->profile('company', 'general');
        $this->settle([['2026-09', 300_000]])->assertStatus(422)->assertJsonPath('code', 'TAX_PROFILE_NOT_READY');
    }

    public function test_guide_follows_what_is_already_filled_for_final_tax(): void
    {
        $steps = $this->guide();
        $this->assertSame(['todo', null], [$steps['profile']['status'], $steps['umkm_months'] ?? null]);
        $this->assertStringContainsString('bentuk usaha, skema PPh', $steps['profile']['text']);

        $this->profile('sole_company', 'final');
        $this->revenue('2026-09-05', 60_000_000);
        $this->revenue('2026-10-05', 60_000_000);
        $steps = $this->guide();
        $this->assertSame(['todo', 'done', 'check', 'check', 'check', 'todo', 'check'], array_map(fn (string $key): string => $steps[$key]['status'], ['accounts', 'fiscal_year', 'umkm_turnover', 'umkm_previous', 'umkm_accounts', 'umkm_months', 'payroll']));
        $this->assertStringContainsString('"Beban PPh Final"', $steps['accounts']['text']);
        $this->assertStringContainsString('8 bulan (Januari 2026 sampai Agustus 2026)', $steps['umkm_turnover']['text']);
        $this->assertStringContainsString('2 bulan ada pajaknya, jumlahnya Rp600.000: September 2026 dan Oktober 2026', $steps['umkm_months']['text']);

        $this->mapFinalAccounts();
        $this->settle([['2026-09', 300_000], ['2026-10', 300_000]])->assertOk();
        $this->putJson('/api/tax/umkm/2026', ['previous_year_turnover' => 500_000_000, 'deduct_returns' => false], $this->headers)->assertOk();
        $this->putJson('/api/tax/umkm/2026-08', ['outside_turnover' => 10_000_000, 'excluded_turnover' => 0, 'withheld_tax' => 0], $this->headers)->assertOk();
        $this->putJson('/api/tax/umkm/accounts', ['accounts' => [['account_id' => $this->accounts['sales'], 'treatment' => 'turnover']]], $this->headers)->assertOk();
        $steps = $this->guide();
        $this->assertSame(['done', 'done', 'done', 'done'], array_map(fn (string $key): string => $steps[$key]['status'], ['accounts', 'umkm_turnover', 'umkm_previous', 'umkm_accounts']));
        // Agustus baru diisi, jadi muncul sebagai bulan yang menunggu.
        $this->assertStringContainsString('1 bulan ada pajaknya, jumlahnya Rp50.000: Agustus 2026', $steps['umkm_months']['text']);

        FiscalYear::query()->where('year', 2026)->update(['status' => 'closed']);
        $this->assertSame('check', $this->guide()['fiscal_year']['status']);
        $this->assertSame('todo', $this->guide('/2025')['fiscal_year']['status']);
    }

    public function test_guide_for_the_general_rate_and_employees(): void
    {
        $this->profile('company', 'general');
        $this->revenue('2026-09-05', 60_000_000);
        $this->journal('2026-09-06', 'donation', 'ar', 1_000_000);
        $steps = $this->guide();
        $this->assertSame(['check', 'check', 'check', 'check', 'info'], array_map(fn (string $key): string => $steps[$key]['status'], ['corporate_installments', 'corporate_credits', 'corporate_losses', 'corporate_fiscal', 'corporate_post']));
        $this->assertArrayNotHasKey('umkm_months', $steps);
        $this->assertStringContainsString('Kalender Pajak mengingatkan mulai masa pajak', $steps['calendar']['text']);

        foreach (['pph_25', 'pph_23'] as $code) {
            TaxCorporateEntry::query()->create(['year' => 2026, 'kind' => 'credit', 'code' => $code, 'description' => 'Sebelum add-on', 'amount' => 1_000_000]);
        }
        $steps = $this->guide();
        $this->assertSame(['done', 'done'], [$steps['corporate_installments']['status'], $steps['corporate_credits']['status']]);

        $employee = ['contact_id' => null, 'name' => 'Budi', 'tax_number' => '3201010101010001', 'kind' => 'permanent', 'position' => null, 'start_period' => '2026-03', 'last_period' => null, 'tax_borne' => 'employee',
            'object_code' => null, 'expense_account_id' => null, 'department_id' => null, 'ptkp_status' => 'TK/0', 'outside_months' => 8, 'outside_gross' => 40_000_000, 'outside_deductions' => 0, 'outside_tax' => 0, 'prior_net' => 0, 'prior_tax' => 0, 'annualized' => false];
        $id = $this->postJson('/api/tax/payroll/2026/employees', $employee, $this->headers)->assertOk()->json('data.employees.0.id');
        // Maret sampai November sembilan bulan, baru delapan yang diketahui.
        $steps = $this->guide();
        $this->assertSame('todo', $steps['payroll']['status']);
        $this->assertStringContainsString('Gaji 1 pegawai tetap', $steps['payroll']['text']);
        $this->assertStringContainsString('"Beban Gaji"', $steps['accounts']['text']);
        $this->putJson("/api/tax/payroll/2026/employees/{$id}", ['outside_months' => 9] + $employee, $this->headers)->assertOk();
        $this->assertSame('done', $this->guide()['payroll']['status']);

        $this->profile('individual', 'general');
        $this->assertStringContainsString('belum bisa dihitung di Finlite', $this->guide()['individual']['text']);
        $this->profile('company', 'general');

        // Januari sampai April panduannya dibuka di tahun lalu.
        $this->travelTo('2027-01-10 10:00:00');
        $this->assertSame([2026, 'todo'], [$this->getJson('/api/tax/setup', $this->headers)->json('data.year'), $this->guide()['corporate_post']['status']]);
        $this->travelTo('2027-05-10 10:00:00');
        $this->assertSame(2027, $this->getJson('/api/tax/setup', $this->headers)->json('data.year'));
    }

    public function test_requires_permission(): void
    {
        $headers = $this->setUpTenant('sales')['headers'];
        $this->getJson('/api/tax/setup', $headers)->assertForbidden();
        $this->putJson('/api/tax/umkm/2026/settled', ['months' => [['period' => '2026-09', 'amount' => 1, 'note' => null]]], $headers)->assertForbidden();
    }

    /** @return array<string,array{status:string,text:string}> */
    private function guide(string $year = ''): array
    {
        return collect($this->getJson('/api/tax/setup'.$year, $this->headers)->assertOk()->json('data.steps'))->keyBy('key')->all();
    }

    /** @param  list<array{0:string,1:?float,2?:string}>  $months */
    private function settle(array $months): TestResponse
    {
        return $this->putJson('/api/tax/umkm/2026/settled', ['months' => array_map(fn (array $row): array => ['period' => $row[0], 'amount' => $row[1], 'note' => $row[2] ?? null], $months)], $this->headers);
    }

    private function profile(string $entity, string $scheme): void
    {
        TaxProfile::query()->updateOrCreate(['id' => 1], ['entity_type' => $entity, 'income_tax_scheme' => $scheme, 'registered_year' => 2020]);
    }

    private function mapFinalAccounts(): void
    {
        foreach (['tax.pph_final_payable' => 'payable', 'tax.pph_final_expense' => 'expense'] as $key => $account) {
            AccountMapping::query()->updateOrCreate(['mapping_key' => $key], ['module' => 'tax', 'account_id' => $this->accounts[$account], 'is_required' => false, 'is_active' => true]);
        }
    }

    private function revenue(string $date, float $amount): void
    {
        $this->journal($date, 'ar', 'sales', $amount);
    }

    private function journal(string $date, string $debit, string $credit, float $amount): void
    {
        static $number = 0;
        $journal = JournalEntry::query()->create(['journal_number' => 'S-'.++$number, 'journal_date' => $date, 'description' => 'Uji', 'status' => 'posted', 'source_type' => 'manual_journal', 'posted_at' => now()]);
        $journal->lines()->createMany([['account_id' => $this->accounts[$debit], 'debit' => $amount, 'credit' => 0, 'line_order' => 1], ['account_id' => $this->accounts[$credit], 'debit' => 0, 'credit' => $amount, 'line_order' => 2]]);
    }
}
