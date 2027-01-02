<?php

namespace App\Modules\Tax\Services;

use App\Modules\Journal\Services\SystemJournalBuilder;
use App\Modules\Tax\Models\TaxPayment;
use App\Modules\Tax\Models\TaxProfile;
use App\Modules\Tax\Models\TaxRevenueAccount;
use App\Modules\Tax\Models\TaxUmkmMonth;
use App\Modules\Tax\Models\TaxUmkmYear;
use App\Shared\AccountMapping\AccountMappingKey;
use App\Shared\Audit\AuditLogService;
use App\Shared\Exceptions\ApiException;
use App\Shared\Tenant\TenantContext;
use App\Shared\TransactionLifecycle\TransactionDateGuardService;
use App\Shared\TransactionLifecycle\TransactionPolicyResult;
use App\Shared\TransactionLifecycle\TransactionVoidEffectService;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * PPh final UMKM 0,5% per bulan: hitung dari buku besar, posting utang pajaknya, lalu catat setorannya.
 *
 * Hitungan selalu dibaca ulang dari jurnal. Bulan yang sudah diposting menyimpan hitungannya sendiri, jadi faktur
 * yang berubah sesudah itu tampil sebagai selisih dan baru dipakai setelah pengguna menekan "Hitung ulang".
 */
class UmkmTaxService
{
    private const JOURNAL = 'tax_umkm';

    public function __construct(
        private readonly TaxProfileService $profiles,
        private readonly UmkmTurnoverService $turnover,
        private readonly UmkmTaxCalculator $calculator,
        private readonly UmkmEligibility $eligibility,
        private readonly SystemJournalBuilder $journals,
        private readonly TaxAccounts $accounts,
        private readonly TaxPaymentService $taxPayments,
        private readonly WithholdingService $withholdings,
        private readonly TransactionDateGuardService $dateGuard,
        private readonly TransactionVoidEffectService $voidEffects,
        private readonly TenantContext $tenantContext,
        private readonly AuditLogService $audit,
    ) {}

    /** @return array<string,mixed> */
    public function year(int $year): array
    {
        $profile = $this->profiles->profile();
        $settings = $this->settings($year);
        $months = $this->months($year, $this->turnover->monthly($year), $settings, $profile);
        $recorded = $this->recordedTurnover($year - 1);
        $previous = $settings->previous_year_turnover ?? ($recorded > 0 ? $recorded : null);
        $current = $this->recordedTurnover($year);

        return [
            'year' => $year,
            'problem' => $this->problem($profile),
            'previous_year_turnover' => $settings->previous_year_turnover,
            'recorded_previous_year_turnover' => $recorded,
            'deduct_returns' => $settings->deduct_returns,
            'checks' => $this->problem($profile) === null ? $this->eligibility->check($profile, $year, $previous, $current) : [],
            'months' => array_values($months),
            'totals' => array_map(fn (string $key): float => round(array_sum(array_column($months, $key)), 2) + 0.0, [
                'turnover' => 'turnover', 'taxable' => 'taxable', 'tax' => 'tax', 'withheld_tax' => 'withheld_tax', 'due' => 'due', 'paid' => 'paid',
            ]),
            'accounts' => $this->turnover->accounts()->sortBy('code')->values()->all(),
        ];
    }

    /** @return list<array<string,mixed>> bulan yang ada pajak atau setorannya, untuk Kalender Pajak */
    public function obligations(int $year): array
    {
        $profile = $this->profiles->profile();
        if ($this->problem($profile) !== null) {
            return [];
        }

        return array_values(array_filter(
            $this->months($year, $this->turnover->monthly($year), $this->settings($year), $profile),
            fn (array $month): bool => $month['due'] > 0 || $month['posted_due'] !== null || $month['paid'] > 0,
        ));
    }

