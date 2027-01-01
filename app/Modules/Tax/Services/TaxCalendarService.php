<?php

namespace App\Modules\Tax\Services;

use App\Modules\Reports\Services\Tax\VatMonthlyService;
use App\Modules\Tax\Models\TaxFiling;
use App\Modules\Tax\Models\TaxPayment;
use App\Modules\Tax\Models\TaxProfile;
use App\Modules\Tax\Services\Corporate\CorporateTaxService;
use App\Modules\Tax\Services\Payroll\PayrollService;
use App\Shared\Audit\AuditLogService;
use App\Shared\Exceptions\ApiException;
use App\Shared\Permission\PermissionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Kalender Pajak: yang harus disetor dan dilaporkan, dari hitungan modul lain, dengan tenggatnya.
 *
 * Setoran dibaca dari catatan setoran. Pelaporan tidak bisa diketahui Finlite, jadi pengguna menandainya sendiri.
 */
class TaxCalendarService
{
    /** Berapa hari sebelum tenggat mulai diingatkan. */
    private const REMIND_DAYS = 14;

    public function __construct(
        private readonly TaxProfileService $profiles,
        private readonly UmkmTaxService $umkm,
        private readonly CorporateTaxService $corporate,
        private readonly WithholdingReportService $withholdings,
        private readonly PayrollService $payroll,
        private readonly PermissionService $permissions,
        private readonly VatMonthlyService $vat,
        private readonly TaxPaymentService $payments,
        private readonly TaxRuleCatalog $catalog,
        private readonly AuditLogService $audit,
    ) {}

    /** @return array<string,mixed> */
    public function year(int $year): array
    {
        return [
            'year' => $year,
            'items' => $this->items($year),
            'payments' => array_values(array_filter($this->payments->year($year), fn (array $payment): bool => $payment['tax_type'] !== TaxPayment::PPH_21 || $this->canSeePayroll())),
            'payroll_hidden' => ! $this->canSeePayroll(),
            'tracked_from' => $this->trackedFrom(),
            'holiday_years' => $this->catalog->holidayYears(),
            'profile_complete' => $this->profiles->profile()->entity_type !== null && $this->profiles->profile()->income_tax_scheme !== null,
            'income_tax_scheme' => $this->profiles->profile()->income_tax_scheme,
        ];
    }

    /** Yang tenggatnya sudah lewat atau tinggal dua minggu, dari masa pajak tahun ini dan tahun lalu. */
    public function reminders(): array
    {
        $year = (int) now()->format('Y');
        $until = now()->addDays(self::REMIND_DAYS)->toDateString();

        return collect([...$this->items($year - 1), ...$this->items($year)])
            ->filter(fn (array $item): bool => $item['is_tracked'] && $item['due_date'] !== null && $item['due_date'] <= $until && ! in_array($item['status'], ['running', 'done'], true))
            ->sortBy([['due_date', 'asc'], ['period', 'asc']])->values()->all();
    }

    /** @param  array{filed_on:string,receipt_number:?string,note:?string}  $data */
    public function saveFiling(string $kind, string $period, array $data): int
    {
        $year = (int) substr($period, 0, 4);
        $item = collect($this->items($year))->first(fn (array $item): bool => $item['type'] === $kind && $item['period'] === $period)
            ?? throw ApiException::make('TAX_NOTHING_TO_FILE', 'Tidak ada yang perlu dilaporkan untuk masa pajak ini.', 422);
        if ($data['filed_on'] <= $this->endOf($period)) {
            throw ApiException::make('TAX_PERIOD_NOT_FINISHED', 'Masa pajaknya belum selesai pada tanggal itu, jadi SPT-nya belum bisa dilaporkan.', 422, ['filed_on' => ['Isi tanggal setelah masa pajaknya berakhir.']]);
        }
        DB::connection('tenant')->transaction(function () use ($kind, $period, $data, $item): void {
            $filing = TaxFiling::query()->createOrFirst(['kind' => $kind, 'period' => $period], [...$data, 'amount' => $item['amount'], 'created_by' => auth()->id()]);
            // Mengubah tanggal atau nomor tidak mengubah angka yang sudah dilaporkan.
            $filing->update($data);
            $this->log('filed', "SPT {$kind} {$period} ditandai sudah dilaporkan.", $kind, $period, $data);
        });

        return $year;
    }

    public function removeFiling(string $kind, string $period): int
    {
        if ($kind === TaxFiling::PAYROLL && ! $this->canSeePayroll()) {
            throw ApiException::make('PERMISSION_DENIED', 'Izin melihat gaji dan PPh 21 diperlukan.', 403);
        }
        TaxFiling::query()->where('kind', $kind)->where('period', $period)->firstOrFail()->delete();
        $this->log('unfiled', "Tanda sudah dilaporkan untuk SPT {$kind} {$period} dihapus.", $kind, $period, []);

        return (int) substr($period, 0, 4);
    }

