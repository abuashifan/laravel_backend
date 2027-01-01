<?php

namespace App\Modules\Tax\Services\Payroll;

use App\Modules\Tax\Models\TaxEmployee;

/**
 * PPh 21 satu orang untuk satu bulan (PMK 168/2023).
 *
 * Hasilnya memuat semua langkah hitungan, karena layar harus bisa menjelaskan asal angkanya.
 */
class PayrollTaxCalculator
{
    /** Penghasilan bruto pegawai. Iuran pensiun/JHT yang dibayar perusahaan tidak termasuk (Pasal 7). */
    public const GROSS = ['salary', 'allowance', 'insurance', 'in_kind', 'bonus'];

    /**
     * @param  array<string,mixed>  $line  isian gaji ditambah kind, ptkp_status, has_tax_id, tax_borne
     * @param  array<string,mixed>|null  $history  bulan-bulan sebelumnya; hanya untuk masa pajak terakhir pegawai tetap
     * @return array<string,mixed>
     */
    public function calculate(PayrollRuleSet $rules, array $line, ?array $history = null): array
    {
        $allowance = 0.0;
        $result = $this->once($rules, $line, $allowance, $history);

        // Gross-up: tunjangan pajak ikut menjadi penghasilan, jadi dicari tunjangan yang sama besar dengan pajaknya.
        // Dimulai dari nol dan pajaknya hanya bisa naik, sehingga selalu berhenti di angka terkecil yang cocok.
        while ($line['tax_borne'] === TaxEmployee::BY_COMPANY && $result['tax'] > $allowance) {
            $allowance = $result['tax'];
            $result = $this->once($rules, $line, $allowance, $history);
        }

        return ['tax_allowance' => $allowance, ...$result];
    }

    /** @return array<string,mixed> */
    private function once(PayrollRuleSet $rules, array $line, float $allowance, ?array $history): array
    {
        $gross = round(array_sum(array_intersect_key($line, array_flip(self::GROSS))) + $allowance, 2);
        // 120% bila tidak punya NIK/NPWP.
        $factor = $line['has_tax_id'] ? 1.0 : $rules->value('no_tax_id') / 100;
        $base = ['gross' => $gross, 'without_tax_id' => ! $line['has_tax_id']];

        return $base + match (true) {
            $history !== null => $this->annual($rules, $line, $allowance, $history, $factor),
            in_array($line['kind'], [TaxEmployee::PERMANENT, TaxEmployee::MONTHLY], true) => $this->monthly($rules, $line['ptkp_status'], $gross, $factor),
            $line['kind'] === TaxEmployee::DAILY => $this->daily($rules, $gross, max(1, $line['days']), $factor),
            default => $this->service($rules, $gross, $line['excluded_amount'], $factor),
        };
    }

    /** Tarif efektif bulanan × bruto sebulan. */
    private function monthly(PayrollRuleSet $rules, string $status, float $gross, float $factor): array
    {
        $category = PayrollRuleSet::category($status);
        $row = $rules->effective('ter_monthly_'.strtolower($category), $gross);

        return ['method' => 'ter_monthly', 'category' => $category, 'bracket' => $this->bracket($row), 'rate' => $row->rate, 'tax' => round($gross * $row->rate / 100 * $factor)];
    }

    /** Upah harian, mingguan, atau borongan: dilihat dari rata-rata sehari. */
    private function daily(PayrollRuleSet $rules, float $gross, int $days, float $factor): array
    {
        $average = $gross / $days;
        $figures = ['days' => $days, 'daily_average' => round($average, 2)];
        if ($average <= $rules->value('daily_limit')) {
            $row = $rules->effective('ter_daily', $average);

            return ['method' => 'ter_daily', ...$figures, 'bracket' => $this->bracket($row), 'rate' => $row->rate, 'tax' => round($gross * $row->rate / 100 * $factor)];
        }
        $base = $average * $rules->value('service_base') / 100;
        $layers = $rules->progressive($base);

        return ['method' => 'daily_progressive', ...$figures, 'base_percent' => $rules->value('service_base'), 'base' => round($base, 2), 'layers' => $layers, 'tax' => round(array_sum(array_column($layers, 'tax')) * $days * $factor)];
    }

    /** Bukan pegawai: tarif Pasal 17 × 50% dari imbalan, tanpa bahan dan upah orang lain yang ada buktinya. */
    private function service(PayrollRuleSet $rules, float $gross, float $excluded, float $factor): array
    {
        $taxed = max(0.0, $gross - $excluded);
        $base = $taxed * $rules->value('service_base') / 100;
        $layers = $rules->progressive($base);

        return ['method' => 'service', 'excluded' => $excluded, 'taxed_gross' => round($taxed, 2), 'base_percent' => $rules->value('service_base'), 'base' => round($base, 2), 'layers' => $layers, 'tax' => round(array_sum(array_column($layers, 'tax')) * $factor)];
    }

    /** Masa pajak terakhir: pajak setahun dikurangi yang sudah dipotong (Pasal 15). Bisa negatif = kelebihan potong. */
    private function annual(PayrollRuleSet $rules, array $line, float $allowance, array $history, float $factor): array
    {
        $parts = [];
        foreach (self::GROSS as $key) {
            $parts[$key] = round($history[$key] + $line[$key], 2);
        }
        $parts['tax_allowance'] = round($history['tax_allowance'] + $allowance, 2);
        $parts['outside'] = $history['outside_gross'];
        $gross = round(array_sum($parts), 2);
        // Bulan terakhir tanpa gaji tidak menambah batas biaya jabatan.
        $paid = array_sum(array_intersect_key($line, array_flip(self::GROSS))) > 0;
        $months = max(1, $history['months'] + $history['outside_months'] + ($paid ? 1 : 0));

        $occupation = round(min($gross * $rules->value('occupation_rate') / 100, $months * $rules->value('occupation_month'), $rules->value('occupation_year')), 2);
        $pension = round($history['pension'] + $line['pension'] + $history['outside_deductions'], 2);
        $zakat = round($history['zakat'] + $line['zakat'], 2);
        $net = round($gross - $occupation - $pension - $zakat, 2);
        $yearly = round($history['annualized'] ? $net * 12 / $months : $net + $history['prior_net'], 2);
        $ptkp = $rules->ptkp($line['ptkp_status']);
        $taxable = floor(max(0.0, $yearly - $ptkp) / 1000) * 1000;
        $layers = $rules->progressive($taxable);
        $full = round(array_sum(array_column($layers, 'tax')) * $factor);
        $tax = $history['annualized'] ? round($full * $months / 12) : $full;
        $prior = $history['annualized'] ? 0.0 : $history['prior_tax'];
        $withheld = round($history['tax'] + $history['outside_tax'], 2);

        return [
            'method' => 'final',
            'annual' => [
                'parts' => $parts, 'gross' => $gross, 'months' => $months, 'occupation' => $occupation, 'pension' => $pension, 'zakat' => $zakat, 'net' => $net,
                'annualized' => $history['annualized'], 'prior_net' => $history['annualized'] ? 0.0 : $history['prior_net'], 'yearly_net' => $yearly,
                'ptkp' => $ptkp, 'taxable' => $taxable, 'layers' => $layers, 'full_year_tax' => $full, 'tax' => $tax, 'prior_tax' => $prior,
                'withheld' => $withheld, 'outside_tax' => $history['outside_tax'],
            ],
            'tax' => round($tax - $prior - $withheld) + 0.0,
        ];
    }

    /** @return array{above:float,up_to:?float} */
    private function bracket($row): array
    {
        return ['above' => $row->above, 'up_to' => $row->up_to];
    }
}
