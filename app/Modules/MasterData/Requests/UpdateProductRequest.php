<?php

namespace App\Modules\MasterData\Requests;

use App\Shared\Rules\PostableAccount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'product_code' => ['nullable', 'string', 'max:50'],
            'product_name' => ['sometimes', 'string', 'max:255'],
            'product_type' => ['nullable', 'in:goods,service,non_inventory'],
            'product_category_id' => ['nullable', 'integer'],
            'unit_id' => ['nullable', 'integer'],
            'is_stock_item' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'purchase_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'selling_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'description' => ['nullable', 'string'],
            'sales_account_id' => ['nullable', 'integer', Rule::exists('tenant.chart_of_accounts', 'id')->where('account_type', 'revenue')->where('is_active', true), new PostableAccount],
            'sales_discount_account_id' => ['nullable', 'integer', Rule::exists('tenant.chart_of_accounts', 'id')->where('account_type', 'revenue')->where('is_active', true), new PostableAccount],
            'sales_return_account_id' => ['nullable', 'integer', Rule::exists('tenant.chart_of_accounts', 'id')->whereIn('account_type', ['revenue', 'expense'])->where('is_active', true), new PostableAccount],
            'purchase_return_account_id' => ['nullable', 'integer', Rule::exists('tenant.chart_of_accounts', 'id')->whereIn('account_type', ['revenue', 'expense'])->where('is_active', true), new PostableAccount],
            'inventory_account_id' => ['nullable', 'integer', Rule::exists('tenant.chart_of_accounts', 'id')->where('account_type', 'asset')->where('is_active', true), new PostableAccount],
            'inventory_interim_account_id' => ['nullable', 'integer', Rule::exists('tenant.chart_of_accounts', 'id')->where('account_type', 'liability')->where('is_active', true), new PostableAccount],
            'cogs_account_id' => ['nullable', 'integer', Rule::exists('tenant.chart_of_accounts', 'id')->where('account_type', 'expense')->where('is_active', true), new PostableAccount],
            // PPN khusus produk; kosong = mengikuti pilihan di dokumen.
            'tax_id' => ['nullable', 'integer', Rule::exists('tenant.taxes', 'id')],
            'reference_prices' => ['nullable', 'array', 'max:200'],
            'reference_prices.*.price' => ['required', 'numeric', 'min:0', 'max:9999999999999'],
            'reference_prices.*.effective_from' => ['required', 'date_format:Y-m-d', 'distinct'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $isStockItem = $this->has('is_stock_item') ? (bool) $this->boolean('is_stock_item') : null;
            $unitId = $this->input('unit_id');
            $type = $this->input('product_type');

            if ($isStockItem === true && empty($unitId)) {
                $validator->errors()->add('unit_id', 'Satuan wajib diisi untuk item stok.');
            }

            if ($type === 'service' && $isStockItem === true) {
                $validator->errors()->add('is_stock_item', 'Produk tipe Jasa tidak bisa dijadikan item stok.');
            }
        });
    }
}
