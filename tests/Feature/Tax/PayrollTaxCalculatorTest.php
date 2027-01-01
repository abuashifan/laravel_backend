<?php

namespace Tests\Feature\Tax;

use App\Modules\Tax\Services\Payroll\PayrollRuleSet;
use App\Modules\Tax\Services\Payroll\PayrollTaxCalculator;
use App\Modules\Tax\Services\TaxRuleCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Sales\SalesTestCase;

/** Modul Pajak, Fase 6: hitungan PPh 21 dicocokkan dengan contoh di Lampiran PMK 168/2023. */
class PayrollTaxCalculatorTest extends SalesTestCase
{
    /** Contoh satu bulan: isian, lalu pajak yang tertulis di lampiran. */
    #[DataProvider('singleMonths')]
    public function test_single_months_match_the_official_examples(array $line, float $tax): void
    {
        $this->assertEqualsWithDelta($tax, $this->calculate($line)['tax'], 0.001);
    }

    /** @return array<string,array{array<string,mixed>,float}> */
    public static function singleMonths(): array
    {
        $monthly = ['kind' => 'monthly', 'ptkp_status' => 'TK/0'];

        return [
            'Tuan A Januari' => [['ptkp_status' => 'K/0', 'salary' => 30080000.0], 3910400.0],
            'Tuan A dengan lembur' => [['ptkp_status' => 'K/0', 'salary' => 30080000.0, 'allowance' => 5000000.0], 4911200.0],
            'Tuan A dengan THR' => [['ptkp_status' => 'K/0', 'salary' => 30080000.0, 'bonus' => 20000000.0], 9014400.0],
            'Tuan B' => [['salary' => 15500000.0], 1085000.0],
            'Tuan D' => [['salary' => 17500000.0], 1400000.0],
            'Tuan F' => [['ptkp_status' => 'K/3', 'salary' => 30000000.0], 3300000.0],
            'Tuan H' => [['kind' => 'monthly', 'ptkp_status' => 'K/2', 'salary' => 6800000.0], 34000.0],
            'Tuan N Januari' => [$monthly + ['salary' => 4000000.0], 0.0],
            'Tuan N 7 juta' => [$monthly + ['salary' => 7000000.0], 87500.0],
            'Tuan N 8 juta' => [$monthly + ['salary' => 8000000.0], 120000.0],
            'Tuan N 6 juta' => [$monthly + ['salary' => 6000000.0], 45000.0],
            'Tuan N 9 juta' => [$monthly + ['salary' => 9000000.0], 157500.0],
            'Tuan L' => [['kind' => 'daily', 'salary' => 4500000.0, 'days' => 10], 0.0],
            'Tuan M' => [['kind' => 'daily', 'salary' => 3000000.0, 'days' => 1], 75000.0],
            'Tuan Z' => [['kind' => 'daily', 'salary' => 15000000.0, 'days' => 5], 375000.0],
            'upah harian kena 0,5%' => [['kind' => 'daily', 'salary' => 5000000.0, 'days' => 10], 25000.0],
            'Tuan U' => [['kind' => 'non_employee', 'salary' => 400000000.0], 24000000.0],
            'Tuan T' => [['kind' => 'non_employee', 'salary' => 7000000.0], 175000.0],
            'Tuan V' => [['kind' => 'non_employee', 'salary' => 10000000.0, 'excluded_amount' => 5500000.0], 112500.0],
            'tanpa NIK 20% lebih tinggi' => [['salary' => 15500000.0, 'has_tax_id' => false], 1302000.0],
        ];
    }

    public function test_company_paid_tax_is_grossed_up(): void
    {
        $result = $this->calculate(['salary' => 51827997.0, 'tax_borne' => 'company']);

        $this->assertSame([65605059.0, 13777062.0, 13777062.0, 21.0], [$result['gross'], $result['tax'], $result['tax_allowance'], $result['rate']]);
    }

    /** Tunjangan pajak selalu sama besar dengan pajaknya, juga di sekitar batas lapisan tarif. */
    public function test_gross_up_always_settles(): void
    {
        foreach ([5400000.0, 5400001.0, 9650000.0, 13750000.0, 19750000.0, 206000000.0, 1400000000.0] as $salary) {
            foreach ([['tax_borne' => 'company'], ['tax_borne' => 'company', 'has_tax_id' => false], ['tax_borne' => 'company', 'kind' => 'daily', 'days' => 3], ['tax_borne' => 'company', 'kind' => 'non_employee']] as $extra) {
                $result = $this->calculate(['salary' => $salary] + $extra);
                $this->assertSame($result['tax'], $result['tax_allowance']);
                $this->assertSame(round($salary + $result['tax_allowance'], 2), $result['gross']);
            }
        }
        $december = $this->calculate(['salary' => 40000000.0, 'tax_borne' => 'company'], ['salary' => 440000000.0, 'tax_allowance' => 90000000.0, 'tax' => 90000000.0, 'months' => 11]);
        $this->assertSame($december['tax'], $december['tax_allowance']);
        $this->assertGreaterThan(0, $december['tax']);
    }

