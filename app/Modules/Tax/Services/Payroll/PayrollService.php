<?php

namespace App\Modules\Tax\Services\Payroll;

use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\Tax\Models\TaxEmployee;
use App\Modules\Tax\Models\TaxPayment;
use App\Modules\Tax\Models\TaxPayrollLine;
use App\Modules\Tax\Models\TaxPayrollMonth;
use App\Modules\Tax\Services\TaxPaymentService;
use App\Modules\Tax\Services\TaxRuleCatalog;
use App\Shared\AccountMapping\AccountMappingKey;
use App\Shared\Audit\AuditLogService;
use App\Shared\Exceptions\ApiException;
use App\Shared\Tenant\TenantContext;
use App\Shared\TransactionLifecycle\TransactionDateGuardService;
use App\Shared\TransactionLifecycle\TransactionVoidEffectService;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** PPh 21 per bulan: isi gaji, posting jurnalnya, lalu catat setoran pajaknya. */
class PayrollService
{
    public function __construct(
        private readonly PayrollLedger $ledger,
        private readonly PayrollEmployeeService $employees,
        private readonly PayrollJournalService $journals,
        private readonly PayrollNotes $notes,
        private readonly TaxPaymentService $payments,
        private readonly TaxRuleCatalog $catalog,
        private readonly TransactionDateGuardService $dateGuard,
        private readonly TransactionVoidEffectService $voidEffects,
        private readonly TenantContext $tenantContext,
        private readonly AuditLogService $audit,
    ) {}

    /** @return array<string,mixed> */
    public function year(int $year): array
    {
        $data = $this->ledger->year($year);
        $deposits = $this->deposits($year, $data);
        $totals = [];
        foreach ($data['rows'] as $rows) {
            foreach ($rows as $id => $row) {
                $totals[$id] ??= ['gross' => 0.0, 'tax' => 0.0];
                $totals[$id]['gross'] = round($totals[$id]['gross'] + $row['gross'], 2);
                $totals[$id]['tax'] = round($totals[$id]['tax'] + $row['tax'], 2);
            }
        }

        return [
            'year' => $year,
            'months' => array_map(fn (string $period): array => $this->summary($period, $data, $deposits), $this->periods($year)),
            'employees' => array_map(fn (array $employee): array => $employee + ($totals[$employee['id']] ?? ['gross' => 0.0, 'tax' => 0.0]), $this->employees->list($year)),
            'object_codes' => collect((array) config('payroll_tax.non_employee'))->map(fn (string $label, string $code): array => ['code' => $code, 'label' => $label])->values()->all(),
            'ptkp' => array_map(fn (string $status): array => ['status' => $status, 'category' => PayrollRuleSet::category($status), 'amount' => $this->ledger->rules("{$year}-12")->ptkp($status)], TaxEmployee::PTKP),
        ];
    }

    /** @return array<string,mixed> */
    public function month(string $period): array
    {
        $year = (int) substr($period, 0, 4);
        $data = $this->ledger->year($year);
        $deposits = $this->deposits($year, $data);
        $record = $data['months']->get($period);
        $rows = $data['rows'][$period] ?? [];
        $summary = $this->summary($period, $data, $deposits);
        $missing = $this->ledger->employees()->filter(fn (TaxEmployee $employee): bool => ! isset($rows[$employee->id]) && $employee->worksIn($period));
        $drafts = $this->earlierDrafts($period, $data);

        return [
            ...$summary,
            'rows' => array_map(fn (array $row): array => $this->rowPayload($row, $year), array_values($rows)),
            'available' => $missing->map(fn (TaxEmployee $employee): array => ['id' => $employee->id, 'name' => $employee->contact->name, 'kind' => $employee->kind, 'position' => $employee->position])->values()->all(),
            'earlier_drafts' => $drafts,
            'can_copy' => TaxPayrollLine::query()->whereHas('month', fn ($query) => $query->where('period', $this->previous($period)))->exists(),
            'journal_mode' => $record?->journal_mode, 'journal_date' => $record?->journal_date?->toDateString(), 'journal_entry_id' => $record?->journal_entry_id,
            'last_journal' => $this->lastJournal($period),
            'credit_account_name' => $record?->credit_account_id ? ChartOfAccount::query()->find($record->credit_account_id)?->account_name : null,
            'checks' => $this->notes->month($period, $summary, $rows, $missing->where('kind', TaxEmployee::PERMANENT)->count(), $drafts),
            'rules' => $this->ledger->rules($period)->rules()->map(fn ($rule): array => ['name' => $rule->name, 'value' => $rule->value, 'unit' => $rule->unit, 'source' => $rule->source, 'effective_from' => $rule->effective_from->toDateString(), 'reviewed_at' => $rule->reviewed_at?->toDateString()])->all(),
            'payments' => $this->payments->of(TaxPayment::PPH_21, $period)->map($this->payments->payload(...))->values()->all(),
        ];
    }

