<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Koreksi data: jurnal pembalik dari mutasi stok yang dibatalkan ikut di-void.
 *
 * Dulu jurnal asli ditandai void (tidak dihitung laporan) sementara jurnal pembaliknya tetap posted,
 * sehingga pembatalan terhitung dua kali dan persediaan/laba menjadi terlalu besar atau kecil.
 * Hanya menyentuh pembalik yang jurnal aslinya memang void; aman dijalankan berulang.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('stock_movements as reversal')
            ->join('stock_movements as original', 'original.id', '=', 'reversal.reversal_of_id')
            ->join('journal_entries as original_journal', 'original_journal.id', '=', 'original.journal_entry_id')
            ->join('journal_entries as reversal_journal', 'reversal_journal.id', '=', 'reversal.journal_entry_id')
            ->where('original_journal.status', 'void')
            ->where('reversal_journal.status', 'posted')
            ->pluck('reversal_journal.id');

        foreach ($ids->chunk(500) as $chunk) {
            DB::table('journal_entries')->whereIn('id', $chunk->all())->update([
                'status' => 'void',
                'voided_at' => now(),
                'void_reason' => 'Koreksi: jurnal pembalik mutasi stok yang dibatalkan (jurnal asli sudah void).',
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Koreksi data; tidak dikembalikan.
    }
};
