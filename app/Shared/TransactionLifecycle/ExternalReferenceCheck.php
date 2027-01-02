<?php

namespace App\Shared\TransactionLifecycle;

use App\Shared\Exceptions\ConfirmationRequiredException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Nomor bukti asli (`external_reference`) yang sama untuk kontak yang sama
 * biasanya berarti satu transaksi dicatat dua kali. Bisa juga memang benar,
 * mis. satu pesanan dibayar dua kali, jadi pengguna hanya diminta memastikan.
 */
class ExternalReferenceCheck
{
    public const CONFIRM_FIELD = 'confirm_duplicate_reference';

    /**
     * @param  array<string,mixed>  $data  Isian dokumen; tanda konfirmasinya dibuang dari hasil karena bukan kolom tabel.
     * @param  Model  $document  Dokumen yang diedit, atau model kosong saat membuat baru.
     * @return array<string,mixed>
     */
    public static function apply(array $data, Model $document, string $numberColumn, string $dateColumn, string $contactColumn = 'contact_id'): array
    {
        $confirmed = (bool) ($data[self::CONFIRM_FIELD] ?? false);
        unset($data[self::CONFIRM_FIELD]);

        if (array_key_exists('external_reference', $data)) {
            $data['external_reference'] = trim((string) $data['external_reference']) ?: null;
        }

        $reference = (string) ($data['external_reference'] ?? $document->getAttribute('external_reference'));
        $contactId = array_key_exists($contactColumn, $data) ? $data[$contactColumn] : $document->getAttribute($contactColumn);
        if (array_key_exists('external_reference', $data) && $data['external_reference'] === null) {
            return $data;
        }

        $isUnchanged = $document->exists
            && mb_strtolower($reference) === mb_strtolower((string) $document->getAttribute('external_reference'))
            && (int) $contactId === (int) $document->getAttribute($contactColumn);
        if ($confirmed || $reference === '' || $isUnchanged) {
            return $data;
        }

        $duplicate = $document->newQuery()
            ->whereRaw('LOWER(external_reference) = ?', [mb_strtolower($reference)])
            ->where($contactColumn, $contactId ?: null)
            ->where('status', '!=', 'void')
            ->when($document->exists, fn ($query) => $query->whereKeyNot($document->getKey()))
            ->orderByDesc('id')
            ->first();
        if (! $duplicate) {
            return $data;
        }

        $number = (string) $duplicate->getAttribute($numberColumn);
        $date = Carbon::parse($duplicate->getAttribute($dateColumn));

        throw new ConfirmationRequiredException(
            'EXTERNAL_REFERENCE_DUPLICATE',
            "Nomor bukti {$reference} sudah dipakai di {$number} tanggal {$date->format('d/m/Y')}".($contactId ? ' untuk kontak yang sama' : '').'. Pastikan ini bukan transaksi yang sama.',
            self::CONFIRM_FIELD,
            ['duplicate' => ['id' => (int) $duplicate->getKey(), 'number' => $number, 'date' => $date->toDateString()]],
        );
    }

    /** @return array<string,array<int,string>> */
    public static function rules(): array
    {
        return [
            'external_reference' => ['nullable', 'string', 'max:190'],
            self::CONFIRM_FIELD => ['sometimes', 'boolean'],
        ];
    }
}