    /** @return list<array<string,mixed>> bulan yang ada gajinya atau seharusnya ada, untuk Kalender Pajak */
    public function obligations(int $year): array
    {
        $first = TaxPayrollMonth::query()->has('lines')->min('period');
        if ($first === null) {
            return [];
        }
        $data = $this->ledger->year($year);
        $deposits = $this->deposits($year, $data);
        $permanent = $this->ledger->employees()->where('kind', TaxEmployee::PERMANENT);

        return collect($this->periods($year))->map(fn (string $period): array => $this->summary($period, $data, $deposits))
            ->filter(fn (array $month): bool => $month['people'] > 0 || $month['paid'] > 0
                // Gaji pegawai tetap rutin, jadi bulan yang masih kosong ikut diingatkan.
                || ($month['period'] >= $first && $month['period'] < now()->format('Y-m') && $permanent->contains(fn (TaxEmployee $employee): bool => $employee->worksIn($month['period']))))
            ->values()->all();
    }

    /**
     * Pegawai tetap yang gaji setahunnya belum lengkap sampai bulan lalu, dihitung dengan gaji sebelum memakai Finlite.
     *
     * @return array{employees:int,incomplete:int}
     */
    public function completeness(int $year): array
    {
        $employees = $this->ledger->employees();
        $until = min("{$year}-12", now()->subMonthNoOverflow()->format('Y-m'));
        $recorded = TaxPayrollLine::query()->whereHas('month', fn ($query) => $query->where('period', 'like', "{$year}-%")->where('period', '<=', $until))
            ->selectRaw('tax_employee_id, COUNT(*) as total')->groupBy('tax_employee_id')->pluck('total', 'tax_employee_id');
        $incomplete = $employees->where('kind', TaxEmployee::PERMANENT)->filter(function (TaxEmployee $employee) use ($year, $until, $recorded): bool {
            $worked = count(array_filter($this->periods($year), fn (string $period): bool => $period <= $until && $employee->worksIn($period)));

            return $worked > (int) ($recorded[$employee->id] ?? 0) + $employee->forYear($year)->outside_months;
        });

        return ['employees' => $employees->count(), 'incomplete' => $incomplete->count()];
    }

    /** @param  array<string,mixed>  $data */
    public function saveLine(string $period, int $employeeId, array $data): void
    {
        $this->draft($period, function (TaxPayrollMonth $month) use ($period, $employeeId, $data): void {
            $this->writeLine($month, TaxEmployee::query()->with('contact')->findOrFail($employeeId), $data);
            $this->log('line_saved', "Gaji {$period} diubah.", $period, ['employee_id' => $employeeId]);
        });
    }

    public function deleteLine(string $period, int $employeeId): void
    {
        $this->draft($period, function (TaxPayrollMonth $month) use ($period, $employeeId): void {
            $month->lines()->where('tax_employee_id', $employeeId)->firstOrFail()->delete();
            $this->log('line_deleted', "Satu orang dihapus dari daftar gaji {$period}.", $period, ['employee_id' => $employeeId]);
        });
    }

