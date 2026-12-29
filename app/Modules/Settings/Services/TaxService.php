<?php

namespace App\Modules\Settings\Services;

use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Models\ProductReferencePrice;
use App\Modules\Settings\Models\Tax;
use App\Modules\Settings\Models\TaxRate;
use App\Shared\Exceptions\ApiException;
use App\Shared\Tenant\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

/**
 * Daftar PPN beserta riwayat tarifnya, dan penerapannya ke baris dokumen.
 */
class TaxService
{
    public function __construct(
        private readonly CompanySettingService $settings,
        private readonly TenantContext $tenantContext,
    ) {}

    /** @return Collection<int,Tax> */
    public function list(): Collection
    {
        return Tax::query()->with('rates')->orderByDesc('is_default')->orderBy('name')->get();
    }

    /** @param  array{name:string,rate:float|int|string,effective_from:string}  $data */
    public function create(array $data): Tax
    {
        return DB::connection('tenant')->transaction(function () use ($data): Tax {
            $tax = Tax::query()->create(['name' => trim($data['name']), 'is_active' => true, 'is_default' => false]);
            $tax->rates()->create(['rate' => $data['rate'], 'effective_from' => $data['effective_from']]);

            return $tax->load('rates');
        });
    }

    /** @param  array{name?:string,is_active?:bool}  $data */
    public function update(Tax $tax, array $data): Tax
    {
        return DB::connection('tenant')->transaction(function () use ($tax, $data): Tax {
            if (array_key_exists('name', $data)) {
                $tax->name = trim($data['name']);
            }
            if (array_key_exists('is_active', $data)) {
                $tax->is_active = (bool) $data['is_active'];
            }
            if ($tax->is_default && ! $tax->is_active) {
                throw ApiException::make('DEFAULT_TAX_MUST_BE_ACTIVE', 'PPN bawaan produk tidak bisa dinonaktifkan.', 422);
            }
            $tax->save();

            return $tax->load('rates');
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
     * Produk yang punya PPN sendiri, beserta harga acuannya. Form transaksi memakainya untuk menampilkan
     * PPN yang sama dengan hitungan server.
     *
     * @return Collection<int,Product>
     */
    public function productTaxes(): Collection
    {
        return Product::query()->whereNotNull('tax_id')->with('referencePrices:id,product_id,price,effective_from')->get(['id', 'tax_id']);
    }

    /**
     * Pajak baris dokumen penjualan. Dokumen kena PPN: jenis PPN milik produk didahulukan, lalu yang dikirim di
     * baris (PPN biasa); tarifnya yang berlaku pada tanggal dokumen, apa pun persen yang dikirim. Dokumen lain dan
     * baris tanpa jenis PPN memakai persen yang diisi manual.
     *
     * @param  array<int,array<string,mixed>>  $lines
     * @return array<int,array<string,mixed>>
     */
    public function applyToLines(array $lines, bool $isTaxable, mixed $documentDate): array
    {
        $date = Carbon::parse($documentDate)->toDateString();
        $productTaxes = $this->productTaxesFor($lines);

        return array_map(function (array $line) use ($isTaxable, $date, $productTaxes): array {
            $productId = (int) ($line['product_id'] ?? 0);
            $tax = $isTaxable ? $productTaxes->get($productId) ?? $this->find($line['tax_id'] ?? null) : null;
            if (! $tax) {
                return array_merge($line, ['tax_id' => null, 'tax_reference_price' => null]);
            }

            return array_merge($line, [
                'tax_id' => $tax->id,
                'tax_rate' => $this->rateOn($tax->id, $date),
                'tax_reference_price' => $tax->usesMargin() ? $this->referencePriceOn($productId, $date) : null,
            ]);
        }, $lines);
    }

    /**
     * Pajak baris dokumen pembelian: selalu persen dari harga beli. `tax_is_creditable` false berarti PPN-nya
     * menjadi bagian harga pokok: pembelian perusahaan bukan PKP, dan barang yang PPN jualnya memakai besaran
     * tertentu (PMK 62/2022 Pasal 9 ayat 2).
     *
     * @param  array<int,array<string,mixed>>  $lines
     * @return array<int,array<string,mixed>>
     */
    public function applyToPurchaseLines(array $lines, bool $isTaxable, mixed $documentDate): array
    {
        $date = Carbon::parse($documentDate)->toDateString();
        $productTaxes = $this->productTaxesFor($lines);
        $company = $this->tenantContext->company();
        $isTaxableCompany = $company && (bool) $this->settings->getOrCreateModuleSetting($company)->tax_enabled;

        return array_map(function (array $line) use ($isTaxable, $date, $productTaxes, $isTaxableCompany): array {
            $productTax = $productTaxes->get((int) ($line['product_id'] ?? 0));
            $usesMargin = (bool) $productTax?->usesMargin();
            $line['tax_is_creditable'] = $isTaxableCompany && ! $usesMargin;
            $tax = $isTaxable ? ($usesMargin ? null : $productTax) ?? $this->find($line['tax_id'] ?? null) : null;
            if (! $tax) {
                return array_merge($line, ['tax_id' => null]);
            }
            if ($tax->usesMargin()) {
                throw ApiException::make('TAX_FOR_SALES_ONLY', $tax->name.' hanya untuk penjualan. Pilih jenis PPN lain untuk pembelian.', 422);
            }

            return array_merge($line, ['tax_id' => $tax->id, 'tax_rate' => $this->rateOn($tax->id, $date)]);
        }, $lines);
    }

    /**
     * @param  array<int,array<string,mixed>>  $lines
     * @return SupportCollection<int,Tax>
     */
    private function productTaxesFor(array $lines): SupportCollection
    {
        $taxIds = Product::query()->whereIn('id', array_filter(array_column($lines, 'product_id')))->whereNotNull('tax_id')->pluck('tax_id', 'id');
        $taxes = $taxIds->isEmpty() ? collect() : Tax::query()->whereIn('id', $taxIds->unique())->get()->keyBy('id');

        return $taxIds->map(fn ($taxId) => $taxes->get($taxId))->filter();
    }

    private function find(mixed $taxId): ?Tax
    {
        return (int) $taxId > 0 ? Tax::query()->findOrFail((int) $taxId) : null;
    }

    private function referencePriceOn(int $productId, string $date): float
    {
        $price = ProductReferencePrice::query()
            ->where('product_id', $productId)
            ->whereDate('effective_from', '<=', $date)
            ->orderByDesc('effective_from')
            ->value('price');
        if ($price === null) {
            $name = Product::query()->whereKey($productId)->value('product_name') ?? 'produk ini';
            throw ApiException::make('REFERENCE_PRICE_NOT_AVAILABLE', 'Harga acuan (HJE) '.$name.' belum ada untuk tanggal '.Carbon::parse($date)->format('d/m/Y').'. Tambahkan di data produk.', 422);
        }

        return (float) $price;
    }

    private function rateOn(int $taxId, string $date): float
    {
        $rate = TaxRate::query()
            ->where('tax_id', $taxId)
            ->whereDate('effective_from', '<=', $date)
            ->orderByDesc('effective_from')
            ->value('rate');
        if ($rate === null) {
            throw ApiException::make('TAX_RATE_NOT_AVAILABLE', 'Belum ada tarif pajak yang berlaku pada tanggal '.Carbon::parse($date)->format('d/m/Y').'. Tambahkan di data produk, bagian Jenis PPN.', 422);
        }

        return (float) $rate;
    }
}
