<?php

namespace App\Modules\Purchase\Requests;

use App\Modules\MasterData\Models\Product;
use App\Shared\Rules\PostableAccount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreGoodsReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'vendor_id' => ['required_without:purchase_order_id', 'integer'],
            'receipt_date' => ['required', 'date'],
            'purchase_order_id' => ['nullable', 'integer'],
            'purchase_order_number' => ['nullable', 'string'],
            'warehouse_id' => ['nullable', 'integer'],
            'source_type' => ['nullable', 'string'],
            'source_id' => ['nullable', 'integer'],
            'source_number' => ['nullable', 'string'],
            'source_revision' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string'],
            'internal_notes' => ['nullable', 'string'],
            'metadata' => ['nullable', 'array'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.purchase_order_line_id' => ['nullable', 'integer'],
            'lines.*.product_id' => ['nullable', 'integer'],
            'lines.*.product_code' => ['nullable', 'string', 'max:100'],
            'lines.*.description' => ['required', 'string'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_id' => ['nullable', 'integer'],
            'lines.*.warehouse_id' => ['nullable', 'integer'],
            'lines.*.department_id' => ['nullable', 'integer'],
            'lines.*.project_id' => ['nullable', 'integer'],
            'lines.*.expense_account_id' => ['nullable', 'integer', 'exists:tenant.chart_of_accounts,id', new PostableAccount],
            'lines.*.source_line_type' => ['nullable', 'string'],
            'lines.*.source_line_id' => ['nullable', 'integer'],
            'lines.*.metadata' => ['nullable', 'array'],
        ];
    }

    /**
     * Produk berstok wajib punya gudang (di barisnya atau di header) sejak penerimaan disimpan,
     * supaya kekurangannya ketahuan di formnya, bukan baru saat tombol Terima ditekan.
     * Berlaku untuk form simpan/ubah saja: penerimaan yang dibuat otomatis dari PO tetap boleh
     * berupa draft tanpa gudang agar bisa dilengkapi di form.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $lines = (array) $this->input('lines', []);
            $productIds = collect($lines)->pluck('product_id')->filter()->unique()->values()->all();
            if ($productIds === []) {
                return;
            }

            $stockIds = Product::query()->whereIn('id', $productIds)->get()
                ->filter(fn (Product $product): bool => $product->isStockItem())
                ->pluck('id')->map(fn ($id) => (int) $id)->all();

            $message = 'Gudang wajib diisi untuk produk berstok.';
            foreach ($lines as $index => $line) {
                $isStockLine = ! empty($line['product_id']) && in_array((int) $line['product_id'], $stockIds, true);
                if ($isStockLine && empty($line['warehouse_id']) && empty($this->input('warehouse_id'))) {
                    $validator->errors()->add('lines.'.$index.'.warehouse_id', $message);
                    // Form penerimaan memilih gudang di header ("Gudang Tujuan"), jadi tandai juga kolom itu.
                    if (! $validator->errors()->has('warehouse_id')) {
                        $validator->errors()->add('warehouse_id', $message);
                    }
                }
            }
        });
    }
}
