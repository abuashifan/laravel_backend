<?php

namespace App\Shared\Reports;

use App\Shared\SourceDocument\SourceType;
use Illuminate\Database\Query\Builder;

/**
 * Cara laporan memperlakukan jurnal penutup tahun buku.
 *
 * Jurnal penutup menolkan akun pendapatan dan beban pada hari terakhir tahun buku.
 * Dua aturan supaya angkanya tetap masuk akal:
 *  - laporan kegiatan (laba rugi, anggaran, omzet pajak) tidak pernah membacanya,
 *    kalau tidak laba tahun yang sudah ditutup menjadi nol;
 *  - laporan posisi "per tanggal" baru membacanya SETELAH tanggal penutup, sehingga
 *    Neraca per 31 Desember sama sebelum dan sesudah tahun ditutup, dan laba masuk
 *    Laba Ditahan mulai 1 Januari.
 */
final class ClosingEntries
{
    public static function exclude(Builder $query, string $journalAlias = 'je'): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereNull($journalAlias.'.source_type')
            ->orWhere($journalAlias.'.source_type', '!=', SourceType::CLOSING_ENTRY));
    }

    /** Abaikan jurnal penutup yang tanggalnya sama dengan (atau setelah) tanggal akhir laporan. */
    public static function onlyBefore(Builder $query, ?string $endDate, string $journalAlias = 'je'): Builder
    {
        if (! $endDate) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q
            ->whereNull($journalAlias.'.source_type')
            ->orWhere($journalAlias.'.source_type', '!=', SourceType::CLOSING_ENTRY)
            ->orWhereDate($journalAlias.'.journal_date', '<', $endDate));
    }
}