    /** Salin gaji rutin dari bulan sebelumnya untuk yang belum ada di bulan ini. Bonus dan hari kerja tidak ikut. */
    public function copyPrevious(string $period): int
    {
        return $this->draft($period, function (TaxPayrollMonth $month) use ($period): int {
            $present = $month->lines()->pluck('tax_employee_id')->flip();
            $employees = TaxEmployee::query()->with('contact')->whereIn('kind', [TaxEmployee::PERMANENT, TaxEmployee::MONTHLY])->get()->filter(fn (TaxEmployee $employee): bool => $employee->worksIn($period) && ! $present->has($employee->id))->keyBy('id');
            $lines = TaxPayrollLine::query()->whereHas('month', fn ($query) => $query->where('period', $this->previous($period)))->whereIn('tax_employee_id', $employees->keys())->get();
            foreach ($lines as $line) {
                $this->writeLine($month, $employees->get($line->tax_employee_id), ['bonus' => 0, 'days' => 0] + $line->only(TaxPayrollLine::AMOUNTS));
            }
            $this->log('copied', "Gaji {$period} disalin dari bulan sebelumnya.", $period, ['people' => $lines->count()]);

            return $lines->count();
        });
    }

    /** @param  array<int,array<string,mixed>>  $lines  per karyawan; yang tidak disebut tidak berubah */
    public function importLines(string $period, array $lines): void
    {
        $this->draft($period, function (TaxPayrollMonth $month) use ($period, $lines): void {
            $employees = TaxEmployee::query()->with('contact')->whereIn('id', array_keys($lines))->get()->keyBy('id');
            foreach ($lines as $employeeId => $data) {
                $this->writeLine($month, $employees->get($employeeId), $data);
            }
            $this->log('imported', "Gaji {$period} diimpor dari Excel.", $period, ['people' => count($lines)]);
        });
    }

    /** @param  array{journal_mode:string,credit_account_id:?int,journal_date:?string}  $data */
    public function post(string $period, array $data): void
    {
        $data['journal_date'] ??= $this->endOf($period);
        $this->locked($period, function (TaxPayrollMonth $month) use ($period, $data): void {
            if ($month->isPosted()) {
                throw ApiException::make('TAX_ALREADY_POSTED', 'Gaji bulan ini sudah diposting.', 409);
            }
            if ($period > now()->format('Y-m')) {
                throw ApiException::make('TAX_PERIOD_NOT_FINISHED', 'Bulan ini belum mulai, jadi gajinya belum bisa diposting.', 422);
            }
            $year = $this->ledger->year((int) substr($period, 0, 4));
            $rows = $year['rows'][$period];
            if ($rows === []) {
                throw ApiException::make('TAX_NOTHING_DUE', 'Belum ada gaji yang diisi untuk bulan ini.', 422);
            }
            if ($drafts = $this->earlierDrafts($period, $year)) {
                throw ApiException::make('TAX_EARLIER_DRAFTS', 'Posting dulu gaji bulan '.$this->notes->periodList($drafts).'. Pajak akhir tahun dihitung dari bulan-bulan sebelumnya.', 422);
            }
            if ($negative = collect($rows)->first(fn (array $row): bool => $row['net_pay'] < 0)) {
                throw ApiException::make('TAX_NEGATIVE_PAY', "Gaji bersih {$negative['employee']->contact->name} di bawah nol karena potongannya lebih besar dari gajinya. Perbaiki dulu.", 422);
            }
            $this->guardLock($data['journal_date']);
            foreach ($rows as $row) {
                $row['line']->update(['tax' => $row['tax'], 'tax_allowance' => $row['tax_allowance'], 'calculation' => Arr::except($row['result'], ['tax', 'tax_allowance'])]);
            }
            $month->update([
                ...$data, 'status' => TaxPayrollMonth::POSTED, 'tax_amount' => $this->sum($rows, 'tax'),
                'journal_entry_id' => $this->journals->create($month, $rows, $data), 'posted_by' => auth()->id(), 'posted_at' => now(),
            ]);
            $this->log('posted', "Gaji {$period} diposting.", $period, ['people' => count($rows), 'journal_mode' => $data['journal_mode']]);
        });
    }

