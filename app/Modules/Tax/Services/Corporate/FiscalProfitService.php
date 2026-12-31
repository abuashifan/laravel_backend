<?php

namespace App\Modules\Tax\Services\Corporate;

use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\Reports\Services\ReportQueryService;
use App\Modules\Tax\Models\TaxFiscalAccount;
use App\Modules\Tax\Models\TaxRevenueAccount;
use App\Shared\AccountMapping\AccountMappingKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Laba menurut pembukuan sebelum PPh Badan, per akun, dengan koreksi fiskal tiap akunnya. */
class FiscalProfitService
{
    /** Hanya tebakan awal dari nama akun; pengguna mengubahnya di layar. */
    private const GUESSES = [
        'expense' => [
            'FPO-08' => ['denda pajak', 'sanksi pajak', 'denda dan sanksi', 'bunga pajak'],
            'FPO-05' => ['sumbangan', 'donasi'],
            'FPO-01' => ['prive', 'pribadi'],
            'FPO-06' => ['beban pph', 'pajak penghasilan'],
        ],
        'revenue' => ['FNE-01' => ['bunga bank', 'bunga deposito', 'bunga tabungan', 'jasa giro', 'dividen']],
    ];

    public function __construct(private readonly ReportQueryService $queries) {}

    /**
     * @return list<array{id:int,code:string,name:string,type:string,amount:float,correction_code:?string,percent:float,correction:float,is_guess:bool}>
     *                                                                                                                                                   `amount` positif = pendapatan untuk akun pendapatan, biaya untuk akun beban
     */
    public function accounts(int $year): array
    {
        $chosen = TaxFiscalAccount::query()->get()->keyBy('account_id');
        $incomeTax = AccountMapping::query()->active()->whereIn('mapping_key', [AccountMappingKey::TAX_CORPORATE_TAX_EXPENSE, AccountMappingKey::TAX_PPH_FINAL_EXPENSE])->pluck('account_id')->map(fn ($id): int => (int) $id)->all();
        $otherFinal = TaxRevenueAccount::query()->where('treatment', TaxRevenueAccount::OTHER_FINAL)->pluck('account_id')->map(fn ($id): int => (int) $id)->all();

        return $this->lines($year)->groupBy('coa.id', 'coa.account_code', 'coa.account_name', 'coa.account_type')->orderBy('coa.account_code')
            ->selectRaw('coa.id, coa.account_code, coa.account_name, coa.account_type, SUM(jel.credit) - SUM(jel.debit) as net')->get()
            ->map(function (object $row) use ($chosen, $incomeTax, $otherFinal): array {
                $choice = $chosen->get($row->id);
                $code = $choice ? $choice->correction_code : match (true) {
                    in_array((int) $row->id, $incomeTax, true) => 'FPO-06',
                    in_array((int) $row->id, $otherFinal, true) => 'FNE-01',
                    default => $this->guess((string) $row->account_type, (string) $row->account_name),
                };
                $percent = $choice->percent ?? 100.0;
                $amount = round((float) ($row->account_type === 'revenue' ? $row->net : -$row->net), 2) + 0.0;

                return [
                    'id' => (int) $row->id, 'code' => (string) $row->account_code, 'name' => (string) $row->account_name, 'type' => (string) $row->account_type, 'amount' => $amount,
                    'correction_code' => $code, 'percent' => $percent,
                    'correction' => $code === null ? 0.0 : round($amount * $percent / 100, 2) * config("fiscal_corrections.{$code}.sign") + 0.0,
                    'is_guess' => $choice === null && $code !== null,
                ];
            })->filter(fn (array $row): bool => $row['amount'] !== 0.0)->values()->all();
    }

    /** Laba rugi yang ikut saldo awal: bagian tahun ini sebelum memakai Finlite. */
    public function hasOpening(int $year): bool
    {
        return $this->lines($year)->where('je.source_type', 'opening_balance')->exists();
    }

    public function hasRecords(int $year): bool
    {
        return DB::connection('tenant')->table('journal_entries')->where('status', 'posted')->whereDate('journal_date', '>=', "{$year}-01-01")->whereDate('journal_date', '<=', "{$year}-12-31")->exists();
    }

    /** @param  array<int,array{account_id:int,correction_code:?string,percent:float}>  $choices */
    public function saveAccounts(array $choices): void
    {
        foreach ($choices as $choice) {
            TaxFiscalAccount::query()->updateOrCreate(['account_id' => $choice['account_id']], ['correction_code' => $choice['correction_code'], 'percent' => $choice['correction_code'] === null ? 100 : $choice['percent']]);
        }
    }

    /** Jurnal PPh Badan sendiri tidak ikut, supaya labanya tidak berubah setelah pajaknya diposting. */
    private function lines(int $year)
    {
        return $this->queries->reportableJournalLinesQuery()->join('chart_of_accounts as coa', 'coa.id', '=', 'jel.account_id')
            ->whereIn('coa.account_type', ['revenue', 'expense'])
            ->where(fn ($query) => $query->whereNull('je.source_type')->orWhere('je.source_type', '!=', CorporateTaxService::JOURNAL))
            ->whereDate('je.journal_date', '>=', "{$year}-01-01")->whereDate('je.journal_date', '<=', "{$year}-12-31");
    }

    private function guess(string $type, string $name): ?string
    {
        $name = Str::lower($name);
        foreach (self::GUESSES[$type] as $code => $words) {
            if (Str::contains($name, $words)) {
                return $code;
            }
        }

        return null;
    }
}