    /** @return array<string,mixed> */
    public function month(string $period): array
    {
        $year = (int) substr($period, 0, 4);
        $profile = $this->profiles->profile();
        $settings = $this->settings($year);
        $record = TaxUmkmMonth::query()->where('period', $period)->first() ?? new TaxUmkmMonth(['period' => $period]);
        $summary = $this->months($year, $this->turnover->monthly($year), $settings, $profile)[$period];

        return [
            ...$summary,
            'problem' => $this->problem($profile),
            'deduct_returns' => $settings->deduct_returns,
            'breakdown' => $this->turnover->breakdown($period),
            'outside_turnover' => $record->outside_turnover,
            'excluded_turnover' => $record->excluded_turnover,
            'withheld_manual' => $record->withheld_tax,
            'note' => $record->note,
            'notes' => $this->monthNotes($period),
            'rules' => array_values(array_map(
                fn ($rule): array => ['name' => $rule->name, 'value' => $rule->value, 'unit' => $rule->unit, 'source' => $rule->source, 'effective_from' => $rule->effective_from->toDateString(), 'reviewed_at' => $rule->reviewed_at?->toDateString()],
                array_intersect_key($this->calculator->rules($period), array_flip($summary['free_limit'] === null ? ['rate', 'due_day'] : ['rate', 'free_turnover', 'due_day'])),
            )),
            'posted_calculation' => $record->isPosted() ? $record->calculation : null,
            'journal_entry_id' => $record->journal_entry_id,
            'payments' => $this->payments($period)->map($this->taxPayments->payload(...))->values()->all(),
        ];
    }

    /** @param  array{previous_year_turnover:?float,deduct_returns:bool}  $data */
    public function saveYear(int $year, array $data): void
    {
        TaxUmkmYear::query()->updateOrCreate(['year' => $year], $data);
        $this->log('updated', "Pengaturan PPh final UMKM {$year} diubah.", (string) $year, $data);
    }

    /** @param  array<int,array{account_id:int,treatment:string}>  $choices */
    public function saveAccounts(array $choices): void
    {
        DB::connection('tenant')->transaction(fn () => $this->turnover->saveAccounts($choices));
        $this->log('updated', 'Perlakuan akun pendapatan untuk PPh final UMKM diubah.', 'accounts', ['accounts' => $choices]);
    }

    /** @param  array{outside_turnover:float,excluded_turnover:float,withheld_tax:float,note:?string}  $data */
    public function saveMonth(string $period, array $data): void
    {
        TaxUmkmMonth::query()->updateOrCreate(['period' => $period], $data);
        $this->log('updated', "Isian tambahan PPh final UMKM {$period} diubah.", $period, $data);
    }

    public function post(string $period): void
    {
        $this->assertReady($period);
        $this->locked($period, function (TaxUmkmMonth $record) use ($period): void {
            if ($record->isPosted()) {
                throw ApiException::make('TAX_ALREADY_POSTED', 'PPh final bulan ini sudah diposting.', 409);
            }
            if ($record->isSettled()) {
                throw ApiException::make('TAX_ALREADY_SETTLED', 'Bulan ini ditandai sudah dibayar di luar menu Pajak. Hapus tandanya dulu bila ingin memposting.', 409);
            }
            $summary = $this->current($period);
            if ($summary['due'] <= 0) {
                throw ApiException::make('TAX_NOTHING_DUE', 'Tidak ada PPh final yang perlu disetor untuk bulan ini, jadi tidak ada yang diposting.', 422);
            }
            $this->write($record, $summary);
            $this->log('posted', "PPh final UMKM {$period} diposting.", $period, ['due' => $summary['due']]);
        });
    }

    /**
     * Tandai bulan yang pajaknya sudah dibayar dan dijurnal sebelum memakai menu ini. Tidak membuat jurnal, jadi tetap
     * bisa dipakai setelah tahun bukunya ditutup. Jumlah kosong menghapus tandanya.
     *
     * @param  list<array{period:string,amount:?float,note:?string}>  $months
     */
    public function settle(int $year, array $months): void
    {
        $this->assertProfile();
        $figures = $this->months($year, $this->turnover->monthly($year), $this->settings($year), $this->profiles->profile());
        DB::connection('tenant')->transaction(function () use ($months, $figures): void {
            foreach (collect($months)->sortBy('period') as $month) {
                $this->locked($month['period'], fn (TaxUmkmMonth $record) => $this->settleMonth($record, $month, $figures[$month['period']]));
            }
        });
    }

