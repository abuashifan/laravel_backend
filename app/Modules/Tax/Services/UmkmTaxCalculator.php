<?php

namespace App\Modules\Tax\Services;

use App\Modules\Tax\Models\TaxRule;
use Illuminate\Support\Carbon;

/**
 * Rumus PPh final UMKM untuk satu tahun, tanpa database. Tarif, batas, dan tanggalnya dari katalog aturan.
 */
class UmkmTaxCalculator
{
    public const PREFIX = 'pph_final_umkm.';

    public function __construct(private readonly TaxRuleCatalog $catalog) {}

    /** @return array<string,TaxRule> kode tanpa awalan => aturan yang berlaku di akhir bulan itu */
    public function rules(string $period): array
    {
        return $this->catalog->on(Carbon::parse("{$period}-01")->endOfMonth()->toDateString())
            ->filter(fn (TaxRule $rule): bool => str_starts_with($rule->code, self::PREFIX))
            ->keyBy(fn (TaxRule $rule): string => substr($rule->code, strlen(self::PREFIX)))->all();
    }

    /**
     * Omzet dihitung kumulatif sejak Januari, jadi bagian bebas pajak habis lebih dulu.
     * Pembulatan ke rupiah penuh, 0,50 ke atas naik (PER-11/PJ/2025 Pasal 129).
     *
     * @param  array<string,array{turnover:float,withheld_tax:float}>  $months  berurutan sejak Januari
     * @return array<string,array<string,float|null>>
     */
    public function year(array $months, ?string $entityType): array
    {
        $before = 0.0;
        $result = [];
        foreach ($months as $period => $month) {
            $rules = $this->rules($period);
            $turnover = $month['turnover'];
            $free = $this->freeTurnover($rules, $entityType);
            $taxable = $free === null
                ? max(0.0, $turnover)
                : max(0.0, max(0.0, $before + $turnover - $free) - max(0.0, $before - $free));
            $taxable = round($taxable);
            $rate = isset($rules['rate']) ? $rules['rate']->value : null;
            $tax = round($taxable * ($rate ?? 0) / 100);
            $withheld = $month['withheld_tax'];

            $result[$period] = [
                'turnover' => round($turnover, 2) + 0.0,
                'cumulative_before' => round($before, 2) + 0.0,
                'cumulative' => round($before + $turnover, 2) + 0.0,
                'free_limit' => $free,
                'free_used' => $free === null ? 0.0 : max(0.0, round($turnover - $taxable, 2)),
                'taxable' => $taxable,
                'rate' => $rate,
                'tax' => $tax,
                'withheld_tax' => $withheld,
                'due' => max(0.0, round($tax - $withheld)),
                'over_withheld' => max(0.0, round($withheld - $tax, 2)),
            ];
            $before += $turnover;
        }

        return $result;
    }

    /** Batas setor. Sabtu dan Minggu digeser ke Senin; hari libur nasional tidak diketahui sistem. */
    public function dueDate(string $period): ?string
    {
        $day = $this->rules($period)['due_day'] ?? null;
        if ($day === null) {
            return null;
        }
        $date = Carbon::parse("{$period}-01")->addMonthNoOverflow()->setDay((int) $day->value);
        while ($date->isWeekend()) {
            $date->addDay();
        }

        return $date->toDateString();
    }

    /** @param  array<string,TaxRule>  $rules */
    private function freeTurnover(array $rules, ?string $entityType): ?float
    {
        $rule = $rules['free_turnover'] ?? null;

        return $rule && in_array($entityType, $rule->conditions['entity_types'] ?? [], true) ? $rule->value : null;
    }
}
