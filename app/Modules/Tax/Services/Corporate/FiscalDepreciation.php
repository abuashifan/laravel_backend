<?php

namespace App\Modules\Tax\Services\Corporate;

use App\Modules\Tax\Models\TaxFiscalAsset;

/**
 * Penyusutan menurut pajak untuk satu harta (UU PPh Pasal 11, PMK 72/2023), tanpa database.
 *
 * Mulai di bulan perolehan, tanpa nilai residu. Harta yang dilepas: sisa nilai bukunya dibebankan di tahun pelepasan.
 */
class FiscalDepreciation
{
    /**
     * @param  string  $acquired  YYYY-MM-DD
     * @param  float|null  $life  tahun; null = tidak disusutkan
     * @param  string|null  $disposed  YYYY-MM-DD
     * @return array{opening:float,depreciation:float,months:int,released:float,closing:float} `released` = nilai buku yang dibebankan saat dilepas
     */
    public function year(int $year, float $cost, string $acquired, ?float $life, string $method, ?string $disposed = null): array
    {
        $start = ((int) substr($acquired, 0, 4)) * 12 + (int) substr($acquired, 5, 2) - 1;
        $from = $year * 12;
        $disposedYear = $disposed === null ? null : (int) substr($disposed, 0, 4);
        if ($start > $from + 11 || ($disposedYear !== null && $disposedYear < $year)) {
            return ['opening' => 0.0, 'depreciation' => 0.0, 'months' => 0, 'released' => 0.0, 'closing' => 0.0];
        }
        $opening = $start >= $from ? 0.0 : round($cost - $this->accumulated($year - 1, $cost, $start, $life, $method), 2);
        $book = $start >= $from ? $cost : $opening;
        if ($disposedYear === $year) {
            return ['opening' => $opening, 'depreciation' => 0.0, 'months' => 0, 'released' => $book, 'closing' => 0.0];
        }
        $closing = round($cost - $this->accumulated($year, $cost, $start, $life, $method), 2);

        return ['opening' => $opening, 'depreciation' => round($book - $closing, 2) + 0.0, 'months' => $this->months($year, $start, $life), 'released' => 0.0, 'closing' => $closing + 0.0];
    }

    /** Jumlah penyusutan sejak perolehan sampai akhir tahun `$until`. */
    private function accumulated(int $until, float $cost, int $start, ?float $life, string $method): float
    {
        if ($life === null) {
            return 0.0;
        }
        $total = (int) round($life * 12);
        $elapsed = min($total, ($until + 1) * 12 - $start);
        if ($elapsed >= $total) {
            return $cost;
        }
        if ($elapsed <= 0) {
            return 0.0;
        }
        if ($method !== TaxFiscalAsset::DECLINING) {
            return round($cost / $total * $elapsed, 2);
        }
        // Tarif saldo menurun dua kali garis lurus. Sisanya habis di tahun terakhir masa manfaat.
        $rate = 2 / $life;
        $book = $cost - $cost * $rate * $this->months(intdiv($start, 12), $start, $life) / 12;
        for ($year = intdiv($start, 12) + 1; $year <= $until; $year++) {
            $book -= $book * $rate;
        }

        return round($cost - $book, 2);
    }

    private function months(int $year, int $start, ?float $life): int
    {
        if ($life === null) {
            return 0;
        }
        $end = $start + (int) round($life * 12);

        return max(0, min($end, ($year + 1) * 12) - max($start, $year * 12));
    }
}