    /**
     * @param  array{period:string,amount:?float,note:?string}  $month
     * @param  array<string,mixed>  $figures
     */
    private function settleMonth(TaxUmkmMonth $record, array $month, array $figures): void
    {
        $period = $record->period;
        if ($record->isPosted()) {
            throw ApiException::make('TAX_ALREADY_POSTED', "PPh final {$period} sudah diposting, jadi setorannya dicatat di halaman bulannya.", 409);
        }
        if ($month['amount'] === null) {
            if ($record->isSettled()) {
                $this->reopen($record);
                $this->log('unsettled', "Tanda sudah dibayar PPh final UMKM {$period} dihapus.", $period, []);
            }

            return;
        }
        $this->assertFinished($period);
        if ($figures['due'] <= 0 && ! $record->isSettled()) {
            throw ApiException::make('TAX_NOTHING_DUE', "Tidak ada PPh final yang perlu disetor untuk {$period}, jadi tidak perlu ditandai.", 422);
        }
        $record->update(['status' => TaxUmkmMonth::SETTLED, 'due_amount' => $month['amount'], 'settled_note' => $month['note']]);
        $this->log('settled', "PPh final UMKM {$period} ditandai sudah dibayar di luar menu Pajak.", $period, ['amount' => $month['amount'], 'note' => $month['note']]);
    }

    /** Ganti hitungan bulan yang sudah diposting dengan angka buku besar terbaru. Setorannya tetap tercatat. */
    public function recalculate(string $period): void
    {
        $this->assertReady($period);
        $this->locked($period, function (TaxUmkmMonth $record) use ($period): void {
            $this->assertPosted($record);
            $before = $record->due_amount;
            $summary = $this->current($period);
            $this->guardLock($this->endOf($period));
            $this->voidEffects->voidJournalById($record->journal_entry_id, 'Hitung ulang PPh final UMKM '.$period);
            if ($summary['due'] <= 0 && $this->payments($period)->isEmpty()) {
                $this->reopen($record);
            } else {
                $this->write($record, $summary);
            }
            $this->log('recalculated', "PPh final UMKM {$period} dihitung ulang.", $period, ['before' => $before, 'after' => $summary['due']]);
        });
    }

    public function void(string $period, string $reason): void
    {
        $this->locked($period, function (TaxUmkmMonth $record) use ($period, $reason): void {
            $this->assertPosted($record);
            if ($this->payments($period)->isNotEmpty()) {
                throw ApiException::make('TAX_HAS_PAYMENTS', 'Bulan ini sudah ada setorannya. Batalkan catatan setorannya dulu.', 409);
            }
            $this->guardLock($this->endOf($period));
            $this->voidEffects->voidJournalById($record->journal_entry_id, $reason);
            $this->reopen($record);
            $this->log('voided', "Posting PPh final UMKM {$period} dibatalkan.", $period, ['reason' => $reason]);
        });
    }

    /** @param  array{payment_date:string,amount:float,cash_bank_account_id:int,billing_code:?string,ntpn:?string,note:?string}  $data */
    public function pay(string $period, array $data): void
    {
        $this->locked($period, function (TaxUmkmMonth $record) use ($period, $data): void {
            $this->assertPosted($record);
            $remaining = round((float) $record->due_amount - (float) $this->payments($period)->sum('amount'), 2);
            $payment = $this->taxPayments->pay(TaxPayment::PPH_FINAL_UMKM, $period, $remaining, 'PPh final UMKM', AccountMappingKey::TAX_PPH_FINAL_PAYABLE, $data);
            $this->log('paid', "Setoran PPh final UMKM {$period} dicatat.", $period, ['amount' => $data['amount'], 'payment_id' => $payment->id]);
        });
    }

