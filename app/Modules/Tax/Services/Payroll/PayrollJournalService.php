<?php

namespace App\Modules\Tax\Services\Payroll;

use App\Modules\Journal\Services\SystemJournalBuilder;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\Tax\Models\TaxPayrollMonth;
use App\Modules\Tax\Services\TaxAccounts;
use App\Shared\AccountMapping\AccountMappingKey;
use App\Shared\Exceptions\ApiException;

/** Jurnal gaji satu bulan. Dijumlahkan per departemen dan akun, tanpa nama orang, karena Buku Besar bisa dibaca lebih banyak orang. */
class PayrollJournalService
{
    private const JOURNAL = 'tax_payroll';

    public function __construct(private readonly SystemJournalBuilder $journals, private readonly TaxAccounts $accounts) {}

    /**
     * @param  array<int,array<string,mixed>>  $rows
     * @param  array{journal_mode:string,credit_account_id:?int,journal_date:string}  $data
     */
    public function create(TaxPayrollMonth $month, array $rows, array $data): ?int
    {
        if ($data['journal_mode'] === 'none') {
            return null;
        }
        $full = $data['journal_mode'] === 'full';
        $credit = $full ? $this->creditAccount($data['credit_account_id']) : null;

        // [akun, departemen, keterangan] => jumlah; positif = debit.
        $amounts = [];
        $add = function (int $account, ?int $department, string $label, float $amount) use (&$amounts): void {
            $key = "{$department}|{$account}|{$label}";
            $amounts[$key] ??= ['account_id' => $account, 'department_id' => $department, 'label' => $label, 'amount' => 0.0];
            $amounts[$key]['amount'] = round($amounts[$key]['amount'] + $amount, 2);
        };
        foreach ($rows as $row) {
            $department = $row['department_id'];
            $expense = $row['expense_account_id'] ?? $this->accounts->id(AccountMappingKey::TAX_PAYROLL_EXPENSE);
            $add($expense, $department, $full ? 'Beban gaji' : 'PPh 21 karyawan', $full ? $row['cash'] : $row['tax']);
            if ($row['tax'] != 0.0) {
                $add($this->accounts->id(AccountMappingKey::TAX_PPH21_PAYABLE), $department, 'PPh 21 karyawan', -$row['tax']);
            }
            if ($full && $row['deductions'] > 0) {
                $add($this->accounts->id(AccountMappingKey::TAX_PAYROLL_DEDUCTIONS_PAYABLE), $department, 'Potongan gaji yang belum disetorkan', -$row['deductions']);
            }
            if ($full) {
                $add($credit, $department, 'Gaji bersih', -$row['net_pay']);
            }
        }

        $lines = [];
        foreach ($amounts as $item) {
            if ($item['amount'] == 0.0) {
                continue;
            }
            $lines[] = [
                'account_id' => $item['account_id'], 'department_id' => $item['department_id'], 'description' => "{$item['label']} {$month->period}",
                'debit' => max(0.0, $item['amount']), 'credit' => max(0.0, -$item['amount']), 'line_order' => count($lines) + 1,
            ];
        }
        if ($lines === []) {
            return null;
        }

        return (int) $this->journals->create([
            'source_type' => self::JOURNAL, 'source_id' => $month->id, 'source_number' => 'GAJI-'.$month->period, 'source_module' => 'tax',
            'journal_date' => $data['journal_date'], 'description' => ($full ? 'Gaji dan PPh 21 ' : 'PPh 21 karyawan ').$month->period,
        ], $lines)->id;
    }

    /** Gaji bersih keluar dari kas/bank, atau ditampung dulu di akun utang gaji. */
    private function creditAccount(?int $id): int
    {
        $account = $id === null ? null : ChartOfAccount::query()->whereKey($id)->where('is_active', true)->whereDoesntHave('children')
            ->where(fn ($query) => $query->where('is_cash_bank', true)->orWhere('account_type', 'liability'))->first();

        return (int) ($account?->id ?? throw ApiException::make('TAX_ACCOUNT_MISSING', 'Pilih akun kas/bank atau akun utang untuk gaji bersihnya.', 422, ['credit_account_id' => ['Pilih akun kas/bank atau akun utang.']]));
    }
}
