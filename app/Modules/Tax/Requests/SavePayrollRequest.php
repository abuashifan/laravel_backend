<?php

namespace App\Modules\Tax\Requests;

use App\Modules\Tax\Models\TaxEmployee;
use App\Modules\Tax\Models\TaxPayrollLine;
use App\Modules\Tax\Models\TaxPayrollMonth;
use App\Shared\Rules\PostableAccount;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Satu request untuk semua isian PPh 21; aturannya menurut nama rute. */
class SavePayrollRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $amount = ['required', 'numeric', 'min:0', 'max:9999999999999'];
        $period = ['present', 'nullable', 'regex:/^20\d{2}-(0[1-9]|1[0-2])$/'];

        return match ($this->route()?->getName()) {
            'tax.payroll.employee', 'tax.payroll.employee_update' => [
                'contact_id' => ['present', 'nullable', 'integer', Rule::exists('tenant.contacts', 'id')],
                'name' => ['required_without:contact_id', 'nullable', 'string', 'max:255'],
                // NIK 16 angka; NPWP lama 15 angka.
                'tax_number' => ['present', 'nullable', 'string', 'regex:/^\D*(\d\D*){15,16}$/'],
                'kind' => ['required', Rule::in(TaxEmployee::KINDS)],
                'position' => ['present', 'nullable', 'string', 'max:100'],
                'start_period' => $period, 'last_period' => [...$period, fn (string $attribute, mixed $value, Closure $fail) => $value !== null && $value < (string) $this->input('start_period') ? $fail('Bulan gaji terakhir tidak boleh sebelum bulan mulai bekerja.') : null],
                'tax_borne' => ['required', Rule::in([TaxEmployee::BY_EMPLOYEE, TaxEmployee::BY_COMPANY])],
                'object_code' => ['present', 'nullable', Rule::in(array_keys((array) config('payroll_tax.non_employee')))],
                'expense_account_id' => ['present', 'nullable', 'integer', Rule::exists('tenant.chart_of_accounts', 'id')->where('account_type', 'expense'), new PostableAccount],
                'department_id' => ['present', 'nullable', 'integer', Rule::exists('tenant.departments', 'id')],
                'ptkp_status' => ['required', Rule::in(TaxEmployee::PTKP)],
                'outside_months' => ['required', 'integer', 'min:0', 'max:11'],
                'outside_gross' => $amount, 'outside_deductions' => $amount, 'outside_tax' => $amount, 'prior_net' => $amount, 'prior_tax' => $amount,
                'annualized' => ['required', 'boolean'],
            ],
            'tax.payroll.line' => array_fill_keys(TaxPayrollLine::AMOUNTS, $amount) + ['days' => ['required', 'integer', 'min:0', 'max:31']],
            'tax.payroll.import' => ['file' => ['required', 'file', 'max:4096', 'extensions:xlsx,csv']],
            'tax.payroll.post' => [
                'journal_mode' => ['required', Rule::in(TaxPayrollMonth::JOURNALS)],
                'credit_account_id' => ['required_if:journal_mode,full', 'nullable', 'integer', new PostableAccount],
                'journal_date' => ['required_unless:journal_mode,none', 'nullable', 'date_format:Y-m-d', 'starts_with:'.$this->route('period')],
            ],
            'tax.payroll.pay' => SaveUmkmRequest::paymentRules((string) $this->route('period')),
            default => ['reason' => ['required', 'string', 'max:500']],
        };
    }

    public function messages(): array
    {
        return [
            'tax_number.regex' => 'NIK harus 16 angka. NPWP lama 15 angka.',
            'journal_date.starts_with' => 'Tanggal jurnal harus di dalam bulan gajinya.',
        ];
    }

    public function attributes(): array
    {
        return [
            'contact_id' => 'kontak', 'name' => 'nama', 'tax_number' => 'NIK', 'kind' => 'jenis', 'position' => 'jabatan', 'start_period' => 'bulan mulai bekerja', 'last_period' => 'bulan gaji terakhir',
            'tax_borne' => 'penanggung pajak', 'object_code' => 'jenis jasa', 'expense_account_id' => 'akun beban', 'department_id' => 'departemen', 'ptkp_status' => 'status PTKP',
            'outside_months' => 'jumlah bulan', 'outside_gross' => 'penghasilan bruto', 'outside_deductions' => 'iuran pensiun dan zakat', 'outside_tax' => 'PPh 21 yang sudah dipotong', 'prior_net' => 'penghasilan neto', 'prior_tax' => 'PPh 21 yang dipotong',
            'salary' => 'gaji', 'allowance' => 'tunjangan', 'bonus' => 'bonus', 'insurance' => 'premi asuransi', 'in_kind' => 'natura', 'pension' => 'iuran pensiun', 'zakat' => 'zakat', 'other_deduction' => 'potongan lain',
            'excluded_amount' => 'bahan atau upah orang lain', 'days' => 'hari kerja', 'file' => 'berkas', 'journal_mode' => 'cara jurnal', 'credit_account_id' => 'akun kas/bank atau utang', 'journal_date' => 'tanggal jurnal',
            'payment_date' => 'tanggal setor', 'amount' => 'jumlah setoran', 'cash_bank_account_id' => 'akun kas/bank', 'billing_code' => 'kode billing', 'ntpn' => 'NTPN', 'note' => 'catatan', 'reason' => 'alasan',
        ];
    }
}
