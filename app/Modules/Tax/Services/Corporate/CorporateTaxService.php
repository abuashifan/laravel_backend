<?php

namespace App\Modules\Tax\Services\Corporate;

use App\Modules\Journal\Services\SystemJournalBuilder;
use App\Modules\Tax\Models\TaxCorporateEntry;
use App\Modules\Tax\Models\TaxCorporateYear;
use App\Modules\Tax\Models\TaxFiscalLoss;
use App\Modules\Tax\Models\TaxPayment;
use App\Modules\Tax\Models\TaxProfile;
use App\Modules\Tax\Models\TaxRule;
use App\Modules\Tax\Models\TaxWithholding;
use App\Modules\Tax\Services\TaxAccounts;
use App\Modules\Tax\Services\TaxPaymentService;
use App\Modules\Tax\Services\TaxProfileService;
use App\Modules\Tax\Services\TaxRuleCatalog;
use App\Shared\AccountMapping\AccountMappingKey;
use App\Shared\Audit\AuditLogService;
use App\Shared\Exceptions\ApiException;
use App\Shared\Tenant\TenantContext;
use App\Shared\TransactionLifecycle\TransactionDateGuardService;
use App\Shared\TransactionLifecycle\TransactionVoidEffectService;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * PPh Badan setahun: laba pembukuan, koreksi fiskal, kompensasi rugi, tarif, kredit pajak, lalu PPh 29 dan PPh 25.
 *
 * Seperti PPh final UMKM, hitungan selalu dibaca ulang dari jurnal. Tahun yang sudah diposting menyimpan hitungannya
 * sendiri; perubahan sesudahnya tampil sebagai selisih sampai pengguna menekan "Hitung ulang".
 */
class CorporateTaxService
{
    public const JOURNAL = 'tax_corporate';

    /** Kredit pajak yang boleh diisi sendiri (UU PPh Pasal 28 ayat 1). */
    public const CREDIT_CODES = ['pph_22', 'pph_23', 'pph_24', 'pph_25'];

    private const PAYMENTS = [
        TaxPayment::PPH_25 => ['label' => 'PPh 25', 'account' => AccountMappingKey::TAX_PPH25_PREPAID],
        TaxPayment::PPH_29 => ['label' => 'PPh 29', 'account' => AccountMappingKey::TAX_PPH29_PAYABLE],
    ];

    public function __construct(
        private readonly TaxProfileService $profiles,
        private readonly FiscalProfitService $profit,
        private readonly FiscalAssetService $assets,
        private readonly CorporateTaxCalculator $calculator,
        private readonly CorporateInstallmentService $installments,
        private readonly CorporateTaxNotes $notes,
        private readonly TaxRuleCatalog $catalog,
        private readonly SystemJournalBuilder $journals,
        private readonly TaxAccounts $accounts,
        private readonly TaxPaymentService $taxPayments,
        private readonly TransactionDateGuardService $dateGuard,
        private readonly TransactionVoidEffectService $voidEffects,
        private readonly TenantContext $tenantContext,
        private readonly AuditLogService $audit,
    ) {}

    /** @return array<string,mixed> */
    public function year(int $year): array
    {
        $profile = $this->profiles->profile();
        $record = $this->record($year);
        $problem = $this->problem($profile);
        $figures = $this->calculate($year, $record);

        return [
            'year' => $year,
            'problem' => $problem,
            'has_records' => $this->profit->hasRecords($year),
            ...$figures,
            ...$this->state($year, $record, $figures),
            'settings' => $record->only(['outside_revenue', 'outside_net_income', 'irregular_income', 'active_months', 'installment_before', 'installment_amount', 'note']),
            'installments' => $this->installments->year($year),
            'checks' => $problem === null ? $this->notes->for($year, $record, $figures, $profile) : [],
            'rules' => array_values(array_map(fn (TaxRule $rule): array => [
                'name' => $rule->name, 'value' => $rule->value, 'unit' => $rule->unit, 'source' => $rule->source,
                'effective_from' => $rule->effective_from->toDateString(), 'reviewed_at' => $rule->reviewed_at?->toDateString(),
            ], $this->calculator->rules($year))),
            'codes' => collect(config('fiscal_corrections'))->map(fn (array $code, string $key): array => ['code' => $key] + $code)->values()->all(),
        ];
    }

