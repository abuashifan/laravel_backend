<?php

namespace App\Modules\MasterData\Support;

use App\Modules\MasterData\Models\Product;
use Illuminate\Validation\Validator;

/**
 * Produk berstok wajib punya gudang (di barisnya atau di header) sejak dokumennya disimpan, supaya
 * kekurangannya tertandai di kolom gudang form. Dokumen yang dibuat dari pesanan tidak lewat request
 * ini dan ditolak service-nya dengan `WAREHOUSE_REQUIRED`.
 */
trait RequiresWarehouseForStockLines
{
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || ! empty($this->input('warehouse_id'))) {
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
                if (empty($line['product_id']) || ! in_array((int) $line['product_id'], $stockIds, true) || ! empty($line['warehouse_id'])) {
                    continue;
                }
                $validator->errors()->add('lines.'.$index.'.warehouse_id', $message);
                // Form memilih gudang di header, jadi tandai juga kolom itu.
                if (! $validator->errors()->has('warehouse_id')) {
                    $validator->errors()->add('warehouse_id', $message);
                }
            }
        });
    }
}
