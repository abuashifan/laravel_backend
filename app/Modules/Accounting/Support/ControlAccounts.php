<?php

namespace App\Modules\Accounting\Support;

use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;

/**
 * Akun utang usaha dan piutang usaha: setiap barisnya harus punya pemasok atau pelanggan, supaya saldo buku besar sama
 * dengan jumlah buku pembantu. Utang dan piutang lain-lain tidak ditandai dan tidak wajib.
 */
class ControlAccounts
{
    public const PAYABLE = 'payable';

    public const RECEIVABLE = 'receivable';

    public const MAPPINGS = [
        self::PAYABLE => ['purchase.accounts_payable', 'purchase.payable'],
        self::RECEIVABLE => ['sales.accounts_receivable', 'sales.receivable'],
    ];

    /** Jurnal yang barisnya ditulis pengguna. Jurnal dari faktur, pembayaran, gaji, dan aset tidak termasuk. */
    public const USER_SOURCES = ['manual_journal', 'cash_payment', 'cash_receipt'];

    /** @return array<int,string> id akun => payable|receivable */
    public static function types(): array
    {
        $types = ChartOfAccount::query()->whereNotNull('subsidiary_type')->pluck('subsidiary_type', 'id')->all();
        foreach (self::MAPPINGS as $type => $keys) {
            foreach (AccountMapping::query()->whereIn('mapping_key', $keys)->where('is_active', true)->whereNotNull('account_id')->pluck('account_id') as $id) {
                $types[(int) $id] ??= $type;
            }
        }

        return $types;
    }

    /** @return list<int> */
    public static function ids(string $type): array
    {
        return array_keys(array_filter(self::types(), fn (string $value): bool => $value === $type));
    }
}
