<?php

namespace App\Modules\Tax\Services;

use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\Reports\Services\ReportQueryService;
use App\Modules\Tax\Models\TaxRevenueAccount;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Omzet dari buku besar, per bulan dan per perlakuan.
 *
 * Omzet PPh dihitung sebelum potongan (PP 55/2022 Pasal 60 ayat 4), sedangkan retur dan potongan dijurnal ke akun
 * sendiri. Kalau keduanya dijurnal ke akun penjualan, jenis jurnalnya yang membedakan.
 */
class UmkmTurnoverService
{
    /** Pendapatan yang ikut saldo awal: bukan omzet bulan itu, ditampilkan sebagai peringatan. */
    public const OPENING = 'opening';

    public const LINES = [...TaxRevenueAccount::TREATMENTS, self::OPENING];

    private const SOURCE_LINES = ['sales_return' => TaxRevenueAccount::RETURNS, 'sales_receipt' => TaxRevenueAccount::DISCOUNTS];

    /** Hanya tebakan awal; pengguna bisa mengubahnya di layar. */
    private const NOT_TURNOVER_NAMES = ['bunga', 'pelepasan', 'penjualan aset', 'penjualan aktiva', 'selisih kurs', 'selisih kas', 'selisih persediaan', 'pendapatan lain', 'hibah'];

    /**
     * Dimuat ulang di awal tiap hitungan, jadi pilihan yang baru disimpan atau company lain tidak memakai data lama.
     *
     * @var Collection<int,array{id:int,code:string,name:string,treatment:string,is_guess:bool}>
     */
    private Collection $accounts;

    public function __construct(private readonly ReportQueryService $queries) {}

    /**
     * Jumlah per bulan: retur dan potongan bernilai negatif.
     *
     * @return array<string,array<string,float>> period => line => amount
     */
    public function monthly(int $year): array
    {
        $this->accounts = $this->accounts();
        $months = [];
        for ($month = 1; $month <= 12; $month++) {
            $months[sprintf('%04d-%02d', $year, $month)] = array_fill_keys(self::LINES, 0.0);
        }
        foreach ($this->grouped("{$year}-01-01", "{$year}-12-31") as $row) {
            $months[substr((string) $row->journal_date, 0, 7)][$this->lineOf($row)] += (float) $row->amount;
        }

        return array_map(fn (array $lines): array => array_map(fn (float $amount): float => round($amount, 2) + 0.0, $lines), $months);
    }

    /**
     * Rincian satu bulan per baris dan akun.
     *
     * @return list<array{line:string,account_id:int,account_code:string,account_name:string,is_guess:bool,amount:float}>
     */
    public function breakdown(string $period): array
    {
        $this->accounts = $this->accounts();
        $rows = [];
        foreach ($this->grouped(...$this->range($period)) as $row) {
            $account = $this->accountOrParent((int) $row->account_id);
            $line = $this->lineOf($row);
            $rows["{$line}|{$row->account_id}"] ??= [
                'line' => $line, 'account_id' => (int) $row->account_id, 'account_code' => $account['code'],
                'account_name' => $account['name'], 'is_guess' => $account['is_guess'], 'amount' => 0.0,
            ];
            $rows["{$line}|{$row->account_id}"]['amount'] += (float) $row->amount;
        }

        return collect($rows)->map(fn (array $row): array => ['amount' => round($row['amount'], 2) + 0.0] + $row)
            ->filter(fn (array $row): bool => $row['amount'] !== 0.0)
            ->sortBy([fn (array $a, array $b): int => array_search($a['line'], self::LINES, true) <=> array_search($b['line'], self::LINES, true), ['account_code', 'asc']])
            ->values()->all();
    }

    /**
     * Jurnal yang membentuk satu baris rincian. Jumlahnya sama dengan angka di baris itu.
     *
     * @return list<array<string,mixed>>
     */
    public function transactions(string $period, string $line, int $accountId): array
    {
        $this->accounts = $this->accounts();

        return $this->lines(...$this->range($period))->where('jel.account_id', $accountId)
            ->groupBy('je.id', 'je.journal_number', 'je.source_number', 'je.source_type', 'je.journal_date', 'je.description', 'jel.account_id')
            ->orderBy('je.journal_date')->orderBy('je.id')
            ->selectRaw('je.id, je.journal_number, je.source_number, je.source_type, je.journal_date, je.description, jel.account_id, SUM(jel.credit) - SUM(jel.debit) as amount')
            ->get()
            ->filter(fn (object $row): bool => $this->lineOf($row) === $line)
            ->map(fn (object $row): array => [
                'id' => (int) $row->id, 'number' => (string) ($row->source_number ?? $row->journal_number),
                'date' => substr((string) $row->journal_date, 0, 10), 'description' => $row->description, 'amount' => round((float) $row->amount, 2) + 0.0,
            ])->values()->all();
    }

