<?php

namespace App\Modules\Reports\Services;

use App\Modules\MasterData\Models\AccountMapping;
use App\Shared\AccountMapping\AccountMappingKey;
use App\Shared\Reports\ClosingEntries;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Laba Ditahan (Fase 9 T9.1).
 *
 * Saldo laba = saldo akun Laba Ditahan + laba/rugi yang belum dipindahkan ke sana.
 * Jurnal penutup tahun hanya memindahkan angka di antara keduanya, jadi laporan ini
 * sama sebelum dan sesudah tahun ditutup:
 *  - beginning_retained_earnings = saldo laba sebelum start_date.
 *  - net_income = laba/rugi dalam periode (sama dengan Laba Rugi).
 *  - other_changes = perubahan langsung di akun Laba Ditahan (saldo awal, dividen, koreksi).
 *  - ending_retained_earnings = jumlah ketiganya = bagian saldo laba di Neraca per end_date.
 */
class RetainedEarningsService
{
    public function __construct(
        private readonly ?ReportVisibilityService $visibilityService = null,
    ) {}

    /**
     * @param  array{start_date:string, end_date:string, department_id?:int|null, project_id?:int|null}  $filters
     * @return array<string,mixed>
     */
    public function getReport(array $filters): array
    {
        $start = (string) $filters['start_date'];
        $end = (string) $filters['end_date'];

        $beginning = $this->unclosedProfit($filters, before: $start) + $this->accountBalance($filters, before: $start);
        $ending = $this->unclosedProfit($filters, upTo: $end) + $this->accountBalance($filters, upTo: $end);
        $netIncome = $this->sum(
            ClosingEntries::exclude($this->profitLossLines($filters))
                ->whereDate('je.journal_date', '>=', $start)->whereDate('je.journal_date', '<=', $end),
        );

        return [
            'valid' => true,
            'filter' => [
                'start_date' => $start,
                'end_date' => $end,
                'department_id' => $filters['department_id'] ?? null,
                'project_id' => $filters['project_id'] ?? null,
            ],
            'beginning_retained_earnings' => round($beginning, 2),
            'net_income' => round($netIncome, 2),
            'other_changes' => round($ending - $beginning - $netIncome, 2) + 0.0,
            'ending_retained_earnings' => round($ending, 2),
        ];
    }

    /**
     * Laba/rugi yang belum dipindahkan ke Laba Ditahan, sebelum atau sampai dengan suatu tanggal.
     *
     * @param  array<string,mixed>  $filters
     */
    public function unclosedProfit(array $filters, ?string $before = null, ?string $upTo = null): float
    {
        return $this->sum($this->bounded($this->profitLossLines($filters), $before, $upTo));
    }

    /**
     * @param  array<string,mixed>  $filters
     */
    private function accountBalance(array $filters, ?string $before = null, ?string $upTo = null): float
    {
        $accountId = AccountMapping::query()->where('mapping_key', AccountMappingKey::CLOSING_RETAINED_EARNINGS)->value('account_id');

        return $accountId
            ? $this->sum($this->bounded($this->lines($filters)->where('jel.account_id', (int) $accountId), $before, $upTo))
            : 0.0;
    }

    private function bounded(Builder $query, ?string $before, ?string $upTo): Builder
    {
        return $before !== null
            ? $query->whereDate('je.journal_date', '<', $before)
            : ClosingEntries::onlyBefore($query->whereDate('je.journal_date', '<=', (string) $upTo), $upTo);
    }

    /** Kredit dikurangi debit: laba dan saldo Laba Ditahan bernilai positif. */
    private function sum(Builder $query): float
    {
        $row = $query->selectRaw('COALESCE(SUM(jel.credit), 0) - COALESCE(SUM(jel.debit), 0) as amount')->first();

        return (float) ($row->amount ?? 0);
    }

    /**
     * @param  array<string,mixed>  $filters
     */
    private function profitLossLines(array $filters): Builder
    {
        return $this->lines($filters)
            ->join('chart_of_accounts as coa', 'coa.id', '=', 'jel.account_id')
            ->whereIn('coa.account_type', ['revenue', 'expense']);
    }

    /**
     * @param  array<string,mixed>  $filters
     */
    private function lines(array $filters): Builder
    {
        $query = DB::connection('tenant')->table('journal_entry_lines as jel')
            ->join('journal_entries as je', 'je.id', '=', 'jel.journal_entry_id')
            ->where('je.status', '=', 'posted')
            ->where('je.is_obsolete', '=', 0);

        if ($this->visibilityService) {
            $query->whereIn('je.status', (array) config('report_visibility.reportable_journal_statuses', ['posted']));
        }
        if (! empty($filters['department_id'])) {
            $query->where('jel.department_id', '=', (int) $filters['department_id']);
        }
        if (! empty($filters['project_id'])) {
            $query->where('jel.project_id', '=', (int) $filters['project_id']);
        }

        return $query;
    }
}
