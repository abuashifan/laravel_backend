<?php

namespace App\Modules\Tax\Services\Corporate;

use App\Modules\Tax\Models\TaxRule;
use App\Modules\Tax\Services\TaxRuleCatalog;

/** Rumus PPh Badan tanpa membaca pembukuan. Tarif dan batasnya dari katalog aturan. */
class CorporateTaxCalculator
{
    private const RULES = ['pph_badan.rate', 'pph_badan.discount', 'pph_badan.discount_max_turnover', 'pph_badan.discount_turnover_part', 'pph_badan.loss_years', 'pph_25.due_day'];

    public function __construct(private readonly TaxRuleCatalog $catalog) {}

    /** @return array<string,TaxRule> aturan yang berlaku di akhir tahun pajak */
    public function rules(int $year): array
    {
        return $this->catalog->on("{$year}-12-31")->whereIn('code', self::RULES)->keyBy('code')->all();
    }

    /**
     * Penghasilan Kena Pajak dibulatkan ke bawah ke ribuan (UU PPh Pasal 17 ayat 4), lalu bagian dari omzet sampai
     * Rp4,8 miliar mendapat potongan tarif 50% bila omzet setahun tidak lebih dari Rp50 miliar (Pasal 31E).
     *
     * @param  array<string,TaxRule>  $rules
     * @return array{taxable:float,facility_applies:bool,facility_share:float,facility_taxable:float,facility_rate:float,facility_tax:float,normal_taxable:float,rate:float,normal_tax:float,tax:float}
     */
    public function tax(float $netAfterLosses, float $grossTurnover, array $rules): array
    {
        $rate = $rules['pph_badan.rate']->value;
        $part = $rules['pph_badan.discount_turnover_part']->value;
        $taxable = floor(max(0.0, round($netAfterLosses, 2)) / 1000) * 1000;
        $applies = $grossTurnover <= $rules['pph_badan.discount_max_turnover']->value;
        $share = match (true) {
            ! $applies => 0.0,
            $grossTurnover <= $part => 1.0,
            default => $part / $grossTurnover,
        };
        $facilityRate = $rate * (100 - $rules['pph_badan.discount']->value) / 100;
        $facilityTaxable = round($taxable * $share);
        $normalTaxable = $taxable - $facilityTaxable;
        // Pajak dibulatkan ke rupiah penuh (PER-11/PJ/2025 Pasal 129).
        $facilityTax = round($facilityTaxable * $facilityRate / 100);
        $normalTax = round($normalTaxable * $rate / 100);

        return [
            'taxable' => $taxable, 'facility_applies' => $applies, 'facility_share' => $share,
            'facility_taxable' => $facilityTaxable, 'facility_rate' => $facilityRate, 'facility_tax' => $facilityTax,
            'normal_taxable' => $normalTaxable, 'rate' => $rate, 'normal_tax' => $normalTax, 'tax' => $facilityTax + $normalTax,
        ];
    }

    /**
     * Rugi tertua dipakai lebih dulu, paling banyak sebesar laba tahun itu.
     *
     * @param  list<array{year:int,available:float}>  $losses
     * @return array<int,float> tahun rugi => yang dipakai
     */
    public function useLosses(array $losses, float $net, int $year, int $maxYears): array
    {
        $left = max(0.0, $net);
        $used = [];
        foreach (collect($losses)->sortBy('year') as $loss) {
            if ($loss['year'] >= $year || $year - $loss['year'] > $maxYears || $loss['available'] <= 0 || $left <= 0) {
                continue;
            }
            $used[$loss['year']] = round(min($left, $loss['available']), 2);
            $left = round($left - $used[$loss['year']], 2);
        }

        return $used;
    }

    /**
     * Angsuran PPh 25 tahun berikutnya (UU PPh Pasal 25 ayat 1 dan 6; SPT Tahunan Lampiran 6). PPh 25 yang sudah dibayar
     * tidak dikurangkan: yang dikurangkan hanya pajak yang dipotong atau dipungut pihak lain.
     *
     * @param  array<string,TaxRule>  $rules
     * @return array{base:float,loss:float,taxable:float,tax:float,credits:float,months:int,monthly:float}
     */
    public function installment(float $regularNet, float $losses, float $grossTurnover, float $creditsFromOthers, int $months, array $rules): array
    {
        $base = max(0.0, round($regularNet, 2));
        $loss = min($base, $losses);
        $tax = $this->tax($base - $loss, $grossTurnover, $rules);

        return [
            'base' => $base, 'loss' => $loss, 'taxable' => $tax['taxable'], 'tax' => $tax['tax'], 'credits' => $creditsFromOthers, 'months' => $months,
            'monthly' => max(0.0, round(($tax['tax'] - $creditsFromOthers) / max(1, $months))) + 0.0,
        ];
    }
}