    /**
     * Semua akun pendapatan yang bisa dipakai transaksi, dengan perlakuannya.
     *
     * @return Collection<int,array{id:int,code:string,name:string,treatment:string,is_guess:bool}>
     */
    public function accounts(): Collection
    {
        $chosen = TaxRevenueAccount::query()->pluck('treatment', 'account_id');
        $mapped = AccountMapping::query()->active()->whereIn('mapping_key', ['sales.return', 'sales.discount'])->pluck('account_id', 'mapping_key');

        return ChartOfAccount::query()->where('account_type', 'revenue')->whereDoesntHave('children')->orderBy('account_code')->get()
            ->mapWithKeys(fn (ChartOfAccount $account): array => [(int) $account->id => [
                'id' => (int) $account->id, 'code' => (string) $account->account_code, 'name' => (string) $account->account_name,
                'treatment' => $chosen[$account->id] ?? $this->guess($account, $mapped), 'is_guess' => ! isset($chosen[$account->id]),
            ]]);
    }

    /** @param  array<int,array{account_id:int,treatment:string}>  $choices */
    public function saveAccounts(array $choices): void
    {
        foreach ($choices as $choice) {
            TaxRevenueAccount::query()->updateOrCreate(['account_id' => $choice['account_id']], ['treatment' => $choice['treatment']]);
        }
    }

    /** @param  Collection<string,mixed>  $mapped */
    private function guess(ChartOfAccount $account, Collection $mapped): string
    {
        $name = Str::lower((string) $account->account_name);

        return match (true) {
            (int) $mapped->get('sales.return') === (int) $account->id, Str::contains($name, 'retur') => TaxRevenueAccount::RETURNS,
            (int) $mapped->get('sales.discount') === (int) $account->id, Str::contains($name, ['diskon', 'potongan']) => TaxRevenueAccount::DISCOUNTS,
            Str::contains($name, self::NOT_TURNOVER_NAMES) => TaxRevenueAccount::NOT_TURNOVER,
            default => TaxRevenueAccount::TURNOVER,
        };
    }

    private function lineOf(object $row): string
    {
        if ($row->source_type === 'opening_balance') {
            return self::OPENING;
        }
        // Akun induk bisa punya jurnal lama sebelum diberi anak, jadi tidak ada di daftar pilihan.
        $treatment = $this->accountOrParent((int) $row->account_id)['treatment'];

        return $treatment === TaxRevenueAccount::TURNOVER ? (self::SOURCE_LINES[$row->source_type] ?? $treatment) : $treatment;
    }

    /** @return array{id:int,code:string,name:string,treatment:string,is_guess:bool} */
    private function accountOrParent(int $id): array
    {
        if (! $this->accounts->has($id)) {
            $account = ChartOfAccount::query()->findOrFail($id);
            $this->accounts->put($id, [
                'id' => $id, 'code' => (string) $account->account_code, 'name' => (string) $account->account_name,
                'treatment' => $this->guess($account, collect()), 'is_guess' => true,
            ]);
        }

        return $this->accounts->get($id);
    }

    /** @return Collection<int,object> */
    private function grouped(string $start, string $end): Collection
    {
        return $this->lines($start, $end)->groupBy('je.journal_date', 'jel.account_id', 'je.source_type')
            ->selectRaw('je.journal_date, jel.account_id, je.source_type, SUM(jel.credit) - SUM(jel.debit) as amount')->get();
    }

    private function lines(string $start, string $end): Builder
    {
        return $this->queries->reportableJournalLinesQuery()
            ->join('chart_of_accounts as coa', 'coa.id', '=', 'jel.account_id')
            ->where('coa.account_type', 'revenue')
            ->whereDate('je.journal_date', '>=', $start)->whereDate('je.journal_date', '<=', $end);
    }

    /** @return array{string,string} */
    private function range(string $period): array
    {
        return ["{$period}-01", date('Y-m-t', strtotime("{$period}-01"))];
    }
}
