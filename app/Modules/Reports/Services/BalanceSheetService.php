<?php

namespace App\Modules\Reports\Services;

use App\Modules\MasterData\Models\ChartOfAccount;
use App\Shared\Reports\ClosingEntries;
use App\Shared\Reports\Data\BalanceSheetFilter;
use App\Shared\Reports\Data\LedgerFilter;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class BalanceSheetService
{
    public function __construct(
        private readonly LedgerBalanceCalculator $balanceCalculator,
        private readonly LedgerFilterValidator $filterValidator,
        private readonly ReportPeriodResolver $periodResolver,
        private readonly ?ReportVisibilityService $visibilityService = null,
    ) {}

    public function getBalanceSheet(BalanceSheetFilter $filter): array
    {
        $asOf = Carbon::parse($filter->asOfDate)->toDateString();

        $validation = $this->filterValidator->validate(new LedgerFilter(
            startDate: null,
            endDate: $asOf,
            accountId: null,
            departmentId: $filter->departmentId,
            projectId: $filter->projectId,
            includeOpeningBalance: false,
            includeZeroBalance: $filter->includeZeroBalance,
            sortBy: 'journal_date',
            sortDirection: 'asc',
        ));

        if (! $validation['valid']) {
            return [
                'valid' => false,
                'errors' => $validation['errors'],
            ];
        }

        $totalsByAccount = $this->getTotalsByAccount($filter, $asOf);
        $yearStart = $this->periodResolver->fiscalYearStart($asOf);
        $currentYearProfitLoss = $this->calculateProfitLoss($filter, $asOf, from: $yearStart);
        $priorYearsProfitLoss = $this->calculateProfitLoss($filter, $asOf, before: $yearStart);

        $sections = $this->buildSections($filter, $totalsByAccount, $currentYearProfitLoss, $priorYearsProfitLoss);

        $totalAssets = (float) ($sections['__totals']['asset'] ?? 0);
        $totalLiabilities = (float) ($sections['__totals']['liability'] ?? 0);
        $totalEquity = (float) ($sections['__totals']['equity'] ?? 0);

        $totalLiabilitiesAndEquity = $totalLiabilities + $totalEquity;
        $difference = $totalAssets - $totalLiabilitiesAndEquity;
        $isBalanced = abs($difference) < 0.01;

        unset($sections['__totals']);

        return [
            'valid' => true,
            'filter' => $filter->toArray(),
            'sections' => array_values($sections),
            'totals' => [
                'total_assets' => $totalAssets,
                'total_liabilities' => $totalLiabilities,
                'total_equity' => $totalEquity,
                'total_liabilities_and_equity' => $totalLiabilitiesAndEquity,
                'current_year_profit_or_loss' => $currentYearProfitLoss,
                'prior_years_profit_or_loss' => $priorYearsProfitLoss,
                'difference' => $difference,
                'is_balanced' => $isBalanced,
            ],
        ];
    }

    /**
     * @return array<int,array{account:array,debit:float,credit:float,amount:float}>
     */
    public function getTotalsByAccount(BalanceSheetFilter $filter, string $asOfDate): array
    {
        $query = $this->applyDimensionFilters($this->baseReportableJournalLineQuery(), $filter)
            ->join('chart_of_accounts as coa', 'coa.id', '=', 'jel.account_id')
            ->whereIn('coa.account_type', ['asset', 'liability', 'equity'])
            ->tap(fn (Builder $q) => $this->upTo($q, $asOfDate))
            ->select([
                'coa.id as account_id',
                'coa.account_code',
                'coa.account_name',
                'coa.account_type',
                'coa.normal_balance',
                'coa.is_active',
                'jel.debit',
                'jel.credit',
            ]);

        $rows = $query->get();

        $map = [];
        foreach ($rows as $r) {
            $accountId = (int) $r->account_id;
            $map[$accountId] ??= [
                'account' => [
                    'account_id' => $accountId,
                    'account_code' => (string) $r->account_code,
                    'account_name' => (string) $r->account_name,
                    'account_type' => (string) $r->account_type,
                    'normal_balance' => (string) $r->normal_balance,
                    'is_active' => (bool) $r->is_active,
                ],
                'debit' => 0.0,
                'credit' => 0.0,
                'amount' => 0.0,
            ];

            $map[$accountId]['debit'] += (float) ($r->debit ?? 0);
            $map[$accountId]['credit'] += (float) ($r->credit ?? 0);
        }

        foreach ($map as $accountId => $row) {
            $acc = (array) $row['account'];
            $amount = $this->calculateAccountAmount(
                accountType: (string) $acc['account_type'],
                normalBalance: (string) $acc['normal_balance'],
                debit: (float) $row['debit'],
                credit: (float) $row['credit'],
            );

            $map[$accountId]['amount'] = $amount;
        }

        return $map;
    }

    /**
     * Laba/rugi yang belum dipindahkan ke Laba Ditahan. Tahun yang sudah ditutup menjadi nol
     * dengan sendirinya karena jurnal penutupnya ikut terbaca setelah tanggal penutupan.
     */
    public function calculateProfitLoss(BalanceSheetFilter $filter, string $asOfDate, ?string $from = null, ?string $before = null): float
    {
        $query = $this->applyDimensionFilters($this->baseReportableJournalLineQuery(), $filter)
            ->join('chart_of_accounts as coa', 'coa.id', '=', 'jel.account_id')
            ->whereIn('coa.account_type', ['revenue', 'expense'])
            ->tap(fn (Builder $q) => $this->upTo($q, $asOfDate))
            ->when($from, fn (Builder $q) => $q->whereDate('je.journal_date', '>=', $from))
            ->when($before, fn (Builder $q) => $q->whereDate('je.journal_date', '<', $before))
            ->select([
                'coa.account_type',
                'coa.normal_balance',
                'jel.debit',
                'jel.credit',
            ]);

        $rows = $query->get();

        $totalRevenue = 0.0;
        $totalExpense = 0.0;

        foreach ($rows as $r) {
            $accountType = (string) $r->account_type;
            $normalBalance = (string) $r->normal_balance;
            $amount = $this->balanceCalculator->signedAmount((float) ($r->debit ?? 0), (float) ($r->credit ?? 0), $normalBalance);

            if ($accountType === 'revenue') {
                $totalRevenue += $amount;
            } elseif ($accountType === 'expense') {
                $totalExpense += $amount;
            }
        }

        return $totalRevenue - $totalExpense;
    }

    private function upTo(Builder $query, string $asOfDate): void
    {
        ClosingEntries::onlyBefore($query->whereDate('je.journal_date', '<=', $asOfDate), $asOfDate);
    }

    /**
     * @param  array<int,array{account:array,debit:float,credit:float,amount:float}>  $totalsByAccount
     * @return array<string,array>
     */
    public function buildSections(BalanceSheetFilter $filter, array $totalsByAccount, float $currentYearProfitLoss, float $priorYearsProfitLoss = 0.0): array
    {
        $movementAccountIds = array_keys($totalsByAccount);

        $baseAccountsQuery = ChartOfAccount::query()
            ->select(['id', 'account_code', 'account_name', 'account_type', 'normal_balance', 'is_active'])
            ->whereIn('account_type', ['asset', 'liability', 'equity']);

        if (! $filter->includeInactiveAccounts) {
            $baseAccountsQuery->where(function ($q) use ($movementAccountIds) {
                $q->where('is_active', '=', 1);
                if ($movementAccountIds !== []) {
                    $q->orWhereIn('id', $movementAccountIds);
                }
            });
        }

        if (! $filter->includeZeroBalance) {
            $accounts = $movementAccountIds === []
                ? collect()
                : ChartOfAccount::query()
                    ->select(['id', 'account_code', 'account_name', 'account_type', 'normal_balance', 'is_active'])
                    ->whereIn('id', $movementAccountIds)
                    ->get();
        } else {
            $accounts = $baseAccountsQuery->orderBy('account_type', 'asc')
                ->orderBy('account_code', 'asc')
                ->orderBy('id', 'asc')
                ->get();
        }

        $sections = [
            '__totals' => ['asset' => 0.0, 'liability' => 0.0, 'equity' => 0.0],
        ];

        $pushAccount = function (string $sectionKey, string $label, array $accRow) use (&$sections) {
            $sections[$sectionKey] ??= [
                'key' => $sectionKey,
                'label' => $label,
                'accounts' => [],
                'total' => 0.0,
            ];
            $sections[$sectionKey]['accounts'][] = $accRow;
            $sections[$sectionKey]['total'] += (float) ($accRow['amount'] ?? 0);
        };

        foreach ($accounts as $acc) {
            $accountId = (int) $acc->id;
            $accountType = (string) $acc->account_type;
            $normalBalance = (string) $acc->normal_balance;

            if (! in_array($normalBalance, ['debit', 'credit'], true)) {
                throw new InvalidArgumentException('Unknown normal_balance: '.$normalBalance);
            }

            $row = $totalsByAccount[$accountId] ?? null;
            $debit = (float) ($row['debit'] ?? 0);
            $credit = (float) ($row['credit'] ?? 0);
            $amount = $row ? (float) $row['amount'] : $this->calculateAccountAmount($accountType, $normalBalance, $debit, $credit);

            $accRow = [
                'account_id' => $accountId,
                'account_code' => (string) $acc->account_code,
                'account_name' => (string) $acc->account_name,
                'account_type' => $accountType,
                'normal_balance' => $normalBalance,
                'debit' => $debit,
                'credit' => $credit,
                'amount' => $amount,
                'is_active' => (bool) $acc->is_active,
            ];

            if (! $filter->includeZeroBalance) {
                $isZero = abs($debit) < 0.0000001 && abs($credit) < 0.0000001 && abs($amount) < 0.0000001;
                if ($isZero) {
                    continue;
                }
            }

            if ($filter->groupBy === 'none') {
                $pushAccount('accounts', 'Akun', $accRow);
            } else {
                $label = $accountType === 'asset' ? 'Aset' : ($accountType === 'liability' ? 'Kewajiban' : 'Ekuitas');
                $pushAccount($accountType, $label, $accRow);
            }

            $sections['__totals'][$accountType] += $amount;
        }

        // Laba yang belum dipindahkan ke akun Laba Ditahan tampil sebagai baris sendiri.
        $profitRows = ['Laba / Rugi Tahun Berjalan' => $currentYearProfitLoss];
        if (abs($priorYearsProfitLoss) >= 0.005) {
            $profitRows = ['Laba / Rugi Tahun Sebelumnya (belum ditutup)' => $priorYearsProfitLoss] + $profitRows;
        }

        foreach ($profitRows as $name => $amount) {
            $plRow = [
                'account_id' => null,
                'account_code' => null,
                'account_name' => $name,
                'account_type' => 'equity',
                'normal_balance' => 'credit',
                'debit' => 0.0,
                'credit' => 0.0,
                'amount' => $amount,
                'is_active' => true,
                'is_system_generated' => true,
            ];

            if ($filter->groupBy === 'none') {
                $pushAccount('accounts', 'Akun', $plRow);
            } else {
                $pushAccount('equity', 'Ekuitas', $plRow);
            }

            $sections['__totals']['equity'] += $amount;
        }

        // Ensure deterministic section ordering
        if ($filter->groupBy === 'none') {
            if (isset($sections['accounts'])) {
                $sections['accounts']['key'] = 'accounts';
                $sections['accounts']['label'] = 'Accounts';
            }
        } else {
            $sections = [
                '__totals' => $sections['__totals'],
                'asset' => $sections['asset'] ?? ['key' => 'asset', 'label' => 'Aset', 'accounts' => [], 'total' => 0.0],
                'liability' => $sections['liability'] ?? ['key' => 'liability', 'label' => 'Kewajiban', 'accounts' => [], 'total' => 0.0],
                'equity' => $sections['equity'] ?? ['key' => 'equity', 'label' => 'Ekuitas', 'accounts' => [], 'total' => 0.0],
            ];
        }

        return $sections;
    }

    public function calculateAccountAmount(string $accountType, string $normalBalance, float $debit, float $credit): float
    {
        if (! in_array($normalBalance, ['debit', 'credit'], true)) {
            throw new InvalidArgumentException('Unknown normal_balance: '.$normalBalance);
        }

        return $this->balanceCalculator->signedAmount($debit, $credit, $normalBalance);
    }

    public function baseReportableJournalLineQuery(): Builder
    {
        $query = DB::connection('tenant')->table('journal_entry_lines as jel')
            ->join('journal_entries as je', 'je.id', '=', 'jel.journal_entry_id')
            ->where('je.status', '=', 'posted')
            ->where('je.is_obsolete', '=', 0);

        if ($this->visibilityService) {
            $query->whereIn('je.status', (array) config('report_visibility.reportable_journal_statuses', ['posted']));
        }

        return $query;
    }

    public function applyDimensionFilters(Builder $query, BalanceSheetFilter $filter): Builder
    {
        if ($filter->departmentId !== null) {
            $query->where('jel.department_id', '=', $filter->departmentId);
        }
        if ($filter->projectId !== null) {
            $query->where('jel.project_id', '=', $filter->projectId);
        }

        return $query;
    }
}