    /** @return list<array<string,mixed>> angsuran PPh 25 dan PPh 29 setahun, untuk Kalender Pajak */
    public function obligations(int $year): array
    {
        if ($this->problem($this->profiles->profile()) !== null) {
            return [];
        }
        $now = now()->format('Y-m');
        $rows = [];
        foreach ($this->installments->year($year)['months'] as $month) {
            if (($month['remaining'] > 0 && $month['period'] <= $now) || $month['paid'] > 0) {
                $rows[] = [
                    'type' => TaxPayment::PPH_25, 'period' => $month['period'], 'due_date' => $month['due_date'], 'amount' => $month['amount'], 'paid' => $month['paid'],
                    'remaining' => $month['remaining'], 'difference' => 0.0,
                    'status' => match (true) {
                        $month['remaining'] <= 0 => 'done', $month['period'] >= $now => 'running', default => 'pay',
                    },
                ];
            }
        }
        $record = $this->record($year);
        if (! $record->isPosted() && ! $this->profit->hasRecords($year)) {
            return $rows;
        }
        $figures = $this->calculate($year, $record);
        $state = $this->state($year, $record, $figures);
        if (($state['posted_payable'] ?? $figures['payable']) > 0 || $state['paid'] > 0) {
            $rows[] = [
                'type' => TaxPayment::PPH_29, 'period' => "{$year}-12", 'due_date' => $state['due_date'], 'amount' => max(0.0, $state['posted_payable'] ?? $figures['payable']),
                'paid' => $state['paid'], 'remaining' => $state['remaining'], 'difference' => $state['difference'],
                'status' => match ($state['status']) {
                    'running' => 'running', 'ready' => 'calculate', 'posted', 'partial' => 'pay', default => 'done',
                },
            ];
        }

        return $rows;
    }

    /** @param  array<string,mixed>  $data */
    public function saveYear(int $year, array $data): void
    {
        TaxCorporateYear::query()->updateOrCreate(['year' => $year], $data);
        $this->log('updated', "Isian tambahan PPh Badan {$year} diubah.", (string) $year, $data);
    }

    /** @param  array<int,array{account_id:int,correction_code:?string,percent:float}>  $choices */
    public function saveAccounts(array $choices): void
    {
        DB::connection('tenant')->transaction(fn () => $this->profit->saveAccounts($choices));
        $this->log('updated', 'Koreksi fiskal per akun diubah.', 'accounts', ['accounts' => $choices]);
    }

    /** @param  array<int,array{fixed_asset_id:int,fiscal_group:string,method:string}>  $choices */
    public function saveAssets(array $choices): void
    {
        DB::connection('tenant')->transaction(fn () => $this->assets->save($choices));
        $this->log('updated', 'Kelompok penyusutan fiskal diubah.', 'assets', ['assets' => $choices]);
    }

    /** @param  array<int,array{year:int,amount:float,used_before:float}>  $losses */
    public function saveLosses(array $losses): void
    {
        DB::connection('tenant')->transaction(function () use ($losses): void {
            foreach ($losses as $loss) {
                $loss['amount'] > 0
                    ? TaxFiscalLoss::query()->updateOrCreate(['year' => $loss['year']], ['amount' => $loss['amount'], 'used_before' => $loss['used_before']])
                    : TaxFiscalLoss::query()->where('year', $loss['year'])->delete();
            }
        });
        $this->log('updated', 'Rugi fiskal tahun lalu diubah.', 'losses', ['losses' => $losses]);
    }

    /** @param  array<string,mixed>  $data */
    public function saveEntry(int $year, array $data, ?int $id = null): void
    {
        $entry = $id === null ? new TaxCorporateEntry(['created_by' => auth()->id()]) : TaxCorporateEntry::query()->where('year', $year)->findOrFail($id);
        $entry->fill(['year' => $year] + $data)->save();
        $this->log($id === null ? 'entry_added' : 'entry_updated', "Isian PPh Badan {$year}: {$entry->description}.", (string) $year, ['entry_id' => $entry->id] + $data);
    }

