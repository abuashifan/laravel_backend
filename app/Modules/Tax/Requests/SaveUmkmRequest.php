<?php

namespace App\Modules\Tax\Requests;

use App\Modules\Tax\Models\TaxRevenueAccount;
use App\Shared\Rules\PostableAccount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Satu request untuk semua isian PPh final UMKM; aturannya menurut nama rute. */
class SaveUmkmRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $amount = ['required', 'numeric', 'min:0', 'max:9999999999999'];

        return match ($this->route()?->getName()) {
            'tax.umkm.year' => [
                'previous_year_turnover' => ['present', 'nullable', 'numeric', 'min:0', 'max:9999999999999'],
                'deduct_returns' => ['required', 'boolean'],
            ],
            'tax.umkm.accounts' => [
                'accounts' => ['required', 'array', 'min:1'],
                'accounts.*.account_id' => ['required', 'integer', 'distinct', Rule::exists('tenant.chart_of_accounts', 'id')->where('account_type', 'revenue')],
                'accounts.*.treatment' => ['required', Rule::in(TaxRevenueAccount::TREATMENTS)],
            ],
            'tax.umkm.month' => [
                'outside_turnover' => $amount, 'excluded_turnover' => $amount, 'withheld_tax' => $amount,
                'note' => ['nullable', 'string', 'max:500'],
            ],
            'tax.umkm.settle' => [
                'months' => ['required', 'array', 'min:1', 'max:12'],
                'months.*.period' => ['required', 'distinct', 'regex:/^'.$this->route('year').'-(0[1-9]|1[0-2])$/'],
                'months.*.amount' => ['present', 'nullable', 'numeric', 'gt:0', 'max:9999999999999'],
                'months.*.note' => ['present', 'nullable', 'string', 'max:200'],
            ],
            'tax.umkm.pay' => self::paymentRules((string) $this->route('period')),
            default => ['reason' => ['required', 'string', 'max:500']],
        };
    }

    /** @return array<string,mixed> isian setoran, sama untuk semua jenis pajak */
    public static function paymentRules(string $period): array
    {
        return [
            'payment_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$period.'-01'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999'],
            'cash_bank_account_id' => ['required', 'integer', new PostableAccount],
            'billing_code' => ['nullable', 'digits:15'],
            'ntpn' => ['nullable', 'alpha_num', 'size:16'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function attributes(): array
    {
        return [
            'previous_year_turnover' => 'omzet tahun lalu', 'outside_turnover' => 'omzet di luar Finlite',
            'excluded_turnover' => 'omzet yang tidak kena 0,5%', 'withheld_tax' => 'PPh yang sudah dipotong pembeli',
            'payment_date' => 'tanggal setor', 'amount' => 'jumlah setoran', 'months.*.amount' => 'jumlah yang dibayar', 'months.*.note' => 'catatan', 'cash_bank_account_id' => 'akun kas/bank',
            'billing_code' => 'kode billing', 'ntpn' => 'NTPN', 'note' => 'catatan', 'reason' => 'alasan',
        ];
    }
}
