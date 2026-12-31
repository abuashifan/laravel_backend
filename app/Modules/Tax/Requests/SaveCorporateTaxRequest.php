<?php

namespace App\Modules\Tax\Requests;

use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\Tax\Models\TaxCorporateEntry;
use App\Modules\Tax\Models\TaxFiscalAsset;
use App\Modules\Tax\Services\Corporate\CorporateTaxService;
use App\Shared\Rules\PostableAccount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Satu request untuk semua isian PPh Badan; aturannya menurut nama rute. */
class SaveCorporateTaxRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $amount = ['required', 'numeric', 'min:0', 'max:9999999999999'];
        $optional = ['present', 'nullable', 'numeric', 'min:0', 'max:9999999999999'];

        return match ($this->route()?->getName()) {
            'tax.corporate.year' => [
                'outside_revenue' => $amount, 'outside_net_income' => ['required', 'numeric', 'between:-9999999999999,9999999999999'], 'irregular_income' => $amount,
                'active_months' => ['required', 'integer', 'between:1,12'], 'installment_before' => $optional, 'installment_amount' => $optional,
                'note' => ['nullable', 'string', 'max:500'],
            ],
            'tax.corporate.accounts' => [
                'accounts' => ['required', 'array', 'min:1'],
                'accounts.*.account_id' => ['required', 'integer', 'distinct', Rule::exists('tenant.chart_of_accounts', 'id')->whereIn('account_type', ['revenue', 'expense'])],
                'accounts.*.correction_code' => ['present', 'nullable', Rule::in($this->codes(fn (array $code): bool => $code['for'] !== null))],
                'accounts.*.percent' => ['required', 'numeric', 'gt:0', 'max:100'],
            ],
            'tax.corporate.assets' => [
                'assets' => ['required', 'array', 'min:1'],
                'assets.*.fixed_asset_id' => ['required', 'integer', 'distinct', Rule::exists('tenant.fixed_assets', 'id')],
                'assets.*.fiscal_group' => ['required', Rule::in(TaxFiscalAsset::GROUPS)],
                'assets.*.method' => ['required', Rule::in(TaxFiscalAsset::METHODS)],
            ],
            'tax.corporate.losses' => [
                'losses' => ['required', 'array', 'min:1'],
                'losses.*.year' => ['required', 'integer', 'distinct', 'between:2000,2099'],
                'losses.*.amount' => $amount,
                'losses.*.used_before' => [...$amount, 'lte:losses.*.amount'],
            ],
            'tax.corporate.entry', 'tax.corporate.entry_update' => $this->entryRules($amount),
            'tax.corporate.pay' => SaveUmkmRequest::paymentRules($this->route('year').'-12'),
            'tax.corporate.pay_installment' => SaveUmkmRequest::paymentRules((string) $this->route('period')),
            default => ['reason' => ['required', 'string', 'max:500']],
        };
    }

    /** @return list<callable> */
    public function after(): array
    {
        if ($this->route()?->getName() !== 'tax.corporate.accounts') {
            return [];
        }

        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $types = ChartOfAccount::query()->whereIn('id', array_column($this->input('accounts'), 'account_id'))->pluck('account_type', 'id');
            foreach ($this->input('accounts') as $index => $row) {
                if ($row['correction_code'] !== null && config("fiscal_corrections.{$row['correction_code']}.for") !== $types[$row['account_id']]) {
                    $validator->errors()->add("accounts.{$index}.correction_code", 'Koreksi ini tidak cocok dengan jenis akunnya.');
                }
            }
        }];
    }

    public function attributes(): array
    {
        return [
            'outside_revenue' => 'pendapatan di luar Finlite', 'outside_net_income' => 'laba di luar Finlite', 'irregular_income' => 'penghasilan tidak teratur',
            'active_months' => 'jumlah bulan', 'installment_before' => 'angsuran sebelum SPT dilaporkan', 'installment_amount' => 'angsuran sejak SPT dilaporkan',
            'accounts.*.percent' => 'bagian yang dikoreksi', 'accounts.*.correction_code' => 'jenis koreksi', 'assets.*.fiscal_group' => 'kelompok', 'assets.*.method' => 'metode',
            'losses.*.amount' => 'rugi', 'losses.*.used_before' => 'rugi yang sudah dipakai', 'code' => 'jenis', 'description' => 'keterangan', 'account_id' => 'akun',
            'proof_number' => 'nomor bukti', 'payment_date' => 'tanggal setor', 'amount' => 'jumlah', 'cash_bank_account_id' => 'akun kas/bank',
            'billing_code' => 'kode billing', 'ntpn' => 'NTPN', 'note' => 'catatan', 'reason' => 'alasan',
        ];
    }

    /** @param  list<string>  $amount */
    private function entryRules(array $amount): array
    {
        $isCredit = $this->input('kind') === TaxCorporateEntry::CREDIT;

        return [
            'kind' => ['required', Rule::in([TaxCorporateEntry::CORRECTION, TaxCorporateEntry::CREDIT])],
            'code' => ['required', Rule::in($isCredit ? CorporateTaxService::CREDIT_CODES : $this->codes(fn (array $code): bool => $code['manual']))],
            'description' => ['required', 'string', 'max:255'],
            'amount' => [...$amount, 'gt:0'],
            // Kredit pajak mengurangi akun aset tempat pajaknya tercatat, jadi akunnya harus ada.
            'account_id' => $isCredit ? ['required', 'integer', Rule::exists('tenant.chart_of_accounts', 'id')->where('account_type', 'asset'), new PostableAccount] : ['prohibited'],
            'proof_number' => ['nullable', 'string', 'max:60'],
        ];
    }

    /** @return list<string> */
    private function codes(callable $filter): array
    {
        return array_keys(array_filter((array) config('fiscal_corrections'), $filter));
    }
}