    public function deleteEntry(int $year, int $id): void
    {
        $entry = TaxCorporateEntry::query()->where('year', $year)->findOrFail($id);
        $entry->delete();
        $this->log('entry_deleted', "Isian PPh Badan {$year} dihapus: {$entry->description}.", (string) $year, $entry->only(['kind', 'code', 'description', 'amount']));
    }

    public function post(int $year): void
    {
        $this->assertReady($year);
        $this->locked($year, function (TaxCorporateYear $record) use ($year): void {
            if ($record->isPosted()) {
                throw ApiException::make('TAX_ALREADY_POSTED', 'PPh Badan tahun ini sudah diposting.', 409);
            }
            if (! $this->profit->hasRecords($year)) {
                throw ApiException::make('TAX_NOTHING_RECORDED', "Belum ada transaksi yang diposting di tahun {$year}, jadi belum ada yang dihitung.", 422);
            }
            $this->write($record, $this->calculate($year, $record));
            $this->log('posted', "PPh Badan {$year} diposting.", (string) $year, ['tax' => $record->tax_amount, 'payable' => $record->payable_amount]);
        });
    }

    /** Ganti hitungan yang sudah diposting dengan angka terbaru. Setorannya tetap tercatat. */
    public function recalculate(int $year): void
    {
        $this->assertReady($year);
        $this->locked($year, function (TaxCorporateYear $record) use ($year): void {
            $this->assertPosted($record);
            $before = $record->only(['tax_amount', 'payable_amount']);
            $this->guardLock("{$year}-12-31");
            $this->voidJournal($record, "Hitung ulang PPh Badan {$year}");
            $this->write($record, $this->calculate($year, $record));
            $this->log('recalculated', "PPh Badan {$year} dihitung ulang.", (string) $year, ['before' => $before, 'after' => $record->only(['tax_amount', 'payable_amount'])]);
        });
    }

    public function void(int $year, string $reason): void
    {
        $this->locked($year, function (TaxCorporateYear $record) use ($year, $reason): void {
            $this->assertPosted($record);
            if ($this->taxPayments->of(TaxPayment::PPH_29, (string) $year)->isNotEmpty()) {
                throw ApiException::make('TAX_HAS_PAYMENTS', 'PPh 29 tahun ini sudah ada setorannya. Batalkan catatan setorannya dulu.', 409);
            }
            $this->guardLock("{$year}-12-31");
            $this->voidJournal($record, $reason);
            $record->update(['status' => TaxCorporateYear::OPEN, 'tax_amount' => null, 'payable_amount' => null, 'calculation' => null, 'journal_entry_id' => null, 'posted_by' => null, 'posted_at' => null]);
            $this->log('voided', "Posting PPh Badan {$year} dibatalkan.", (string) $year, ['reason' => $reason]);
        });
    }

    /**
     * @param  string  $period  bulan angsuran untuk PPh 25, atau Desember tahun pajaknya untuk PPh 29
     * @param  array{payment_date:string,amount:float,cash_bank_account_id:int,billing_code:?string,ntpn:?string,note:?string}  $data
     */
    public function pay(string $type, string $period, array $data): void
    {
        $year = (int) substr($period, 0, 4);
        if ($problem = $this->problem($this->profiles->profile())) {
            throw $this->notReady($problem);
        }
        $this->locked($year, function (TaxCorporateYear $record) use ($type, $period, $data): void {
            if ($type === TaxPayment::PPH_29) {
                $this->assertPosted($record);
                $remaining = round(max(0.0, (float) $record->payable_amount) - $this->paid(TaxPayment::PPH_29, $period), 2);
            } else {
                $remaining = $this->installments->remaining($period);
            }
            $payment = $this->taxPayments->pay($type, $period, $remaining, self::PAYMENTS[$type]['label'], self::PAYMENTS[$type]['account'], $data);
            $this->log('paid', 'Setoran '.self::PAYMENTS[$type]['label']." {$period} dicatat.", $period, ['amount' => $data['amount'], 'payment_id' => $payment->id]);
        });
    }