    public function voidPayment(int $paymentId, string $reason): string
    {
        $payment = TaxPayment::query()->where('tax_type', TaxPayment::PPH_FINAL_UMKM)->findOrFail($paymentId);
        $this->locked($payment->period, function () use ($payment, $reason): void {
            $this->taxPayments->void($payment, $reason);
            $this->log('payment_voided', "Setoran PPh final UMKM {$payment->period} dibatalkan.", $payment->period, ['reason' => $reason, 'payment_id' => $payment->id]);
        });

        return $payment->period;
    }

    /**
     * @param  array<string,array<string,float>>  $ledger
     * @return array<string,array<string,mixed>>
     */
    private function months(int $year, array $ledger, TaxUmkmYear $settings, TaxProfile $profile): array
    {
        $records = TaxUmkmMonth::query()->where('period', 'like', $year.'-%')->get()->keyBy('period');
        $paid = TaxPayment::query()->where('tax_type', TaxPayment::PPH_FINAL_UMKM)->where('status', 'posted')->where('period', 'like', $year.'-%')
            ->selectRaw('period, SUM(amount) as total')->groupBy('period')->pluck('total', 'period');

        // Potongan 0,5% dari pelanggan yang dicatat di Penerimaan Penjualan, ditambah isian pengguna.
        $received = $this->withholdings->receivedFinalByMonth($year);
        $input = [];
        foreach ($ledger as $period => $lines) {
            $record = $records->get($period);
            $input[$period] = [
                'turnover' => $lines[TaxRevenueAccount::TURNOVER] + ($settings->deduct_returns ? $lines[TaxRevenueAccount::RETURNS] : 0.0)
                    + ($record->outside_turnover ?? 0.0) - ($record->excluded_turnover ?? 0.0),
                'withheld_tax' => ($record->withheld_tax ?? 0.0) + ($received[$period] ?? 0.0),
            ];
        }

        $now = now()->format('Y-m');
        $result = [];
        foreach ($this->calculator->year($input, $profile->entity_type) as $period => $figures) {
            $record = $records->get($period);
            $posted = $record?->isPosted() ?? false;
            $settled = $record?->isSettled() ?? false;
            $total = $settled ? (float) $record->due_amount : round((float) ($paid[$period] ?? 0), 2);
            $due = $posted ? (float) $record->due_amount : null;
            $result[$period] = [
                'period' => $period,
                ...$figures,
                'withheld_recorded' => $received[$period] ?? 0.0,
                'opening_revenue' => $ledger[$period][UmkmTurnoverService::OPENING],
                'due_date' => $this->calculator->dueDate($period),
                'status' => match (true) {
                    $posted && $total >= $due => 'paid',
                    $posted => $total > 0 ? 'partial' : 'posted',
                    $settled => 'settled',
                    $period > $now => 'future',
                    $period === $now => 'running',
                    $figures['due'] > 0 => 'ready',
                    default => 'nil',
                },
                'posted_due' => $due,
                // Transaksi atau isian yang berubah setelah diposting.
                'difference' => $posted ? round($figures['due'] - $due, 2) + 0.0 : 0.0,
                'paid' => $total,
                'remaining' => $posted ? max(0.0, round($due - $total, 2)) : 0.0,
                'settled_note' => $settled ? $record->settled_note : null,
                // Hitungan Finlite dikurangi yang dibayar di luar menu ini. Positif = kurang bayar.
                'settled_gap' => $settled ? round($figures['due'] - $total, 2) + 0.0 : 0.0,
                'overpaid' => $posted ? max(0.0, round($total - $due, 2)) : 0.0,
            ];
        }

        return $result;
    }

