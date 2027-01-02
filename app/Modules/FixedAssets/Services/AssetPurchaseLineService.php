<?php

namespace App\Modules\FixedAssets\Services;

use App\Modules\FixedAssets\Models\FixedAsset;
use App\Modules\FixedAssets\Models\FixedAssetCategory;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\Purchase\Models\VendorBillLine;
use App\Shared\Exceptions\ApiException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Jembatan Faktur Pembelian -> kartu aset.
 *
 * Posting baris faktur bertipe aset tetap menaruh nilainya di akun perantara.
 * Nilai itu baru menjadi aset setelah kartunya dibuat dan dikapitalisasi, jadi
 * kartu harus menunjuk baris fakturnya: dari situ diketahui pembelian mana yang
 * belum punya kartu, dan satu pembelian tidak bisa dikapitalisasi dua kali.
 */
class AssetPurchaseLineService
{
    public const SOURCE_TYPE = 'vendor_bill';

    /** Status faktur yang jurnalnya berlaku. */
    private const POSTED_BILL_STATUSES = ['posted', 'partially_paid', 'paid', 'returned'];

    /**
     * Pembelian aset yang belum seluruhnya dikapitalisasi, terbaru lebih dulu.
     *
     * @return list<array<string,mixed>>
     */
    public function pending(?int $billId = null): array
    {
        $lines = DB::connection('tenant')->table('vendor_bill_lines as l')
            ->join('vendor_bills as b', 'b.id', '=', 'l.vendor_bill_id')
            ->leftJoin('contacts as v', 'v.id', '=', 'b.vendor_id')
            ->leftJoin('fixed_asset_categories as c', 'c.id', '=', 'l.fixed_asset_category_id')
            ->where('l.line_classification', 'fixed_asset')
            ->whereIn('b.status', self::POSTED_BILL_STATUSES)
            ->whereNull('b.deleted_at')
            ->whereColumn('l.capitalized_amount', '<', 'l.subtotal_after_discount')
            ->orderByDesc('b.bill_date')->orderByDesc('l.id')
            ->get(['l.id', 'l.vendor_bill_id', 'l.description', 'l.quantity', 'l.subtotal_after_discount', 'l.capitalized_amount',
                'l.department_id', 'l.project_id', 'l.fixed_asset_category_id', 'c.code as category_code', 'c.name as category_name',
                'b.bill_number', 'b.bill_date', 'b.vendor_id', 'v.name as vendor_name']);
        if ($lines->isEmpty()) {
            return [];
        }

        $returned = $this->returnedAmounts($lines->pluck('id')->all());
        $drafts = $this->draftCards($lines->pluck('vendor_bill_id')->unique()->all());
        // Saldo akun perantara adalah nilai yang benar-benar masih menunggu. Kartu
        // lama yang dikapitalisasi tanpa menunjuk fakturnya sudah mengosongkannya,
        // jadi barisnya tidak ditagih lagi.
        $clearing = $this->clearingBalance();

        $out = [];
        foreach ($lines as $line) {
            $remaining = round((float) $line->subtotal_after_discount - (float) $line->capitalized_amount - ($returned[(int) $line->id] ?? 0.0), 2);
            if ($remaining <= 0 || ($clearing !== null && $remaining > $clearing + 0.01)) {
                continue;
            }
            $clearing = $clearing === null ? null : $clearing - $remaining;
            if ($billId !== null && (int) $line->vendor_bill_id !== $billId) {
                continue;
            }
            $cards = $drafts->get((int) $line->id, collect());

            $out[] = [
                'line_id' => (int) $line->id,
                'vendor_bill_id' => (int) $line->vendor_bill_id,
                'bill_number' => $line->bill_number,
                'bill_date' => substr((string) $line->bill_date, 0, 10),
                'vendor_id' => (int) $line->vendor_id,
                'vendor_name' => $line->vendor_name,
                'description' => $line->description,
                'quantity' => (float) $line->quantity,
                'department_id' => $line->department_id === null ? null : (int) $line->department_id,
                'project_id' => $line->project_id === null ? null : (int) $line->project_id,
                'category' => $line->fixed_asset_category_id === null ? null : ['id' => (int) $line->fixed_asset_category_id, 'code' => $line->category_code, 'name' => $line->category_name],
                'remaining_amount' => $remaining,
                // Belum tercakup kartu draf mana pun.
                'available_amount' => max(0.0, round($remaining - (float) $cards->sum('acquisition_cost'), 2)),
                'draft_assets' => $cards->map(fn (FixedAsset $a): array => ['id' => (int) $a->id, 'name' => $a->name])->values()->all(),
            ];
        }

        return $out;
    }

