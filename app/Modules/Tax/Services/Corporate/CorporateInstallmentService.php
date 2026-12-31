<?php

namespace App\Modules\Tax\Services\Corporate;

use App\Modules\Tax\Models\TaxCorporateYear;
use App\Modules\Tax\Models\TaxFiling;
use App\Modules\Tax\Models\TaxPayment;
use App\Modules\Tax\Services\TaxPaymentService;
use App\Modules\Tax\Services\TaxProfileService;
use App\Modules\Tax\Services\TaxRuleCatalog;

/**
 * Angsuran PPh 25 per bulan. Sebelum SPT Tahunan dilaporkan, besarnya sama dengan Desember tahun lalu; sejak bulan SPT
 * dilaporkan memakai hitungan tahun lalu (UU PPh Pasal 25 ayat 1 dan 2).
 *
 * Angka dari hitungan sendiri hanya dipakai bila tahun lalu sudah diposting di Finlite. Selain itu pengguna mengisinya
 * dari SPT, karena Finlite tidak tahu apakah tahun lalu memakai tarif umum.
 */
class CorporateInstallmentService
{
    public function __construct(
        private readonly TaxProfileService $profiles,
        private readonly TaxPaymentService $payments,
        private readonly TaxRuleCatalog $catalog,
    ) {}

    /** @return array{before:?float,after:?float,from_month:int,is_filed:bool,months:list<array<string,mixed>>} */
    public function year(int $year): array
    {
        $before = $this->setting($year)?->installment_before ?? $this->after($year - 1);
        $after = $this->after($year);
        $filing = TaxFiling::query()->where('kind', TaxFiling::ANNUAL)->where('period', (string) ($year - 1))->first();
        $filed = $filing !== null && $filing->filed_on->year === $year;
        $from = $filed ? $filing->filed_on->month : (int) ($this->catalog->on("{$year}-01-01")->firstWhere('code', 'spt_tahunan.corporate')->value ?? 4);

        $dueDay = (int) ($this->catalog->on("{$year}-12-31")->firstWhere('code', 'pph_25.due_day')->value ?? 15);
        $payments = $this->payments->of(TaxPayment::PPH_25, (string) $year)->groupBy('period');
        $now = now()->format('Y-m');
        $months = [];
        for ($month = 1; $month <= 12; $month++) {
            $period = sprintf('%04d-%02d', $year, $month);
            $amount = $month < $from ? $before : $after;
            $list = $payments->get($period, collect());
            $paid = round((float) $list->sum('amount'), 2);
            $remaining = max(0.0, round(($amount ?? 0.0) - $paid, 2));
            $months[] = [
                'period' => $period, 'amount' => $amount, 'paid' => $paid, 'remaining' => $remaining, 'due_date' => $this->catalog->dueDate($period, $dueDay),
                'status' => match (true) {
                    $amount === null => 'unknown',
                    $amount > 0 && $remaining <= 0 => 'paid',
                    $amount <= 0 => 'nil',
                    $period > $now => 'future',
                    $period === $now => 'running',
                    default => $paid > 0 ? 'partial' : 'due',
                },
                'payments' => $list->map($this->payments->payload(...))->values()->all(),
            ];
        }

        return ['before' => $before, 'after' => $after, 'from_month' => $from, 'is_filed' => $filed, 'months' => $months];
    }

    public function remaining(string $period): float
    {
        return collect($this->year((int) substr($period, 0, 4))['months'])->firstWhere('period', $period)['remaining'];
    }

    /** Angsuran sejak SPT tahun sebelumnya dilaporkan; null = belum diketahui. */
    private function after(int $year): ?float
    {
        $setting = $this->setting($year)?->installment_amount;
        if ($setting !== null) {
            return $setting;
        }
        $previous = $this->setting($year - 1);
        if ($previous?->isPosted()) {
            return (float) $previous->calculation['next_installment']['monthly'];
        }
        $registered = $this->profiles->profile()->registered_year;

        // Usaha baru belum punya angsuran (PMK 81/2024 Pasal 237).
        return $registered !== null && $registered >= $year ? 0.0 : null;
    }

    private function setting(int $year): ?TaxCorporateYear
    {
        return TaxCorporateYear::query()->where('year', $year)->first();
    }
}
