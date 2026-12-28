<?php

namespace App\Shared\Costing;

/**
 * Harga pokok per unit SETELAH diskon baris dan diskon dokumen.
 *
 * Jurnal tagihan mencatat persediaan sebesar nilai setelah diskon; mutasi stok harus memakai nilai
 * yang sama supaya nilai persediaan di kartu stok cocok dengan buku besar dan HPP tidak terlalu besar.
 */
final class NetUnitCost
{
    /**
     * @param  float  $lineNet  subtotal_after_discount baris
     * @param  float  $linesNetTotal  jumlah subtotal_after_discount semua baris dokumen
     * @param  float  $documentNet  subtotal_after_discount dokumen (setelah diskon header)
     */
    public static function of(float $lineNet, float $quantity, float $linesNetTotal, float $documentNet): float
    {
        if ($quantity <= 0) {
            return 0.0;
        }
        $ratio = $linesNetTotal > 0 ? $documentNet / $linesNetTotal : 1.0;

        return round(max(0.0, $lineNet * $ratio) / $quantity, 6);
    }
}
