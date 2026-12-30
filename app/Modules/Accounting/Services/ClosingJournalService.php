<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\FiscalYearClosing;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\Journal\Services\SystemJournalBuilder;
use App\Shared\Models\FiscalYear;
use App\Shared\SourceDocument\SourceModule;
use App\Shared\SourceDocument\SourceType;
use App\Shared\TransactionLifecycle\TransactionVoidEffectService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Jurnal penutup: menolkan akun pendapatan dan beban, selisihnya masuk Laba Ditahan.
 *
 * Yang ditutup adalah saldo s/d akhir tahun, bukan mutasi tahun itu saja, supaya laba
 * tahun lama yang belum pernah dipindahkan ikut terbawa. Baris dipisah per departemen
 * dan proyek agar Neraca yang disaring per departemen/proyek tetap benar.
 */
class ClosingJournalService
{
    public function __construct(
        private readonly SystemJournalBuilder $journals,
        private readonly TransactionVoidEffectService $voidEffects,
    ) {}

    /** Laba (positif) atau rugi (negatif) yang akan dipindahkan ke Laba Ditahan. */
    public function amount(FiscalYear $fiscalYear): float
    {
        return round((float) $this->balances($fiscalYear)->sum(fn (object $row): float => -$row->net), 2) + 0.0;
    }

    public function post(FiscalYear $fiscalYear, FiscalYearClosing $closing, int $retainedEarningsAccountId): ?JournalEntry
    {
        $balances = $this->balances($fiscalYear);
        if ($balances->isEmpty()) {
            return null;
        }

        $description = 'Penutupan tahun buku '.$fiscalYear->year;
        $lines = $balances->map(fn (object $row): array => $this->line((int) $row->account_id, -$row->net, $row, $description));

        foreach ($balances->groupBy(fn (object $row): string => $row->department_id.'|'.$row->project_id) as $group) {
            $net = round((float) $group->sum('net'), 2);
            if ($net !== 0.0) {
                $lines->push($this->line($retainedEarningsAccountId, $net, $group->first(), ($net < 0 ? 'Laba' : 'Rugi').' dipindahkan ke Laba Ditahan'));
            }
        }

        return $this->journals->create([
            'source_type' => SourceType::CLOSING_ENTRY,
            'source_id' => $closing->id,
            'source_number' => 'Tahun Buku '.$fiscalYear->year,
            'source_module' => SourceModule::CLOSING,
            'journal_date' => $fiscalYear->end_date->toDateString(),
            'description' => $description,
        ], $lines->values()->map(fn (array $line, int $i): array => $line + ['line_order' => $i + 1])->all(), allowInactive: true);
    }

    public function cancel(FiscalYearClosing $closing, string $reason): void
    {
        $this->voidEffects->voidJournalsForSource(SourceType::CLOSING_ENTRY, (int) $closing->id, $reason);
    }

    public function find(FiscalYearClosing $closing): ?JournalEntry
    {
        return JournalEntry::query()
            ->where('source_type', SourceType::CLOSING_ENTRY)
            ->where('source_id', $closing->id)
            ->where('status', 'posted')
            ->latest('id')
            ->first(['id', 'journal_number']);
    }

    /**
     * Saldo akun laba rugi s/d akhir tahun; `net` = debit dikurangi kredit.
     *
     * @return Collection<int,object>
     */
    private function balances(FiscalYear $fiscalYear): Collection
    {
        return DB::connection('tenant')->table('journal_entry_lines as jel')
            ->join('journal_entries as je', 'je.id', '=', 'jel.journal_entry_id')
            ->join('chart_of_accounts as coa', 'coa.id', '=', 'jel.account_id')
            ->where('je.status', 'posted')
            ->where('je.is_obsolete', 0)
            ->whereIn('coa.account_type', ['revenue', 'expense'])
            ->whereDate('je.journal_date', '<=', $fiscalYear->end_date->toDateString())
            ->groupBy('jel.account_id', 'coa.account_code', 'jel.department_id', 'jel.project_id')
            ->orderBy('coa.account_code')->orderBy('jel.department_id')->orderBy('jel.project_id')
            ->selectRaw('jel.account_id, jel.department_id, jel.project_id, SUM(jel.debit) - SUM(jel.credit) as net')
            ->get()
            ->each(function (object $row): void {
                $row->net = round((float) $row->net, 2);
            })
            ->filter(fn (object $row): bool => $row->net !== 0.0)
            ->values();
    }

    /** @return array<string,mixed> */
    private function line(int $accountId, float $net, object $dimension, string $description): array
    {
        return [
            'account_id' => $accountId,
            'department_id' => $dimension->department_id,
            'project_id' => $dimension->project_id,
            'description' => $description,
            'debit' => max($net, 0),
            'credit' => max(-$net, 0),
        ];
    }
}
