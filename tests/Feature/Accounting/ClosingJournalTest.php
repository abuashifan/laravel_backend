<?php

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\Services\FiscalYearService;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\Department;
use App\Shared\AccountMapping\AccountMappingKey;
use App\Shared\Models\FiscalYear;
use Tests\Feature\Journal\JournalTestCase;

/** Tutup buku memindahkan laba ke Laba Ditahan tanpa mengubah laporan tahun yang ditutup. */
class ClosingJournalTest extends JournalTestCase
{
    /** @var array<string,mixed> */
    private array $ctx;

    private FiscalYear $year;

    private int $cash;

    private int $revenue;

    private int $expense;

    private int $retained;

    private function prepare(): void
    {
        $this->travelTo('2026-12-31 10:00:00');
        $this->ctx = $this->setUpTenant(role: 'owner');
        $this->year = app(FiscalYearService::class)->getOrCreateActiveFiscalYear($this->ctx['company'], 2026);
        $this->cash = (int) $this->ctx['accounts']['debit'];
        $this->revenue = (int) $this->ctx['accounts']['credit'];
        $this->expense = $this->account('5000', 'Beban', 'expense', 'debit');
        $this->retained = $this->account('3200', 'Laba Ditahan', 'equity', 'credit');
        AccountMapping::query()->updateOrCreate(
            ['mapping_key' => AccountMappingKey::CLOSING_RETAINED_EARNINGS],
            ['module' => 'closing', 'account_id' => $this->retained, 'is_required' => true, 'is_active' => true],
        );
    }

    public function test_closing_moves_profit_to_retained_earnings_from_the_next_year_on(): void
    {
        $this->prepare();
        $this->journal('2026-03-10', [[$this->cash, 10000000, 0], [$this->revenue, 0, 10000000]]);
        $this->journal('2026-12-31', [[$this->expense, 4000000, 0], [$this->cash, 0, 4000000]]);
        $before = $this->reports('2026-01-01', '2026-12-31');

        $closed = $this->close();
        $this->assertSame(6000000.0, (float) $closed['retained_earnings_amount']);

        $journal = JournalEntry::query()->with('lines')->findOrFail($closed['journal_entry_id']);
        $this->assertSame('2026-12-31', $journal->journal_date->toDateString());
        $this->assertSame([
            [$this->revenue, 10000000.0, 0.0], [$this->expense, 0.0, 4000000.0], [$this->retained, 0.0, 6000000.0],
        ], $journal->lines->map(fn ($l) => [(int) $l->account_id, (float) $l->debit, (float) $l->credit])->all());

        // Laporan tahun yang ditutup tidak berubah sama sekali.
        $this->assertSame($before, $this->reports('2026-01-01', '2026-12-31'));
        $this->assertSame(6000000.0, $before['profit_loss']);
        $this->assertSame(6000000.0, $before['current_year']);

        // Mulai 1 Januari: akun laba rugi mulai dari nol, labanya ada di Laba Ditahan.
        $this->journal('2027-01-05', [[$this->cash, 500000, 0], [$this->revenue, 0, 500000]]);
        $sheet = $this->balanceSheet('2027-01-31');
        $equity = collect($sheet['sections'])->firstWhere('key', 'equity')['accounts'];
        $this->assertSame(['Laba Ditahan', 'Laba / Rugi Tahun Berjalan'], array_column($equity, 'account_name'));
        $this->assertSame([6000000.0, 500000.0], array_map(floatval(...), array_column($equity, 'amount')));
        $this->assertTrue($sheet['totals']['is_balanced']);

        $trial = collect($this->getReport('trial-balance?start_date=2027-01-01&end_date=2027-01-31')['accounts'])->keyBy('account_id');
        $this->assertSame(0.0, (float) $trial[$this->revenue]['opening_credit']);
        $this->assertSame(500000.0, (float) $trial[$this->revenue]['ending_credit']);
        $this->assertSame(6000000.0, (float) $trial[$this->retained]['opening_credit']);

        $retained = $this->getReport('retained-earnings?start_date=2027-01-01&end_date=2027-01-31');
        $this->assertSame([6000000.0, 500000.0, 0.0, 6500000.0], array_map(floatval(...), [
            $retained['beginning_retained_earnings'], $retained['net_income'], $retained['other_changes'], $retained['ending_retained_earnings'],
        ]));

        // Rentang yang melewati tahun tidak menghitung laba dua kali.
        $equityReport = $this->getReport('equity-changes?start_date=2026-01-01&end_date=2027-01-31');
        $this->assertSame((float) $sheet['totals']['total_equity'], (float) $equityReport['totals']['closing_total']);
        $this->assertSame(6500000.0, (float) $this->getReport('profit-loss?start_date=2026-01-01&end_date=2027-01-31')['totals']['net_profit_or_loss']);

        $this->getJson('/api/accounting/fiscal-year/status', $this->ctx['headers'])->assertOk()
            ->assertJsonPath('data.last_closed_fiscal_year.closing.journal_entry_id', $journal->id)
            ->assertJsonPath('data.last_closed_fiscal_year.closing.amount', 6000000);
    }