    /** Membuka lagi bulan yang sudah diposting. Setoran pajaknya tetap tercatat. */
    public function void(string $period, string $reason): void
    {
        $this->locked($period, function (TaxPayrollMonth $month) use ($period, $reason): void {
            $this->assertPosted($month);
            $ids = $month->lines()->pluck('tax_employee_id')->all();
            $later = TaxPayrollLine::query()->with('month')->whereIn('tax_employee_id', $ids)
                ->whereHas('month', fn ($query) => $query->where('status', TaxPayrollMonth::POSTED)->where('period', '>', $period)->where('period', 'like', substr($period, 0, 4).'-%'))->get()
                ->first(fn (TaxPayrollLine $line): bool => $line->calculation['method'] === 'final');
            if ($later) {
                throw ApiException::make('TAX_LATER_MONTH_POSTED', 'Pajak setahun sudah dihitung di '.$this->notes->periodName($later->month->period).' memakai gaji bulan ini. Batalkan posting bulan itu dulu.', 409);
            }
            $this->guardLock($month->journal_date->toDateString());
            if ($month->journal_entry_id !== null) {
                $this->voidEffects->voidJournalById($month->journal_entry_id, $reason);
            }
            $month->lines()->update(['tax' => null, 'tax_allowance' => null, 'calculation' => null]);
            $month->update(['status' => TaxPayrollMonth::OPEN, 'tax_amount' => null, 'journal_entry_id' => null, 'posted_by' => null, 'posted_at' => null]);
            $this->log('voided', "Posting gaji {$period} dibatalkan.", $period, ['reason' => $reason]);
        });
    }

    /** @param  array{payment_date:string,amount:float,cash_bank_account_id:int,billing_code:?string,ntpn:?string,note:?string}  $data */
    public function pay(string $period, array $data): void
    {
        $this->locked($period, function (TaxPayrollMonth $month) use ($period, $data): void {
            $this->assertPosted($month);
            $year = (int) substr($period, 0, 4);
            $ledger = $this->ledger->year($year);
            $remaining = $this->summary($period, $ledger, $this->deposits($year, $ledger))['remaining'];
            $payment = $this->payments->pay(TaxPayment::PPH_21, $period, $remaining, 'PPh 21', AccountMappingKey::TAX_PPH21_PAYABLE, $data);
            $this->log('paid', "Setoran PPh 21 {$period} dicatat.", $period, ['amount' => $data['amount'], 'payment_id' => $payment->id]);
        });
    }

    public function voidPayment(int $paymentId, string $reason): string
    {
        $payment = TaxPayment::query()->where('tax_type', TaxPayment::PPH_21)->findOrFail($paymentId);
        $this->locked($payment->period, function () use ($payment, $reason): void {
            $this->payments->void($payment, $reason);
            $this->log('payment_voided', "Setoran PPh 21 {$payment->period} dibatalkan.", $payment->period, ['reason' => $reason, 'payment_id' => $payment->id]);
        });

        return $payment->period;
    }