    /** Masa pajak terakhir: [isian bulan itu, bulan-bulan sebelumnya, PKP, pajak setahun, pajak bulan itu]. */
    #[DataProvider('finalMonths')]
    public function test_final_months_match_the_official_examples(array $line, array $history, float $taxable, float $yearTax, float $tax): void
    {
        $result = $this->calculate($line, $history);

        $this->assertSame('final', $result['method']);
        $this->assertEqualsWithDelta([$taxable, $yearTax, $tax], [$result['annual']['taxable'], $result['annual']['tax'], $result['tax']], 0.001);
    }

    /** @return array<string,array{array<string,mixed>,array<string,mixed>,float,float,float}> */
    public static function finalMonths(): array
    {
        $b = ['salary' => 46500000.0, 'pension' => 300000.0, 'tax' => 3255000.0, 'months' => 3];
        $d = ['salary' => 67500000.0, 'pension' => 300000.0, 'tax' => 6075000.0, 'months' => 3];

        return [
            'Tuan A' => [
                ['ptkp_status' => 'K/0', 'salary' => 90080000.0, 'pension' => 100000.0, 'zakat' => 200000.0],
                ['salary' => 360880000.0, 'pension' => 1100000.0, 'zakat' => 2200000.0, 'tax' => 50120000.0, 'months' => 11], 382860000.0, 64715000.0, 14595000.0,
            ],
            'Tuan B, kelebihan potong' => [['salary' => 15500000.0, 'pension' => 100000.0], $b, 5600000.0, 280000.0, -2975000.0],
            'Tuan C, datang di tengah tahun' => [
                ['salary' => 15500000.0, 'zakat' => 775000.0], ['salary' => 46500000.0, 'zakat' => 2325000.0, 'tax' => 3255000.0, 'months' => 3, 'annualized' => true], 116700000.0, 3835000.0, 580000.0,
            ],
            'Tuan D, berhenti 1 September' => [['salary' => 17500000.0, 'pension' => 100000.0], ['salary' => 122500000.0, 'pension' => 700000.0, 'tax' => 9800000.0, 'months' => 7], 81200000.0, 6180000.0, -3620000.0],
            'Tuan D di tempat baru, tanpa bukti potong lama' => [['salary' => 22500000.0, 'pension' => 100000.0], $d, 33600000.0, 1680000.0, -4395000.0],
            'Tuan D di tempat baru, dengan bukti potong lama' => [['salary' => 22500000.0, 'pension' => 100000.0], $d + ['prior_net' => 135200000.0, 'prior_tax' => 6180000.0], 168800000.0, 19320000.0, 7065000.0],
            'Tuan E, pergi dari Indonesia' => [['salary' => 17500000.0], ['salary' => 122500000.0, 'tax' => 9800000.0, 'months' => 7, 'annualized' => true], 150000000.0, 11000000.0, 1200000.0],
            'gaji sebelum memakai Finlite' => [
                ['salary' => 15500000.0, 'pension' => 100000.0], ['salary' => 15500000.0, 'pension' => 100000.0, 'tax' => 1085000.0, 'months' => 1, 'outside_months' => 2, 'outside_gross' => 31000000.0, 'outside_deductions' => 200000.0, 'outside_tax' => 2170000.0],
                5600000.0, 280000.0, -2975000.0,
            ],
        ];
    }

    /** @param  array<string,mixed>  $line */
    private function calculate(array $line, ?array $history = null): array
    {
        $amounts = array_fill_keys(['salary', 'allowance', 'bonus', 'insurance', 'in_kind', 'pension', 'zakat', 'excluded_amount'], 0.0);
        $line += ['kind' => 'permanent', 'ptkp_status' => 'TK/0', 'has_tax_id' => true, 'tax_borne' => 'employee', 'days' => 0] + $amounts;
        $history = $history === null ? null : $history + ['tax_allowance' => 0.0, 'outside_months' => 0, 'outside_gross' => 0.0, 'outside_deductions' => 0.0, 'outside_tax' => 0.0, 'prior_net' => 0.0, 'prior_tax' => 0.0, 'annualized' => false] + $amounts;

        return app(PayrollTaxCalculator::class)->calculate(PayrollRuleSet::on(app(TaxRuleCatalog::class), '2027-06-30'), $line, $history);
    }
}