    public function voidPayment(int $paymentId, string $reason): int
    {
        $payment = TaxPayment::query()->whereIn('tax_type', array_keys(self::PAYMENTS))->findOrFail($paymentId);
        $year = (int) substr($payment->period, 0, 4);
        $this->locked($year, function () use ($payment, $reason): void {
            $this->taxPayments->void($payment, $reason);
            $this->log('payment_voided', 'Setoran '.self::PAYMENTS[$payment->tax_type]['label']." {$payment->period} dibatalkan.", $payment->period, ['reason' => $reason, 'payment_id' => $payment->id]);
        });

        return $year;
    }

    /** @return array<string,mixed> */
    private function calculate(int $year, TaxCorporateYear $record): array
    {
        $rules = $this->calculator->rules($year);
        $accounts = collect($this->profit->accounts($year));
        $assets = $this->assets->year($year);
        $entries = TaxCorporateEntry::query()->where('year', $year)->orderBy('id')->get();

        $revenue = round((float) $accounts->where('type', 'revenue')->sum('amount'), 2) + 0.0;
        $expense = round((float) $accounts->where('type', 'expense')->sum('amount'), 2) + 0.0;
        $corrections = $this->corrections($accounts, $assets, $entries);
        $total = fn (int $sign): float => round((float) $corrections->filter(fn (array $row): bool => $row['amount'] * $sign > 0)->sum('amount'), 2) + 0.0;
        $profit = round($revenue - $expense + $record->outside_net_income, 2) + 0.0;
        $net = round($profit + $total(1) + $total(-1), 2) + 0.0;

        // Semua pendapatan setelah retur dan potongan, termasuk yang final (PER-11/PJ/2025, SPT Badan Lampiran 8).
        $turnover = round($revenue + $record->outside_revenue, 2) + 0.0;
        $maxYears = (int) $rules['pph_badan.loss_years']->value;
        $losses = $this->losses($year);
        $used = $this->calculator->useLosses($losses, $net, $year, $maxYears);
        $losses = array_map(fn (array $loss): array => $loss + ['used' => $used[$loss['year']] ?? 0.0, 'last_year' => $loss['year'] + $maxYears], $losses);
        $lossUsed = round(array_sum($used), 2) + 0.0;
        $tax = $this->calculator->tax($net - $lossUsed, $turnover, $rules);

        $credits = $this->credits($year, $entries);
        $installmentsPaid = $this->paid(TaxPayment::PPH_25, (string) $year);
        $fromOthers = round((float) $credits->where('code', '!=', 'pph_25')->sum('amount'), 2) + 0.0;
        $creditTotal = round((float) $credits->sum('amount') + $installmentsPaid, 2) + 0.0;
        $lossesNextYear = array_sum(array_map(fn (array $loss): float => $loss['last_year'] > $year ? max(0.0, $loss['available'] - $loss['used']) : 0.0, $losses));

        return [
            'profit' => ['revenue' => $revenue, 'expense' => $expense, 'outside' => $record->outside_net_income, 'total' => $profit],
            'accounts' => $accounts->all(),
            'assets' => $assets,
            'corrections' => $corrections->all(),
            'positive_corrections' => $total(1),
            'negative_corrections' => $total(-1),
            'net_income' => $net,
            'losses' => $losses,
            'loss_used' => $lossUsed,
            'turnover' => $turnover,
            'tariff' => $tax,
            'credits' => $credits->all(),
            'installments_paid' => $installmentsPaid,
            'credit_total' => $creditTotal,
            // Positif = kurang bayar (PPh 29), negatif = lebih bayar.
            'payable' => round($tax['tax'] - $creditTotal, 2) + 0.0,
            'next_installment' => $this->calculator->installment($net - $record->irregular_income, $lossesNextYear, $turnover, $fromOthers, $record->active_months, $rules),
        ];
    }