    /**
     * @param  array{months:mixed,rows:array<string,array<int,array<string,mixed>>>}  $data
     * @param  array<string,array{paid:float,credit:float}>  $deposits
     * @return array<string,mixed>
     */
    private function summary(string $period, array $data, array $deposits): array
    {
        $rows = $data['rows'][$period] ?? [];
        $posted = $data['months']->get($period)?->isPosted() ?? false;
        $tax = $this->sum($rows, 'tax');
        ['paid' => $paid, 'credit' => $credit] = $deposits[$period];
        $due = max(0.0, round($tax - $credit, 2));
        $day = $this->catalog->on($this->endOf($period))->firstWhere('code', 'pph_21.due_day')?->value;

        return [
            'period' => $period, 'people' => count($rows),
            ...array_map(fn (string $key): float => $this->sum($rows, $key), ['gross' => 'gross', 'cash' => 'cash', 'deductions' => 'deductions', 'net_pay' => 'net_pay', 'difference' => 'difference']),
            'tax' => $tax,
            // Kelebihan dari bulan sebelumnya yang mengurangi setoran bulan ini (PMK 168/2023 Pasal 21).
            'credit_used' => min($credit, max(0.0, $tax)), 'due' => $due,
            'due_date' => $day === null ? null : $this->catalog->dueDate($period, (int) $day),
            'paid' => $paid,
            'remaining' => $posted ? max(0.0, round($due - $paid, 2)) : 0.0,
            'credit_next' => $posted ? max(0.0, round($paid + $credit - $tax, 2)) : 0.0,
            'status' => match (true) {
                $rows === [] => 'empty', ! $posted => 'draft', $due <= 0 => 'nil', $paid >= $due => 'paid', $paid > 0 => 'partial', default => 'posted',
            },
        ];
    }

    /**
     * Setoran dan kelebihan dari bulan-bulan sebelumnya. Hanya bulan yang sudah diposting yang meneruskan kelebihan.
     *
     * @return array<string,array{paid:float,credit:float}>
     */
    private function deposits(int $year, array $data): array
    {
        $paid = TaxPayment::query()->where('tax_type', TaxPayment::PPH_21)->where('status', 'posted')->where('period', '<=', "{$year}-12")
            ->selectRaw('period, SUM(amount) as total')->groupBy('period')->pluck('total', 'period');
        $posted = TaxPayrollMonth::query()->where('status', TaxPayrollMonth::POSTED)->where('period', '<=', "{$year}-12")->pluck('tax_amount', 'period');
        $result = [];
        $credit = 0.0;
        foreach (collect([...$posted->keys(), ...$this->periods($year)])->unique()->sort() as $period) {
            $total = round((float) ($paid[$period] ?? 0), 2);
            $result[$period] = ['paid' => $total, 'credit' => $credit];
            if ($posted->has($period)) {
                $credit = max(0.0, round($total + $credit - $posted[$period], 2));
            }
        }

        return $result;
    }

    /** @return array<string,mixed> */
    private function rowPayload(array $row, int $year): array
    {
        $employee = $row['employee'];

        return [
            'employee_id' => $employee->id, 'name' => $employee->contact->name, 'position' => $employee->position,
            ...Arr::only($row, ['kind', 'ptkp_status', 'has_tax_id', 'tax_borne', 'gross', 'tax', 'tax_allowance', 'cash', 'deductions', 'net_pay', 'is_final', 'difference']),
            ...$row['inputs'],
            'calculation' => Arr::except($row['result'], ['person', 'tax', 'tax_allowance']),
            'issues' => $this->notes->row($row, $year),
        ];
    }

    /** Cara jurnal terakhir, supaya tidak dipilih ulang tiap bulan. */
    private function lastJournal(string $period): ?array
    {
        $last = TaxPayrollMonth::query()->where('status', TaxPayrollMonth::POSTED)->where('period', '<', $period)->orderByDesc('period')->first();
        $account = $last?->credit_account_id === null ? null : ChartOfAccount::query()->find($last->credit_account_id);

        return $last === null ? null : ['journal_mode' => $last->journal_mode, 'credit_account_id' => $account?->id, 'credit_account_name' => $account?->account_name, 'is_cash_bank' => (bool) $account?->is_cash_bank];
    }