    public function test_reopening_cancels_the_journal_and_closing_again_uses_the_new_amount(): void
    {
        $this->prepare();
        $this->journal('2026-03-10', [[$this->cash, 1000000, 0], [$this->revenue, 0, 1000000]]);
        $first = JournalEntry::query()->findOrFail($this->close()['journal_entry_id']);

        // Jurnal penutup tidak bisa dibatalkan sendiri, hanya lewat buka kembali tahun buku.
        $this->postJson('/api/journals/'.$first->id.'/void', ['reason' => 'coba'], $this->ctx['headers'])->assertStatus(422);
        $this->assertSame('posted', $first->refresh()->status);

        $this->postJson('/api/accounting/fiscal-years/'.$this->year->id.'/reopen', ['reopen_reason' => 'Koreksi'], $this->ctx['headers'])->assertOk();
        $this->assertSame('void', $first->refresh()->status);
        $sheet = $this->balanceSheet('2027-01-31');
        $this->assertSame(1000000.0, (float) $sheet['totals']['prior_years_profit_or_loss']);
        $this->assertTrue($sheet['totals']['is_balanced']);

        // Kali ini rugi: Laba Ditahan didebit.
        $this->journal('2026-12-30', [[$this->expense, 1250000, 0], [$this->cash, 0, 1250000]]);
        $second = $this->close();
        $this->assertSame(-250000.0, (float) $second['retained_earnings_amount']);
        $this->assertSame(1, JournalEntry::query()->where('source_type', 'closing_entry')->where('status', 'posted')->count());
        $this->assertSame(250000.0, (float) JournalEntry::query()->findOrFail($second['journal_entry_id'])->lines()->where('account_id', $this->retained)->value('debit'));
        $this->assertSame(0.0, (float) $this->balanceSheet('2027-01-31')['totals']['prior_years_profit_or_loss']);
    }

    public function test_older_profit_is_carried_along_and_inactive_dimensions_do_not_block_closing(): void
    {
        $this->prepare();
        $department = Department::query()->create(['code' => 'D1', 'name' => 'Cabang', 'is_active' => true]);
        $this->journal('2025-06-01', [[$this->cash, 300000, 0], [$this->revenue, 0, 300000]]);
        $this->journal('2026-06-01', [[$this->cash, 700000, 0], [$this->revenue, 0, 700000]], $department->id);
        $department->update(['is_active' => false]);
        ChartOfAccount::query()->whereKey($this->revenue)->update(['is_active' => false]);

        $preview = $this->getJson('/api/accounting/fiscal-years/'.$this->year->id.'/closing-preview', $this->ctx['headers'])->assertOk()->json('data.preview');
        $this->assertSame([700000.0, 300000.0, 1000000.0], array_map(floatval(...), [
            $preview['net_profit_loss'], $preview['prior_years_profit_loss'], $preview['transferred_amount'],
        ]));
        $this->assertSame('Laba Ditahan', $preview['retained_earnings_account']['account_name']);

        $this->close();
        $sheet = $this->balanceSheet('2027-01-01', '&department_id='.$department->id);
        $equity = collect($sheet['sections'])->firstWhere('key', 'equity')['accounts'];
        $this->assertSame(700000.0, (float) $equity[0]['amount']);
        $this->assertTrue($sheet['totals']['is_balanced']);
        $this->assertSame(1000000.0, (float) $this->balanceSheet('2027-01-01')['totals']['total_equity']);
    }

    public function test_year_without_income_closes_without_a_journal(): void
    {
        $this->prepare();
        $this->assertNull($this->close()['journal_entry_id']);
        $this->assertSame('closed', $this->year->refresh()->status);
    }

    /** @return array<string,mixed> */
    private function close(): array
    {
        $this->getJson('/api/accounting/fiscal-years/'.$this->year->id.'/closing-preview', $this->ctx['headers'])->assertOk();

        return $this->postJson('/api/accounting/fiscal-years/'.$this->year->id.'/close', [], $this->ctx['headers'])->assertOk()->json('data');
    }

    /** @return array<string,mixed> */
    private function reports(string $start, string $end): array
    {
        $sheet = $this->balanceSheet($end);

        return [
            'profit_loss' => (float) $this->getReport("profit-loss?start_date=$start&end_date=$end")['totals']['net_profit_or_loss'],
            'current_year' => (float) $sheet['totals']['current_year_profit_or_loss'],
            'sheet' => $sheet['sections'],
            'trial' => $this->getReport("trial-balance?start_date=$start&end_date=$end")['accounts'],
            'ledger' => $this->getReport("general-ledger?start_date=$start&end_date=$end")['accounts'],
            'retained' => $this->getReport("retained-earnings?start_date=$start&end_date=$end"),
            'equity' => $this->getReport("equity-changes?start_date=$start&end_date=$end"),
        ];
    }

    /** @return array<string,mixed> */
    private function balanceSheet(string $date, string $extra = ''): array
    {
        return $this->getReport('balance-sheet?as_of_date='.$date.$extra);
    }

    /** @return array<string,mixed> */
    private function getReport(string $path): array
    {
        return $this->getJson('/api/reports/'.$path, $this->ctx['headers'])->assertOk()->json('data');
    }

    private function account(string $code, string $name, string $type, string $normal): int
    {
        return (int) ChartOfAccount::query()->create([
            'account_code' => $code, 'account_name' => $name, 'account_type' => $type, 'normal_balance' => $normal,
            'is_cash_bank' => false, 'is_active' => true, 'is_system_default' => false,
        ])->id;
    }

    /** @param  list<array{0:int,1:int,2:int}>  $lines */
    private function journal(string $date, array $lines, ?int $departmentId = null): void
    {
        JournalEntry::query()->create(['journal_number' => 'JV-'.uniqid(), 'journal_date' => $date, 'status' => 'posted', 'is_obsolete' => false])
            ->lines()->createMany(array_map(fn (array $l, int $i): array => [
                'account_id' => $l[0], 'debit' => $l[1], 'credit' => $l[2], 'department_id' => $departmentId, 'line_order' => $i + 1,
            ], $lines, array_keys($lines)));
    }
}
