<?php

namespace App\Modules\Settings\Services;

use App\Modules\Settings\Models\Tax;
use App\Modules\Settings\Models\TaxRate;
use App\Shared\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Daftar PPN beserta riwayat tarifnya, dan penerapannya ke baris dokumen.
 */
class TaxService
{
    /** @return Collection<int,Tax> */
    public function list(): Collection
    {
        return Tax::query()->with('rates')->orderByDesc('is_default')->orderBy('name')->get();
    }

    /** @param  array{name:string,rate:float|int|string,effective_from:string,is_default?:bool}  $data */
    public function create(array $data): Tax
    {
        return DB::connection('tenant')->transaction(function () use ($data): Tax {
            $tax = Tax::query()->create(['name' => trim($data['name']), 'is_active' => true, 'is_default' => false]);
            $tax->rates()->create(['rate' => $data['rate'], 'effective_from' => $data['effective_from']]);

            return $this->setDefaultWhenRequested($tax, (bool) ($data['is_default'] ?? false));
        });
    }

    /** @param  array{name?:string,is_active?:bool,is_default?:bool}  $data */
    public function update(Tax $tax, array $data): Tax
    {
        return DB::connection('tenant')->transaction(function () use ($tax, $data): Tax {
            if (array_key_exists('name', $data)) {
                $tax->name = trim($data['name']);
            }
            if (array_key_exists('is_active', $data)) {
                $tax->is_active = (bool) $data['is_active'];
            }
            $willBeDefault = $tax->is_default || ($data['is_default'] ?? false);
            if ($willBeDefault && ! $tax->is_active) {
                throw ApiException::make('DEFAULT_TAX_MUST_BE_ACTIVE', 'Pajak utama harus aktif. Pilih pajak utama lain dulu.', 422);
            }
            $tax->save();

            return $this->setDefaultWhenRequested($tax, (bool) ($data['is_default'] ?? false));
        });
    }

    public function addRate(Tax $tax, float $rate, string $effectiveFrom): Tax
    {
        if ($tax->rates()->whereDate('effective_from', $effectiveFrom)->exists()) {
            throw ApiException::make('TAX_RATE_DATE_EXISTS', 'Sudah ada tarif yang mulai berlaku pada tanggal itu. Hapus dulu tarif lamanya.', 422, [
                'effective_from' => ['Sudah ada tarif yang mulai berlaku pada tanggal itu.'],
            ]);
        }
        $tax->rates()->create(['rate' => $rate, 'effective_from' => $effectiveFrom]);

        return $tax->load('rates');
    }

    public function deleteRate(Tax $tax, int $rateId): Tax
    {
        $rate = $tax->rates()->findOrFail($rateId);
        if ($tax->rates()->count() <= 1) {
            throw ApiException::make('TAX_NEEDS_A_RATE', 'Pajak harus punya minimal satu tarif.', 422);
        }
        $rate->delete();

        return $tax->load('rates');
    }

    /**
     * Dokumen kena PPN: baris yang memilih pajak memakai tarif yang berlaku pada tanggal dokumen, apa pun
     * persen yang dikirim. Dokumen lain dan baris tanpa pilihan pajak memakai persen yang diisi manual.
     *
     * @param  array<int,array<string,mixed>>  $lines
     * @return array<int,array<string,mixed>>
     */
    public function applyToLines(array $lines, bool $isTaxable, mixed $documentDate): array
    {
        $rates = [];

        return array_map(function (array $line) use ($isTaxable, $documentDate, &$rates): array {
            $taxId = $isTaxable ? (int) ($line['tax_id'] ?? 0) : 0;
            if ($taxId === 0) {
                return array_merge($line, ['tax_id' => null]);
            }
            $rates[$taxId] ??= $this->rateOn($taxId, Carbon::parse($documentDate)->toDateString());

            return array_merge($line, ['tax_rate' => $rates[$taxId]]);
        }, $lines);
    }

    private function rateOn(int $taxId, string $date): float
    {
        $rate = TaxRate::query()
            ->where('tax_id', $taxId)
            ->whereDate('effective_from', '<=', $date)
            ->orderByDesc('effective_from')
            ->value('rate');
        if ($rate === null) {
            throw ApiException::make('TAX_RATE_NOT_AVAILABLE', 'Belum ada tarif pajak yang berlaku pada tanggal '.Carbon::parse($date)->format('d/m/Y').'. Tambahkan di Pengaturan Perusahaan, tab Pajak.', 422);
        }

        return (float) $rate;
    }

    private function setDefaultWhenRequested(Tax $tax, bool $makeDefault): Tax
    {
        if ($makeDefault && ! $tax->is_default) {
            Tax::query()->where('is_default', true)->update(['is_default' => false]);
            $tax->forceFill(['is_default' => true])->save();
        }

        return $tax->refresh()->load('rates');
    }
}
