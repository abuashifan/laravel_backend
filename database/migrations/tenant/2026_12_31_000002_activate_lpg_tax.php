<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Jenis PPN ditentukan di tiap produk, jadi PPN LPG 3 kg langsung bisa dipilih di sana tanpa diaktifkan dulu di
 * Pengaturan.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        DB::connection('tenant')->table('taxes')->where('method', 'margin_included')->update(['is_active' => true]);
    }

    public function down(): void
    {
        // Status sebelumnya tidak dicatat; membiarkannya aktif tidak mengubah hitungan apa pun.
    }
};