    /** @return array<string,mixed> */
    private function current(string $period): array
    {
        $year = (int) substr($period, 0, 4);

        return $this->months($year, $this->turnover->monthly($year), $this->settings($year), $this->profiles->profile())[$period];
    }

    /** @param  array<string,mixed>  $summary */
    private function write(TaxUmkmMonth $record, array $summary): void
    {
        $date = $this->endOf($record->period);
        $this->guardLock($date);
        $keys = ['turnover', 'cumulative_before', 'cumulative', 'free_limit', 'free_used', 'taxable', 'rate', 'tax', 'withheld_tax', 'due'];
        $record->update([
            'status' => TaxUmkmMonth::POSTED,
            'due_amount' => $summary['due'],
            'calculation' => array_intersect_key($summary, array_flip($keys)),
            'journal_entry_id' => $summary['due'] > 0
                ? $this->journal(self::JOURNAL, $record->id, 'PPH-FINAL-'.$record->period, $date, 'PPh final UMKM '.$record->period, $this->accounts->id(AccountMappingKey::TAX_PPH_FINAL_EXPENSE), $this->accounts->id(AccountMappingKey::TAX_PPH_FINAL_PAYABLE), $summary['due'])
                : null,
            'posted_by' => auth()->id(),
            'posted_at' => now(),
        ]);
    }

    private function reopen(TaxUmkmMonth $record): void
    {
        $record->update(['status' => TaxUmkmMonth::OPEN, 'due_amount' => null, 'settled_note' => null, 'calculation' => null, 'journal_entry_id' => null, 'posted_by' => null, 'posted_at' => null]);
    }

    private function journal(string $type, int $id, ?string $number, string $date, string $description, int $debit, int $credit, float $amount): int
    {
        return (int) $this->journals->create(
            ['source_type' => $type, 'source_id' => $id, 'source_number' => $number, 'source_module' => 'tax', 'journal_date' => $date, 'description' => $description],
            [
                ['account_id' => $debit, 'description' => $description, 'debit' => $amount, 'credit' => 0, 'line_order' => 1],
                ['account_id' => $credit, 'description' => $description, 'debit' => 0, 'credit' => $amount, 'line_order' => 2],
            ],
        )->id;
    }

    /** @return list<array{key:string,text:string}> */
    private function monthNotes(string $period): array
    {
        [$start, $end] = ["{$period}-01", $this->endOf($period)];
        $db = DB::connection('tenant');
        $drafts = $db->table('sales_invoices')->whereIn('status', ['draft', 'approved'])->whereDate('invoice_date', '>=', $start)->whereDate('invoice_date', '<=', $end)->count();
        $lpg = (float) $db->table('sales_invoice_lines as l')->join('sales_invoices as i', 'i.id', '=', 'l.sales_invoice_id')->whereNotNull('l.tax_reference_price')
            ->whereNotIn('i.status', ['draft', 'approved', 'void', 'cancelled'])->whereDate('i.invoice_date', '>=', $start)->whereDate('i.invoice_date', '<=', $end)->sum('l.gross_amount');
        $notes = [];
        if ($drafts > 0) {
            $notes[] = ['key' => 'drafts', 'text' => "Masih ada {$drafts} faktur penjualan bulan ini yang belum diposting, jadi omzetnya belum ikut dihitung."];
        }
        if ($lpg > 0) {
            $notes[] = ['key' => 'lpg', 'text' => 'Ada penjualan LPG 3 kg sebesar Rp'.number_format($lpg, 0, ',', '.').'. PPh agen LPG 3 kg sudah dipungut Pertamina saat pembelian dan bersifat final, jadi sebagian atau seluruh penjualan ini mungkin tidak kena 0,5% lagi. Aturan untuk selisih harga di atas HJE belum jelas. Tanyakan ke konsultan pajak, lalu isi bagian yang tidak kena di "Omzet yang tidak kena 0,5%".'];
        }

        return $notes;
    }