    /** @return Collection<int,array<string,mixed>> `amount` positif menambah laba kena pajak, negatif menguranginya */
    private function corrections(Collection $accounts, array $assets, Collection $entries): Collection
    {
        $fromAccounts = $accounts->filter(fn (array $row): bool => $row['correction'] !== 0.0)
            ->map(fn (array $row): array => ['origin' => 'account', 'id' => $row['id'], 'code' => $row['correction_code'], 'amount' => $row['correction'], 'description' => "{$row['code']} {$row['name']}".($row['percent'] < 100 ? ' ('.rtrim(rtrim(number_format($row['percent'], 2, ',', ''), '0'), ',').'%)' : '')]);
        $fromAssets = collect($this->assets->corrections($assets))->map(fn (array $row): array => ['origin' => 'asset', 'id' => null] + $row);
        $manual = $entries->where('kind', TaxCorporateEntry::CORRECTION)
            ->map(fn (TaxCorporateEntry $entry): array => ['origin' => 'manual', 'id' => $entry->id, 'code' => $entry->code, 'amount' => $entry->amount * config("fiscal_corrections.{$entry->code}.sign"), 'description' => $entry->description]);

        return $fromAccounts->concat($fromAssets)->concat($manual)
            ->map(fn (array $row): array => $row + ['label' => config("fiscal_corrections.{$row['code']}.label"), 'source' => config("fiscal_corrections.{$row['code']}.source")])
            ->sortBy('code')->values();
    }

    /** @return Collection<int,array<string,mixed>> pajak yang sudah dipotong atau dipungut pihak lain, di luar angsuran yang disetor lewat Finlite */
    private function credits(int $year, Collection $entries): Collection
    {
        $slips = TaxWithholding::query()->where('direction', TaxWithholding::RECEIVED)->where('tax_type', TaxPayment::PPH_23)->where('status', 'posted')->where('period', 'like', $year.'-%')->get();
        $rows = collect();
        if ($slips->isNotEmpty()) {
            $rows->push([
                'origin' => 'slip', 'id' => null, 'code' => 'pph_23', 'description' => $slips->count().' bukti potong dari Penerimaan Penjualan', 'amount' => round((float) $slips->sum('tax_amount'), 2),
                'account_id' => null, 'account_name' => null, 'proof_number' => null, 'missing_proofs' => $slips->filter(fn (TaxWithholding $slip): bool => blank($slip->proof_number))->count(),
            ]);
        }
        $names = DB::connection('tenant')->table('chart_of_accounts')->whereIn('id', $entries->pluck('account_id')->filter()->unique())->pluck('account_name', 'id');

        return $rows->concat($entries->where('kind', TaxCorporateEntry::CREDIT)->map(fn (TaxCorporateEntry $entry): array => [
            'origin' => 'manual', 'id' => $entry->id, 'code' => $entry->code, 'description' => $entry->description, 'amount' => $entry->amount,
            'account_id' => $entry->account_id, 'account_name' => $names[$entry->account_id] ?? null, 'proof_number' => $entry->proof_number, 'missing_proofs' => 0,
        ]))->values();
    }

    /**
     * Sisa rugi per awal tahun. Tahun yang diposting di Finlite memakai hitungannya sendiri, yang lain isian pengguna.
     *
     * @return list<array{year:int,amount:float,used_before:float,available:float,origin:string}>
     */
    private function losses(int $year): array
    {
        $posted = TaxCorporateYear::query()->where('status', TaxCorporateYear::POSTED)->where('year', '<', $year)->get()->keyBy('year');
        $manual = TaxFiscalLoss::query()->where('year', '<', $year)->get()->keyBy('year');

        return $posted->keys()->merge($manual->keys())->unique()->sort()->map(function (int $lossYear) use ($posted, $manual): ?array {
            $own = $posted->get($lossYear);
            $amount = $own ? max(0.0, -(float) $own->calculation['net_income']) : $manual->get($lossYear)->amount;
            if ($amount <= 0) {
                return null;
            }
            $used = ($own ? 0.0 : $manual->get($lossYear)->used_before)
                + $posted->sum(fn (TaxCorporateYear $row): float => (float) collect($row->calculation['losses'])->where('year', $lossYear)->sum('used'));

            return ['year' => $lossYear, 'amount' => $amount, 'used_before' => round($used, 2) + 0.0, 'available' => max(0.0, round($amount - $used, 2)), 'origin' => $own ? 'posted' : 'manual'];
        })->filter()->values()->all();
    }

