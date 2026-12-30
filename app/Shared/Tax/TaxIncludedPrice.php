<?php

namespace App\Shared\Tax;

/**
 * Harga yang diketik di dokumen sudah termasuk PPN. Yang dibayar tidak berubah; PPN dikeluarkan dari harga
 * dengan tarif/(100+tarif), sehingga nilai baris (penjualan, stok, retur, laporan) selalu tanpa PPN.
 */
final class TaxIncludedPrice
{
    /** Pilihan ini hanya berarti pada dokumen kena PPN. @param  array<string,mixed>  $header */
    public static function applies(array $header): bool
    {
        return (bool) ($header['is_taxable'] ?? false) && (bool) ($header['tax_included'] ?? false);
    }

    /**
     * Baris hasil hitungan biasa, diubah menjadi nilai tanpa PPN. Diskon ikut dibersihkan dari PPN supaya
     * akun diskon tidak berisi pajak.
     *
     * @param  array<string,mixed>  $line
     * @return array<string,mixed>
     */
    public static function line(array $line, int $precision): array
    {
        $rate = (float) ($line['tax_rate'] ?? 0);
        $payable = (float) $line['subtotal_after_discount'];
        $tax = round($payable * $rate / (100 + $rate), $precision);
        $discount = round((float) $line['discount_amount'] * 100 / (100 + $rate), $precision);
        $subtotal = round($payable - $tax, $precision);

        return array_merge($line, [
            'gross_amount' => round($subtotal + $discount, $precision),
            'discount_amount' => $discount,
            'subtotal_after_discount' => $subtotal,
            'tax_amount' => $tax,
            'line_total' => $payable,
        ]);
    }
}