    /** @return list<array<string,mixed>> berurutan menurut masa pajak, lalu tenggatnya */
    private function items(int $year): array
    {
        $filings = TaxFiling::query()->where('period', 'like', $year.'%')->get()->keyBy(fn (TaxFiling $filing): string => "{$filing->kind}|{$filing->period}");
        $from = $this->trackedFrom();
        $today = now()->toDateString();

        return collect([...$this->incomeTax($year), ...$this->corporateTax($year), ...$this->withheld($year, $filings), ...$this->payrollTax($year, $filings), ...$this->valueAddedTax($year, $filings), ...$this->annual($year, $filings)])
            ->map(function (array $item) use ($from, $today): array {
                // SPT Tahunan 2026 dibandingkan dengan akhir tahunnya.
                $item['is_tracked'] = substr($this->endOf($item['period']), 0, 7) >= $from;
                $item['is_late'] = $item['is_tracked'] && $item['due_date'] !== null && $item['due_date'] < $today && ! in_array($item['status'], ['running', 'done'], true);

                return $item;
            })
            ->sortBy([fn (array $a, array $b): int => [$this->endOf($a['period']), strlen($b['period']), $a['due_date'], $a['type']] <=> [$this->endOf($b['period']), strlen($a['period']), $b['due_date'], $b['type']]])->values()->all();
    }

    /** PPh final UMKM: harus diposting dulu, lalu disetor. Yang sudah ber-NTPN dianggap sudah dilaporkan. */
    private function incomeTax(int $year): array
    {
        return array_map(fn (array $month): array => $this->item(TaxPayment::PPH_FINAL_UMKM, $month['period'], $month['due_date'], [
            'amount' => $month['posted_due'] ?? $month['due'],
            'paid' => $month['paid'],
            'remaining' => $month['remaining'],
            'difference' => $month['difference'],
            'status' => match ($month['status']) {
                'running', 'future' => 'running', 'ready' => 'calculate', 'posted', 'partial' => 'pay', default => 'done',
            },
        ]), $this->umkm->obligations($year));
    }

    /** Angsuran PPh 25 tiap bulan dan PPh 29 setahun, untuk badan usaha dengan tarif umum. */
    private function corporateTax(int $year): array
    {
        return array_map(fn (array $row): array => $this->item($row['type'], $row['period'], $row['due_date'], array_diff_key($row, array_flip(['type', 'period', 'due_date']))), $this->corporate->obligations($year));
    }

    /** PPh 23 dan 4(2) yang kita potong: disetor per jenis, dilaporkan dalam satu SPT Unifikasi. */
    private function withheld(int $year, $filings): array
    {
        $items = [];
        $totals = $filings->where('kind', TaxFiling::UNIFIED)->mapWithKeys(fn (TaxFiling $filing): array => [$filing->period => 0.0])->all();
        foreach ($this->withholdings->obligations($year) as $row) {
            $items[] = $this->item($row['tax_type'], $row['period'], $row['due_date'], [
                'amount' => $row['due'], 'paid' => $row['paid'], 'remaining' => $row['remaining'], 'status' => $row['remaining'] > 0 ? 'pay' : 'done',
            ]);
            if ($row['count'] > 0) {
                $totals[$row['period']] = ($totals[$row['period']] ?? 0.0) + $row['due'];
            }
        }
        foreach ($totals as $period => $total) {
            $items[] = $this->filingItem(TaxFiling::UNIFIED, $period, $this->monthlyDue($period, 'spt_unifikasi.due_day'), round($total, 2), $filings);
        }

        return $items;
    }

    /** PPh 21 karyawan. Jumlahnya bisa menunjukkan gaji orang, jadi hanya untuk yang boleh melihat gaji. */
    private function payrollTax(int $year, $filings): array
    {
        if (! $this->canSeePayroll()) {
            return [];
        }
        $items = [];
        $months = collect($this->payroll->obligations($year))->keyBy('period');
        foreach ($months as $period => $month) {
            $items[] = $this->item(TaxPayment::PPH_21, $period, $month['due_date'], [
                'amount' => $month['people'] > 0 ? $month['due'] : null, 'paid' => $month['paid'], 'remaining' => $month['remaining'], 'difference' => $month['difference'],
                'status' => match ($month['status']) {
                    'empty', 'draft' => $period >= now()->format('Y-m') ? 'running' : 'calculate', 'posted', 'partial' => 'pay', default => 'done',
                },
            ]);
        }
        // SPT Masa wajib bila ada gaji yang dibayar, walaupun pajaknya nol (PMK 168/2023 Pasal 20).
        foreach ($months->where('people', '>', 0)->keys()->merge($filings->where('kind', TaxFiling::PAYROLL)->pluck('period'))->unique() as $period) {
            $items[] = $this->filingItem(TaxFiling::PAYROLL, $period, $this->monthlyDue($period, 'spt_21.due_day'), $months->get($period)['tax'] ?? 0.0, $filings);
        }

        return $items;
    }

    private function canSeePayroll(): bool
    {
        return $this->permissions->can('tax.payroll.view');
    }