    /** @return array<string,mixed> status posting dan setoran PPh 29 */
    private function state(int $year, TaxCorporateYear $record, array $figures): array
    {
        $posted = $record->isPosted();
        $payments = $this->taxPayments->of(TaxPayment::PPH_29, (string) $year);
        $paid = round((float) $payments->sum('amount'), 2) + 0.0;
        $payable = $posted ? (float) $record->payable_amount : null;
        $due = max(0.0, $payable ?? 0.0);

        return [
            'status' => match (true) {
                $posted && $payable < 0 => 'overpaid',
                $posted && $due === 0.0 => 'nil',
                $posted => $paid >= $due ? 'paid' : ($paid > 0 ? 'partial' : 'posted'),
                "{$year}-12-31" >= now()->toDateString() => 'running',
                default => 'ready',
            },
            'posted_tax' => $posted ? $record->tax_amount : null,
            'posted_payable' => $payable,
            // Transaksi atau isian yang berubah setelah diposting.
            'tax_difference' => $posted ? round($figures['tariff']['tax'] - $record->tax_amount, 2) + 0.0 : 0.0,
            'difference' => $posted ? round($figures['payable'] - $payable, 2) + 0.0 : 0.0,
            'paid' => $paid,
            'remaining' => $posted ? max(0.0, round($due - $paid, 2)) : 0.0,
            'excess_paid' => $posted ? max(0.0, round($paid - $due, 2)) : 0.0,
            'due_date' => $this->dueDate($year),
            'journal_entry_id' => $record->journal_entry_id,
            'payments' => $payments->map($this->taxPayments->payload(...))->values()->all(),
        ];
    }

    /** PPh 29 dilunasi sebelum SPT Tahunan dilaporkan, paling lambat akhir bulan keempat (UU PPh Pasal 29). */
    private function dueDate(int $year): ?string
    {
        $months = $this->catalog->on(($year + 1).'-01-01')->firstWhere('code', 'spt_tahunan.corporate')?->value;

        return $months === null ? null : $this->catalog->workday(Carbon::create($year + 1, (int) $months)->endOfMonth());
    }

    /** @param  array<string,mixed>  $figures */
    private function write(TaxCorporateYear $record, array $figures): void
    {
        $this->guardLock("{$record->year}-12-31");
        $record->update([
            'status' => TaxCorporateYear::POSTED,
            'tax_amount' => $figures['tariff']['tax'],
            'payable_amount' => $figures['payable'],
            'calculation' => $figures,
            'journal_entry_id' => $this->journal($record, $figures),
            'posted_by' => auth()->id(),
            'posted_at' => now(),
        ]);
    }

    /**
     * Beban PPh Badan melawan pajak yang sudah dibayar di muka; kekurangannya menjadi Hutang PPh 29. Bila pajaknya lebih
     * kecil dari yang sudah dibayar, kelebihannya tetap di akun dibayar di muka sampai dikembalikan kantor pajak.
     */
    private function journal(TaxCorporateYear $record, array $figures): ?int
    {
        $tax = $left = $figures['tariff']['tax'];
        if ($tax <= 0) {
            return null;
        }
        $description = "PPh Badan tahun {$record->year}";
        $lines = [['account_id' => $this->accounts->id(AccountMappingKey::TAX_CORPORATE_TAX_EXPENSE), 'description' => $description, 'debit' => $tax, 'credit' => 0]];
        $prepaid = collect($figures['credits'])->push(['account_id' => null, 'code' => 'pph_25', 'amount' => $figures['installments_paid'], 'description' => 'Angsuran PPh 25']);
        foreach ($prepaid as $credit) {
            $used = round(min($left, $credit['amount']), 2);
            if ($used > 0) {
                $account = $credit['account_id'] ?? $this->accounts->id($credit['code'] === 'pph_25' ? AccountMappingKey::TAX_PPH25_PREPAID : AccountMappingKey::TAX_PPH23_PREPAID);
                $lines[] = ['account_id' => $account, 'description' => "{$description}: {$credit['description']}", 'debit' => 0, 'credit' => $used];
                $left = round($left - $used, 2);
            }
        }
        if ($left > 0) {
            $lines[] = ['account_id' => $this->accounts->id(AccountMappingKey::TAX_PPH29_PAYABLE), 'description' => "{$description}: kurang bayar (PPh 29)", 'debit' => 0, 'credit' => $left];
        }

        return (int) $this->journals->create(
            ['source_type' => self::JOURNAL, 'source_id' => $record->id, 'source_number' => 'PPH-BADAN-'.$record->year, 'source_module' => 'tax', 'journal_date' => "{$record->year}-12-31", 'description' => $description],
            array_map(fn (array $line, int $index): array => $line + ['line_order' => $index + 1], $lines, array_keys($lines)),
        )->id;
    }

