<?php

namespace App\Modules\Tax\Services\Corporate;

use App\Modules\FixedAssets\Models\FixedAsset;
use App\Modules\FixedAssets\Models\FixedAssetDisposal;
use App\Modules\Tax\Models\TaxFiscalAsset;
use App\Modules\Tax\Services\TaxRuleCatalog;
use App\Shared\Exceptions\ApiException;
use Illuminate\Support\Collection;

/** Daftar penyusutan dan amortisasi fiskal setahun (SPT Tahunan Lampiran 9), dibandingkan dengan pembukuan. */
class FiscalAssetService
{
    /** Tebakan awal dari kategori bawaan (PMK 72/2023 Lampiran A-D); pengguna memeriksanya di layar. */
    private const GUESSES = [
        'LAND' => TaxFiscalAsset::NONE, 'CIP' => TaxFiscalAsset::NONE, 'GOODWILL' => TaxFiscalAsset::NONE,
        'BUILDING' => 'building_permanent', 'VEHICLE' => 'group_2',
        'OFFICE_EQUIP' => 'group_1', 'IT_EQUIP' => 'group_1', 'FURNITURE' => 'group_1', 'SOFTWARE' => 'group_1',
        'PATENT' => 'group_2', 'COPYRIGHT' => 'group_2', 'TRADEMARK' => 'group_2', 'LEASEHOLD' => 'group_2',
    ];

    public function __construct(private readonly FiscalDepreciation $depreciation, private readonly TaxRuleCatalog $catalog) {}

    /** @return list<array<string,mixed>> aset yang masih ada nilainya atau dilepas di tahun itu */
    public function year(int $year): array
    {
        $choices = TaxFiscalAsset::query()->get()->keyBy('fixed_asset_id');
        $lives = $this->lives($year);

        return FixedAsset::query()->with(['category', 'disposals'])->where('status', '!=', 'draft')->whereDate('acquisition_date', '<=', "{$year}-12-31")
            ->withSum(['schedules as booked' => fn ($query) => $query->where('status', 'posted')->whereBetween('period', ["{$year}-01", "{$year}-12"])], 'depreciation_amount')
            ->orderBy('asset_number')->get()
            ->map(function (FixedAsset $asset) use ($choices, $lives, $year): ?array {
                $choice = $choices->get($asset->id);
                $group = $choice->fiscal_group ?? $this->guess($asset);
                $method = $choice->method ?? TaxFiscalAsset::STRAIGHT_LINE;
                $lots = $this->lots($asset);
                $figures = $lots->map(fn (array $lot): array => $this->depreciation->year($year, $lot['cost'], $asset->acquisition_date->toDateString(), $lives[$group] ?? null, $method, $lot['disposed']));
                $sum = fn (string $key): float => round((float) $figures->sum($key), 2) + 0.0;
                $sold = $asset->disposals->filter(fn (FixedAssetDisposal $row): bool => $row->disposal_date->year === $year);
                $cost = round((float) $lots->filter(fn (array $lot): bool => $lot['disposed'] === null || (int) substr($lot['disposed'], 0, 4) >= $year)->sum('cost'), 2);
                if ($cost <= 0) {
                    return null;
                }
                $proceeds = (float) $sold->sum('proceeds_amount');

                return [
                    'id' => (int) $asset->id, 'number' => $asset->asset_number, 'name' => $asset->name, 'category' => $asset->category?->name,
                    'is_intangible' => $asset->asset_class === 'intangible',
                    'acquired_on' => $asset->acquisition_date->toDateString(), 'cost' => $cost,
                    'fiscal_group' => $group, 'life' => $lives[$group] ?? null, 'method' => $method, 'is_guess' => $choice === null,
                    'opening_value' => $sum('opening'), 'months' => (int) $figures->max('months'),
                    'fiscal_depreciation' => $sum('depreciation'), 'booked_depreciation' => round((float) $asset->booked, 2) + 0.0, 'closing_value' => $sum('closing'),
                    'is_disposed' => $sold->isNotEmpty(),
                    'fiscal_gain' => $sold->isEmpty() ? 0.0 : round($proceeds - $sum('released'), 2) + 0.0,
                    'booked_gain' => round((float) $sold->sum('gain_loss_amount'), 2) + 0.0,
                ];
            })->filter()->values()->all();
    }

    /**
     * @param  list<array<string,mixed>>  $assets
     * @return list<array{code:string,amount:float,description:string}>
     */
    public function corrections(array $assets): array
    {
        $rows = collect($assets);
        $difference = fn (Collection $rows, string $from, string $to): float => round((float) $rows->sum($from) - (float) $rows->sum($to), 2);
        [$intangible, $tangible] = $rows->partition('is_intangible');
        $corrections = [];
        foreach ([
            [$difference($tangible, 'booked_depreciation', 'fiscal_depreciation'), 'FPO-09', 'FNE-02', 'Selisih penyusutan aset tetap'],
            [$difference($intangible, 'booked_depreciation', 'fiscal_depreciation'), 'FPO-10', 'FNE-03', 'Selisih amortisasi aset tidak berwujud'],
            [$difference($rows, 'fiscal_gain', 'booked_gain'), 'FPO-12', 'FNE-04', 'Selisih untung atau rugi pelepasan aset'],
        ] as [$amount, $positive, $negative, $description]) {
            if ($amount !== 0.0) {
                $corrections[] = ['code' => $amount > 0 ? $positive : $negative, 'amount' => $amount, 'description' => $description];
            }
        }

        return $corrections;
    }

    /** @param  array<int,array{fixed_asset_id:int,fiscal_group:string,method:string}>  $choices */
    public function save(array $choices): void
    {
        foreach ($choices as $index => $choice) {
            if ($choice['method'] === TaxFiscalAsset::DECLINING && in_array($choice['fiscal_group'], TaxFiscalAsset::BUILDINGS, true)) {
                throw ApiException::make('TAX_BUILDING_METHOD', 'Bangunan hanya boleh memakai garis lurus.', 422, ["assets.{$index}.method" => ['Bangunan hanya boleh memakai garis lurus.']]);
            }
            TaxFiscalAsset::query()->updateOrCreate(['fixed_asset_id' => $choice['fixed_asset_id']], ['fiscal_group' => $choice['fiscal_group'], 'method' => $choice['method']]);
        }
    }

    /** Aset yang dilepas sebagian dihitung sebagai beberapa bagian, karena harga perolehannya sudah berkurang di daftar aset. */
    private function lots(FixedAsset $asset): Collection
    {
        return $asset->disposals->map(fn (FixedAssetDisposal $row): array => ['cost' => (float) $row->disposal_cost_amount, 'disposed' => $row->disposal_date->toDateString()])
            ->push(['cost' => (float) $asset->acquisition_cost, 'disposed' => null])
            ->filter(fn (array $lot): bool => $lot['cost'] > 0)->values();
    }

    private function guess(FixedAsset $asset): string
    {
        if (in_array($asset->depreciation_type, ['none', 'impairment_only'], true)) {
            return TaxFiscalAsset::NONE;
        }

        // Jenis harta yang tidak ada di lampiran memakai kelompok 3 (PMK 72/2023 Pasal 4).
        return self::GUESSES[(string) $asset->category?->code] ?? 'group_3';
    }

    /** @return array<string,float> kelompok => masa manfaat dalam tahun */
    private function lives(int $year): array
    {
        return $this->catalog->on("{$year}-12-31")->filter(fn ($rule): bool => str_starts_with($rule->code, 'fiscal_life.'))
            ->mapWithKeys(fn ($rule): array => [substr($rule->code, 12) => $rule->value])->all();
    }
}