    /** PPN wajib dilaporkan tiap bulan selama PKP, juga saat tidak ada transaksi (PMK 81/2024 Pasal 171 ayat 17). */
    private function valueAddedTax(int $year, $filings): array
    {
        $months = $this->vat->isTaxableCompany() ? $this->vat->year($year) : [];
        $filed = $filings->where('kind', TaxFiling::VAT)->pluck('period')->all();
        $periods = [...array_keys($months), ...$filed];
        if ($this->vat->isTaxableCompany()) {
            // Bulan tanpa transaksi ikut sejak masa pajak yang mulai dipantau.
            $start = max("{$year}-01", $this->trackedFrom());
            for ($period = $start; $period <= min("{$year}-12", now()->format('Y-m')); $period = Carbon::parse("{$period}-01")->addMonthNoOverflow()->format('Y-m')) {
                $periods[] = $period;
            }
        }

        return array_map(function (string $period) use ($months, $filings): array {
            $vat = $months[$period] ?? ['output' => 0.0, 'input' => 0.0];

            return [...$this->filingItem(TaxFiling::VAT, $period, $this->monthlyDue($period, 'ppn.due_day'), round($vat['output'] - $vat['input'], 2), $filings), 'vat' => $vat];
        }, array_values(array_unique($periods)));
    }

    /** SPT Tahunan, hanya untuk tahun yang punya catatan dan bila bentuk usahanya sudah diisi. */
    private function annual(int $year, $filings): array
    {
        $entity = $this->profiles->profile()->entity_type;
        $hasRecords = DB::connection('tenant')->table('journal_entries')->where('status', 'posted')->whereDate('journal_date', '>=', "{$year}-01-01")->whereDate('journal_date', '<=', "{$year}-12-31")->exists();
        if ($entity === null || (! $hasRecords && ! $filings->has(TaxFiling::ANNUAL."|{$year}"))) {
            return [];
        }
        $months = $this->catalog->on(($year + 1).'-01-01')->firstWhere('code', $entity === 'individual' ? 'spt_tahunan.individual' : 'spt_tahunan.corporate')?->value;
        $due = $months === null ? null : $this->catalog->workday(Carbon::create($year + 1, (int) $months)->endOfMonth());

        return [$this->filingItem(TaxFiling::ANNUAL, (string) $year, $due, null, $filings)];
    }

    /** @return array<string,mixed> */
    private function filingItem(string $kind, string $period, ?string $due, ?float $amount, $filings): array
    {
        $filing = $filings->get("{$kind}|{$period}");

        return $this->item($kind, $period, $due, [
            'amount' => $amount,
            'status' => match (true) {
                $filing !== null => 'done', $this->endOf($period) >= now()->toDateString() => 'running', default => 'report',
            },
            'filing' => $filing === null ? null : [
                'filed_on' => $filing->filed_on->toDateString(), 'receipt_number' => $filing->receipt_number, 'note' => $filing->note, 'amount' => $filing->amount,
            ],
            'difference' => $amount === null || $filing?->amount === null ? 0.0 : round($amount - $filing->amount, 2) + 0.0,
        ]);
    }

    /** @param  array<string,mixed>  $values  `difference` = angka terbaru dikurangi yang sudah diposting atau dilaporkan */
    private function item(string $type, string $period, ?string $due, array $values): array
    {
        return [...['type' => $type, 'period' => $period, 'due_date' => $due, 'amount' => null, 'paid' => null, 'remaining' => null, 'difference' => 0.0, 'status' => 'done', 'filing' => null, 'vat' => null], ...$values];
    }

    private function monthlyDue(string $period, string $rule): ?string
    {
        $day = $this->catalog->on($this->endOf($period))->firstWhere('code', $rule)?->value;

        return $day === null ? null : $this->catalog->dueDate($period, (int) $day);
    }

    /**
     * Masa pajak pertama yang diingatkan: sebulan sebelum Profil Pajak dibuat. Yang lebih lama tetap tampil, tetapi
     * Finlite tidak tahu apakah sudah dilaporkan sebelum aplikasi ini dipakai, jadi tidak disebut terlambat.
     */
    private function trackedFrom(): string
    {
        return $this->startedAt()->startOfMonth()->subMonth()->format('Y-m');
    }

    private function startedAt(): Carbon
    {
        return Carbon::parse(TaxProfile::query()->value('created_at') ?? now());
    }

    private function endOf(string $period): string
    {
        return strlen($period) === 4 ? "{$period}-12-31" : Carbon::parse("{$period}-01")->endOfMonth()->toDateString();
    }

    /** @param  array<string,mixed>  $values */
    private function log(string $action, string $message, string $kind, string $period, array $values): void
    {
        $this->audit->logSuccess([
            'event' => 'tax.calendar.'.$action, 'module' => 'tax', 'action' => $action, 'message' => $message,
            'record_type' => 'tax_filing', 'record_id' => "{$kind}-{$period}", 'record_number' => $period, 'user_id' => auth()->id(), 'new_values' => $values,
        ]);
    }
}