    private function voidJournal(TaxCorporateYear $record, string $reason): void
    {
        if ($record->journal_entry_id !== null) {
            $this->voidEffects->voidJournalById($record->journal_entry_id, $reason);
        }
    }

    private function paid(string $type, string $period): float
    {
        return round((float) $this->taxPayments->of($type, $period)->sum('amount'), 2) + 0.0;
    }

    private function problem(TaxProfile $profile): ?string
    {
        return match (true) {
            $profile->entity_type === null || $profile->income_tax_scheme === null => 'profile_incomplete',
            $profile->entity_type === 'individual' => 'individual',
            $profile->income_tax_scheme === 'final' => 'final_scheme',
            default => null,
        };
    }

    private function assertReady(int $year): void
    {
        if ($problem = $this->problem($this->profiles->profile())) {
            throw $this->notReady($problem);
        }
        if ("{$year}-12-31" >= now()->toDateString()) {
            throw ApiException::make('TAX_PERIOD_NOT_FINISHED', "Tahun {$year} belum selesai, jadi labanya masih bisa berubah. Posting setelah tahun berganti.", 422);
        }
    }

    private function notReady(string $problem): ApiException
    {
        return ApiException::make('TAX_PROFILE_NOT_READY', match ($problem) {
            'final_scheme' => 'Skema PPh di Profil Pajak adalah PPh final. Ubah dulu bila memang memakai tarif umum.',
            'individual' => 'PPh Badan hanya untuk badan usaha. Pajak orang pribadi dengan tarif umum belum bisa dihitung di Finlite.',
            default => 'Isi bentuk usaha dan skema PPh di Profil Pajak dulu.',
        }, 422);
    }

    private function assertPosted(TaxCorporateYear $record): void
    {
        if (! $record->isPosted()) {
            throw ApiException::make('TAX_NOT_POSTED', 'PPh Badan tahun ini belum diposting.', 409);
        }
    }

    /** Tanggal jurnalnya ditentukan sistem, jadi hanya kunci periode dan tahun buku yang menolaknya. */
    private function guardLock(string $date): void
    {
        $company = $this->tenantContext->company() ?? throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        if ($denial = $this->dateGuard->lockDenialForCompany($company, $date)) {
            $denial = $denial->toArray();
            throw ApiException::make((string) $denial['code'], $denial['code'] === 'FISCAL_YEAR_CLOSED'
                ? 'Tahun buku ini sudah ditutup, sedangkan jurnal PPh Badan bertanggal 31 Desember. Buka kembali tahun bukunya, posting PPh Badan, lalu tutup lagi.'
                : (string) $denial['message'], 422, (array) $denial['reasons'], (array) $denial['meta']);
        }
    }

    private function record(int $year): TaxCorporateYear
    {
        return TaxCorporateYear::query()->where('year', $year)->first() ?? new TaxCorporateYear(['year' => $year]);
    }

    /** Satu tahun dikerjakan satu orang pada satu waktu, supaya tidak diposting atau disetor dua kali. */
    private function locked(int $year, Closure $work): void
    {
        TaxCorporateYear::query()->createOrFirst(['year' => $year]);
        DB::connection('tenant')->transaction(fn () => $work(TaxCorporateYear::query()->where('year', $year)->lockForUpdate()->firstOrFail()));
    }

    /** @param  array<string,mixed>  $values */
    private function log(string $action, string $message, string $record, array $values): void
    {
        $this->audit->logSuccess([
            'event' => 'tax.corporate.'.$action, 'module' => 'tax', 'action' => $action, 'message' => $message,
            'record_type' => 'tax_corporate', 'record_id' => $record, 'record_number' => $record, 'user_id' => auth()->id(), 'new_values' => $values,
        ]);
    }
}