    private function problem(TaxProfile $profile): ?string
    {
        return match (true) {
            $profile->entity_type === null || $profile->income_tax_scheme === null => 'profile_incomplete',
            $profile->income_tax_scheme !== 'final' => 'general_scheme',
            default => null,
        };
    }

    private function assertReady(string $period): void
    {
        $this->assertProfile();
        $this->assertFinished($period);
    }

    private function assertProfile(): void
    {
        $problem = $this->problem($this->profiles->profile());
        if ($problem !== null) {
            throw ApiException::make('TAX_PROFILE_NOT_READY', $problem === 'general_scheme'
                ? 'Skema PPh di Profil Pajak adalah tarif umum. Ubah dulu bila memang memakai PPh final UMKM.'
                : 'Isi bentuk usaha dan skema PPh di Profil Pajak dulu.', 422);
        }
    }

    private function assertFinished(string $period): void
    {
        if ($period >= now()->format('Y-m')) {
            throw ApiException::make('TAX_PERIOD_NOT_FINISHED', 'Bulan ini belum selesai, jadi omzetnya masih bisa bertambah. Lakukan setelah bulan berganti.', 422);
        }
    }

    private function assertPosted(TaxUmkmMonth $record): void
    {
        if (! $record->isPosted()) {
            throw ApiException::make('TAX_NOT_POSTED', 'PPh final bulan ini belum diposting.', 409);
        }
    }

    /** Tanggal akhir bulan ditentukan sistem, jadi hanya kunci periode yang menolaknya. */
    private function guardLock(string $date): void
    {
        $company = $this->tenantContext->company() ?? throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        if ($denial = $this->dateGuard->lockDenialForCompany($company, $date)) {
            $this->guard($denial);
        }
    }

    private function guard(TransactionPolicyResult $result): void
    {
        if ($result->denied()) {
            $denial = $result->toArray();
            throw ApiException::make((string) $denial['code'], (string) $denial['message'], 422, (array) $denial['reasons'], (array) $denial['meta']);
        }
    }

    private function settings(int $year): TaxUmkmYear
    {
        return TaxUmkmYear::query()->where('year', $year)->first() ?? new TaxUmkmYear(['year' => $year]);
    }

    /** Omzet setahun untuk batas Rp4,8 miliar: yang sudah kena PPh final lain ikut dihitung (PP 20/2026 Pasal 58 ayat 1). */
    private function recordedTurnover(int $year): float
    {
        $ledger = $this->turnover->monthly($year);
        $extra = TaxUmkmMonth::query()->where('period', 'like', $year.'-%')->sum('outside_turnover');

        return round(array_sum(array_column($ledger, TaxRevenueAccount::TURNOVER)) + array_sum(array_column($ledger, TaxRevenueAccount::OTHER_FINAL)) + (float) $extra, 2) + 0.0;
    }

    /** @return Collection<int,TaxPayment> */
    private function payments(string $period): Collection
    {
        return $this->taxPayments->of(TaxPayment::PPH_FINAL_UMKM, $period);
    }

    private function endOf(string $period): string
    {
        return Carbon::parse("{$period}-01")->endOfMonth()->toDateString();
    }

    /** Satu bulan dikerjakan satu orang pada satu waktu, supaya tidak diposting atau disetor dua kali. */
    private function locked(string $period, Closure $work): void
    {
        TaxUmkmMonth::query()->createOrFirst(['period' => $period]);
        DB::connection('tenant')->transaction(fn () => $work(TaxUmkmMonth::query()->where('period', $period)->lockForUpdate()->firstOrFail()));
    }

    /** @param  array<string,mixed>  $values */
    private function log(string $action, string $message, string $record, array $values): void
    {
        $this->audit->logSuccess([
            'event' => 'tax.umkm.'.$action, 'module' => 'tax', 'action' => $action, 'message' => $message,
            'record_type' => 'tax_umkm', 'record_id' => $record, 'record_number' => $record, 'user_id' => auth()->id(), 'new_values' => $values,
        ]);
    }
}
