<?php

namespace App\Shared\TransactionLifecycle;

use App\Shared\Exceptions\ApiException;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Satu dokumen hanya boleh diproses satu permintaan pada satu waktu.
 *
 * Model yang diterima service dibaca controller SEBELUM transaksi dimulai. Kalau
 * dua orang menekan Posting bersamaan, keduanya membaca status "draft" dan
 * keduanya lolos pemeriksaan: jurnal dan stok tercatat dua kali. Di sini baris
 * dokumennya dikunci dulu lalu dibaca ulang, sehingga permintaan kedua menunggu
 * dan memeriksa status yang sudah berubah. Karena itu semua pemeriksaan status
 * harus berada DI DALAM closure.
 */
final class DocumentLock
{
    /** Ulangan saat Postgres membatalkan salah satu pihak yang saling menunggu (deadlock). */
    private const ATTEMPTS = 3;

    /** @var array<string,true> Dokumen yang sedang dikunci permintaan ini. */
    private static array $held = [];

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult
     */
    public static function run(Model $document, Closure $work): mixed
    {
        $connection = $document->getConnection();
        $key = $connection->getName().'|'.$document->getTable().'|'.$document->getKey();

        // Panggilan bersarang (edit -> posting ulang) sudah memegang kuncinya, dan
        // perubahan yang belum disimpan pada modelnya tidak boleh tertimpa.
        if (isset(self::$held[$key]) && $connection->transactionLevel() > 0) {
            return $connection->transaction($work);
        }

        return $connection->transaction(function () use ($document, $work, $key): mixed {
            self::lockAndRefresh($document);
            self::$held[$key] = true;

            try {
                return $work();
            } finally {
                unset(self::$held[$key]);
            }
        }, self::ATTEMPTS);
    }

    /**
     * Kunci dokumen asal (mis. pengiriman yang difaktur) dan pastikan masih
     * berlaku, supaya tidak dibatalkan orang lain di tengah posting turunannya.
     *
     * @param  class-string<Model>  $model
     */
    public static function source(string $model, int|string|null $id, string $label): void
    {
        if (! $id) {
            return;
        }

        $source = $model::query()->lockForUpdate()->find($id);
        if (! $source instanceof Model || in_array($source->getAttribute('status'), ['draft', 'void', 'cancelled'], true)) {
            throw ApiException::make('SOURCE_DOCUMENT_NOT_ACTIVE', $label.' asal dokumen ini sudah dibatalkan atau belum diposting.', 422);
        }
    }

    private static function lockAndRefresh(Model $document): void
    {
        // Lewat query biasa (dengan scope hapus): dokumen yang baru saja dihapus
        // orang lain dianggap tidak ada lagi.
        $fresh = $document->newQuery()->lockForUpdate()->find($document->getKey());
        if (! $fresh instanceof Model) {
            throw (new ModelNotFoundException)->setModel($document::class, [$document->getKey()]);
        }

        $document->exists = true;
        $document->setRawAttributes($fresh->getAttributes(), true);
        $document->load(array_keys(array_diff_key($document->getRelations(), ['pivot' => true])));
    }
}
