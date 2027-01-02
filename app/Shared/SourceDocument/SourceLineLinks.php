<?php

namespace App\Shared\SourceDocument;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Menyimpan dokumen mengganti semua barisnya. Formulir hanya mengirim isian yang terlihat, jadi tautan baris ke
 * dokumen asal dipindahkan dari baris lama. Tanpa ini, dokumen asal dianggap belum diproses dan bisa dipakai lagi.
 */
class SourceLineLinks
{
    private const COLUMNS = [
        'quotation_line_id', 'sales_order_line_id', 'delivery_order_line_id', 'proforma_invoice_line_id',
        'purchase_request_line_id', 'purchase_order_line_id', 'goods_receipt_line_id',
        'source_line_type', 'source_line_id',
    ];

    /**
     * Baris dicocokkan lewat `id`. Bila tidak ada `id` yang dikenal (halaman lama, atau baris sudah tersimpan ulang),
     * dicocokkan lewat produk yang sama menurut urutannya. Baris yang produknya diganti tidak lagi bertautan.
     *
     * @param  array<int,array<string,mixed>>  $lines
     * @param  Collection<int,covariant Model>  $current
     * @return array<int,array<string,mixed>>
     */
    public static function keep(array $lines, Collection $current): array
    {
        $old = $current->keyBy('id');
        $known = array_filter(array_map(fn (array $line): int => (int) ($line['id'] ?? 0), $lines), fn (int $id): bool => $old->has($id));
        if ($known !== []) {
            // `pull`: satu baris lama hanya untuk satu baris baru, supaya baris ganda tidak memakai sumber yang sama dua kali.
            return array_map(fn (array $line): array => self::copy($line, $old->pull((int) ($line['id'] ?? 0))), $lines);
        }

        $unused = $current->sortBy('id')->values()->all();

        return array_map(function (array $line) use (&$unused): array {
            foreach ($unused as $index => $source) {
                // Baris tanpa produk (jasa) hanya bisa dikenali dari keterangannya.
                if (self::sameProduct($line, $source) && ($source->getAttribute('product_id') !== null || ($line['description'] ?? null) === $source->getAttribute('description'))) {
                    unset($unused[$index]);

                    return self::copy($line, $source);
                }
            }

            return $line;
        }, $lines);
    }

    /** @param  array<string,mixed>  $line */
    private static function copy(array $line, ?Model $source): array
    {
        // Pengirim yang menyebut tautannya sendiri (misalnya lewat API) tidak ditimpa.
        if ($source === null || ! self::sameProduct($line, $source) || array_intersect(self::COLUMNS, array_keys($line)) !== []) {
            return $line;
        }

        return [...$line, ...array_filter($source->only(self::COLUMNS), fn ($value): bool => $value !== null)];
    }

    /** @param  array<string,mixed>  $line */
    private static function sameProduct(array $line, Model $source): bool
    {
        return (int) ($line['product_id'] ?? 0) === (int) $source->getAttribute('product_id');
    }
}