    /**
     * Kunci baris faktur asal sebuah kartu dan pastikan masih layak dipakai.
     */
    public function lock(int $lineId): VendorBillLine
    {
        $line = VendorBillLine::query()->lockForUpdate()->find($lineId);
        if (! $line) {
            throw ApiException::make('SOURCE_VENDOR_BILL_LINE_NOT_FOUND', 'Baris Faktur Pembelian asalnya sudah tidak ada, mungkin fakturnya diubah. Pilih ulang asal pembeliannya.', 422);
        }
        if ((string) $line->line_classification !== 'fixed_asset') {
            throw ApiException::make('SOURCE_LINE_NOT_FIXED_ASSET', 'Baris Faktur Pembelian ini bukan pembelian aset.', 422);
        }
        if (! DB::connection('tenant')->table('vendor_bills')->where('id', $line->vendor_bill_id)->whereIn('status', self::POSTED_BILL_STATUSES)->whereNull('deleted_at')->exists()) {
            throw ApiException::make('SOURCE_VENDOR_BILL_NOT_POSTED', 'Faktur Pembelian asalnya belum diposting atau sudah dibatalkan.', 422);
        }

        return $line;
    }

    /** Nilai baris yang belum dikapitalisasi, di luar yang sudah diretur. */
    public function remaining(VendorBillLine $line): float
    {
        return round((float) $line->subtotal_after_discount - (float) $line->capitalized_amount - ($this->returnedAmounts([(int) $line->id])[(int) $line->id] ?? 0.0), 2);
    }

    /** Nilai baris yang sudah dicakup kartu draf lain. */
    public function draftAmount(VendorBillLine $line, ?int $exceptAssetId = null): float
    {
        return (float) $this->draftCards([(int) $line->vendor_bill_id])
            ->get((int) $line->id, collect())
            ->where('id', '!=', $exceptAssetId)
            ->sum('acquisition_cost');
    }

    public static function lineIdOf(FixedAsset $asset): ?int
    {
        $id = $asset->source_type === self::SOURCE_TYPE ? ($asset->metadata['source_line_id'] ?? null) : null;

        return $id ? (int) $id : null;
    }

    /**
     * @param  int[]  $billIds
     * @return Collection<int,Collection<int,FixedAsset>> baris faktur => kartu draf
     */
    private function draftCards(array $billIds): Collection
    {
        return FixedAsset::query()
            ->where('status', 'draft')
            ->where('source_type', self::SOURCE_TYPE)
            ->whereIn('source_id', $billIds)
            ->get()
            ->groupBy(fn (FixedAsset $asset): int => self::lineIdOf($asset) ?? 0);
    }

    /**
     * @param  int[]  $lineIds
     * @return array<int,float>
     */
    private function returnedAmounts(array $lineIds): array
    {
        return DB::connection('tenant')->table('purchase_return_lines as l')
            ->join('purchase_returns as r', 'r.id', '=', 'l.purchase_return_id')
            ->where('r.status', 'posted')
            ->whereIn('l.vendor_bill_line_id', $lineIds)
            ->groupBy('l.vendor_bill_line_id')
            ->selectRaw('l.vendor_bill_line_id as line_id, SUM(l.line_total - l.tax_amount) as amount')
            ->pluck('amount', 'line_id')
            ->map(fn ($v): float => (float) $v)
            ->all();
    }

    /** Null bila akun perantara belum dipetakan. */
    private function clearingBalance(): ?float
    {
        $accountIds = FixedAssetCategory::query()->whereNotNull('clearing_account_id')->pluck('clearing_account_id')
            ->merge(AccountMapping::query()->where('mapping_key', 'fixed_assets.clearing')->whereNotNull('account_id')->pluck('account_id'))
            ->unique()->all();
        if ($accountIds === []) {
            return null;
        }

        return round((float) DB::connection('tenant')->table('journal_entry_lines as l')
            ->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->where('j.status', 'posted')->where('j.is_obsolete', false)
            ->whereIn('l.account_id', $accountIds)
            ->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) as balance')
            ->value('balance'), 2);
    }
}
