<?php

namespace App\Modules\FixedAssets\Requests;

use App\Modules\FixedAssets\Models\FixedAsset;
use Illuminate\Foundation\Http\FormRequest;

class StoreFixedAssetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'fixed_asset_category_id' => ['required', 'integer', 'exists:tenant.fixed_asset_categories,id'],
            'acquisition_date' => ['required', 'date_format:Y-m-d'],
            'service_start_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:acquisition_date'],
            // Umur menurut pembukuan. Umur menurut pajak dipilih terpisah (PPh Badan, FiscalAssetService).
            'useful_life_years' => ['nullable', 'integer', 'between:1,'.FixedAsset::MAX_USEFUL_LIFE_YEARS],
            'quantity' => ['nullable', 'numeric', 'gt:0'],
            'acquisition_cost' => ['required', 'numeric', 'min:0'],
            'salvage_value' => ['nullable', 'numeric', 'min:0'],
            // Wajib ada di sini walau `assetPayload()` sudah lama menghormatinya:
            // controller memakai `$request->validated()`, jadi field yang tidak
            // punya aturan DIBUANG diam-diam. Tanpa ini, aset perolehan lama yang
            // diimpor sebagai saldo awal masuk dengan akumulasi 0 dan nilai buku
            // sebesar harga perolehan penuh. Batas atasnya (cost - salvage)
            // ditegakkan di FixedAssetService::assetPayload() supaya berlaku untuk
            // jalur form DAN jalur impor.
            'accumulated_depreciation' => ['nullable', 'numeric', 'min:0'],
            'department_id' => ['nullable', 'integer', 'exists:tenant.departments,id'],
            'project_id' => ['nullable', 'integer', 'exists:tenant.projects,id'],
            'source_type' => ['nullable', 'string'],
            'source_id' => ['nullable', 'integer'],
            // Baris Faktur Pembelian asal; source_type dan source_id ikut diisi darinya.
            'source_line_id' => ['nullable', 'integer'],
            'metadata' => ['nullable', 'array'],
        ];
    }
}
