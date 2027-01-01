<?php

namespace App\Modules\Tax\Services\Payroll;

use App\Modules\Tax\Models\TaxEmployee;
use App\Modules\Tax\Models\TaxPayrollLine;
use App\Modules\Tax\Models\TaxPayrollMonth;
use App\Modules\Tax\Services\TaxRuleCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Gaji dan PPh 21 semua orang dalam satu tahun, dihitung berurutan dari Januari.
 *
 * Bulan yang sudah diposting memakai hitungan yang disimpan. Bulan draf selalu dihitung ulang, karena masa pajak
 * terakhir bergantung pada bulan-bulan sebelumnya.
 */
class PayrollLedger
{
    /** @var array<string,PayrollRuleSet> */
    private array $ruleSets = [];

    public function __construct(private readonly PayrollTaxCalculator $calculator, private readonly TaxRuleCatalog $catalog) {}

    /**
     * @return array{months:Collection<string,TaxPayrollMonth>,rows:array<string,array<int,array<string,mixed>>>}
     */
    public function year(int $year): array
    {
        $months = TaxPayrollMonth::query()->with('lines')->where('period', 'like', $year.'-%')->orderBy('period')->get()->keyBy('period');
        $employees = $this->employees()->keyBy('id');
        $rows = [];
        $history = [];
        foreach ($months as $period => $month) {
            $rows[$period] = [];
            foreach ($month->lines->sortBy(fn (TaxPayrollLine $line): string => mb_strtolower($employees->get($line->tax_employee_id)->contact->name)) as $line) {
                $employee = $employees->get($line->tax_employee_id);
                $row = $this->row($employee, $line, $month, $period, $history[$employee->id] ?? $this->emptyHistory());
                $rows[$period][$employee->id] = $row;
                if ($row['kind'] === TaxEmployee::PERMANENT) {
                    $history[$employee->id] = $this->add($history[$employee->id] ?? $this->emptyHistory(), $row);
                }
            }
        }

        return ['months' => $months, 'rows' => $rows];
    }

    /** @return Collection<int,TaxEmployee> berurutan menurut nama */
    public function employees(): Collection
    {
        return TaxEmployee::query()->with(['contact', 'years', 'expenseAccount', 'department'])->get()
            ->sortBy(fn (TaxEmployee $employee): string => mb_strtolower($employee->contact->name))->values();
    }

    public function rules(string $period): PayrollRuleSet
    {
        return $this->ruleSets[$period] ??= PayrollRuleSet::on($this->catalog, Carbon::parse("{$period}-01")->endOfMonth()->toDateString());
    }

    /** @return array<string,mixed> */
    private function row(TaxEmployee $employee, TaxPayrollLine $line, TaxPayrollMonth $month, string $period, array $history): array
    {
        $inputs = $line->only([...TaxPayrollLine::AMOUNTS, 'days']);
        $settings = $employee->forYear((int) substr($period, 0, 4));
        $person = [
            'kind' => $employee->kind, 'ptkp_status' => $settings->ptkp_status, 'has_tax_id' => filled($employee->contact->tax_number), 'tax_borne' => $employee->tax_borne,
            'object_code' => $employee->object_code, 'expense_account_id' => $employee->expense_account_id, 'department_id' => $employee->department_id,
        ];
        $final = $person['kind'] === TaxEmployee::PERMANENT && (str_ends_with($period, '-12') || $employee->last_period === $period);
        $annual = $history + $settings->only(['outside_months', 'outside_gross', 'outside_deductions', 'outside_tax', 'prior_net', 'prior_tax', 'annualized']);
        $calculate = fn (): array => $this->calculator->calculate($this->rules($period), $inputs + $person, $final ? $annual : null);

        $latest = null;
        if ($month->isPosted()) {
            $stored = $line->calculation;
            // Hanya masa pajak terakhir yang bisa usang: datanya berubah, atau baru diketahui karyawannya berhenti.
            if ($final || $stored['method'] === 'final') {
                $latest = $calculate()['tax'];
            }
            $person = array_intersect_key($stored['person'], $person);
            $result = ['tax' => $line->tax, 'tax_allowance' => $line->tax_allowance] + $stored;
        } else {
            $result = $calculate() + ['person' => $person];
        }

        $start = max($employee->start_period ?? '', substr($period, 0, 4).'-01');
        $gap = $final ? (int) substr($period, 5) - (int) substr($start, 5) + 1 - ($history['months'] + $settings->outside_months + 1) : 0;
        $cash = round($line->salary + $line->allowance + $line->bonus + $result['tax_allowance'], 2);
        $deductions = round($line->pension + $line->zakat + $line->other_deduction, 2);

        return [
            'employee' => $employee, 'line' => $line, ...$person, 'inputs' => $inputs, 'result' => $result,
            'gross' => $result['gross'], 'tax' => $result['tax'], 'tax_allowance' => $result['tax_allowance'],
            'cash' => $cash, 'deductions' => $deductions, 'net_pay' => round($cash - $deductions - $result['tax'], 2) + 0.0,
            'is_final' => $result['method'] === 'final',
            'difference' => $latest === null ? 0.0 : round($latest - $result['tax'], 2) + 0.0,
            // Bulan bekerja yang gajinya belum ada, dan bulan yang terhitung dua kali. Hanya untuk masa pajak terakhir.
            'missing_months' => max(0, $gap), 'double_months' => max(0, -$gap),
        ];
    }

    /** @return array<string,float|int> */
    private function emptyHistory(): array
    {
        return array_fill_keys([...PayrollTaxCalculator::GROSS, 'pension', 'zakat', 'tax_allowance', 'tax'], 0.0) + ['months' => 0];
    }

    private function add(array $history, array $row): array
    {
        foreach ([...PayrollTaxCalculator::GROSS, 'pension', 'zakat'] as $key) {
            $history[$key] = round($history[$key] + $row['inputs'][$key], 2);
        }
        $history['tax_allowance'] += $row['tax_allowance'];
        $history['tax'] += $row['tax'];
        // Bulan tanpa gaji tidak menambah batas biaya jabatan.
        $history['months'] += $row['gross'] > 0 ? 1 : 0;

        return $history;
    }
}