    /** @param  array<string,mixed>  $data */
    private function writeLine(TaxPayrollMonth $month, TaxEmployee $employee, array $data): void
    {
        if (! $employee->worksIn($month->period)) {
            throw ApiException::make('TAX_EMPLOYEE_NOT_WORKING', "{$employee->contact->name} tidak bekerja di bulan ini menurut data karyawannya. Ubah dulu bulan mulai atau bulan gaji terakhirnya.", 422);
        }
        // Isian yang tidak berlaku untuk jenis ini dikosongkan, supaya tidak diam-diam ikut dihitung.
        $data = array_merge($data, match ($employee->kind) {
            TaxEmployee::PERMANENT, TaxEmployee::MONTHLY => ['days' => 0, 'excluded_amount' => 0],
            TaxEmployee::DAILY => ['excluded_amount' => 0, 'days' => max(1, (int) $data['days'])],
            default => ['days' => 0, 'insurance' => 0, 'in_kind' => 0, 'pension' => 0, 'zakat' => 0],
        });
        $month->lines()->updateOrCreate(['tax_employee_id' => $employee->id], Arr::only($data, [...TaxPayrollLine::AMOUNTS, 'days']));
    }

    /** @return list<string> */
    private function earlierDrafts(string $period, array $data): array
    {
        return $data['months']->filter(fn (TaxPayrollMonth $month): bool => $month->period < $period && ! $month->isPosted() && $month->lines->isNotEmpty())->keys()->all();
    }

    private function sum(array $rows, string $key): float
    {
        return round(array_sum(array_column($rows, $key)), 2) + 0.0;
    }

    /** @return list<string> */
    private function periods(int $year): array
    {
        return array_map(fn (int $month): string => sprintf('%d-%02d', $year, $month), range(1, 12));
    }

    private function previous(string $period): string
    {
        return Carbon::parse("{$period}-01")->subMonth()->format('Y-m');
    }

    private function endOf(string $period): string
    {
        return Carbon::parse("{$period}-01")->endOfMonth()->toDateString();
    }

    private function assertPosted(TaxPayrollMonth $month): void
    {
        if (! $month->isPosted()) {
            throw ApiException::make('TAX_NOT_POSTED', 'Gaji bulan ini belum diposting.', 409);
        }
    }

    private function guardLock(string $date): void
    {
        $company = $this->tenantContext->company() ?? throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        if ($denial = $this->dateGuard->lockDenialForCompany($company, $date)) {
            $data = $denial->toArray();
            throw ApiException::make((string) $data['code'], (string) $data['message'], 422, (array) $data['reasons'], (array) $data['meta']);
        }
    }

    private function draft(string $period, Closure $work): mixed
    {
        // Tarif PPh 21 sebelum 2024 tidak tersedia, jadi ditolak sebelum ada yang tersimpan.
        $this->ledger->rules($period);

        return $this->locked($period, function (TaxPayrollMonth $month) use ($work): mixed {
            if ($month->isPosted()) {
                throw ApiException::make('TAX_ALREADY_POSTED', 'Gaji bulan ini sudah diposting. Batalkan postingnya dulu untuk mengubahnya.', 409);
            }

            return $work($month);
        });
    }

    /** Satu bulan dikerjakan satu orang pada satu waktu. */
    private function locked(string $period, Closure $work): mixed
    {
        TaxPayrollMonth::query()->createOrFirst(['period' => $period]);

        return DB::connection('tenant')->transaction(fn (): mixed => $work(TaxPayrollMonth::query()->where('period', $period)->lockForUpdate()->firstOrFail()));
    }

    /** Angka gaji sengaja tidak ditulis di catatan aktivitas, karena bisa dibaca orang tanpa izin gaji. */
    private function log(string $action, string $message, string $period, array $values): void
    {
        $this->audit->logSuccess([
            'event' => 'tax.payroll.'.$action, 'module' => 'tax', 'action' => $action, 'message' => $message,
            'record_type' => 'tax_payroll', 'record_id' => $period, 'record_number' => $period, 'user_id' => auth()->id(), 'new_values' => $values,
        ]);
    }
}
