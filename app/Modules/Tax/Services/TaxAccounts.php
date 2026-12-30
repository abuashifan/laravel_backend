<?php

namespace App\Modules\Tax\Services;

use App\Modules\MasterData\Models\AccountMapping;
use App\Shared\Exceptions\ApiException;

/** Akun pajak dari Pemetaan Akun, dengan pesan yang menyebut nama akunnya bila belum dipilih. */
class TaxAccounts
{
    public function id(string $key): int
    {
        return (int) (AccountMapping::query()->active()->where('mapping_key', $key)->value('account_id')
            ?: throw ApiException::make('TAX_ACCOUNT_MISSING', 'Akun "'.(config('account_mappings.required_mappings')[$key]['label'] ?? $key).'" belum dipilih. Pilih dulu di Pengaturan, Pemetaan Akun.', 422));
    }
}
