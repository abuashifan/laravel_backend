<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Bulan yang PPh finalnya sudah dibayar dan dijurnal di luar menu Pajak: status `settled`, jumlahnya di `due_amount`. */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection('tenant')->table('tax_umkm_months', fn (Blueprint $table) => $table->string('settled_note', 200)->nullable()->after('due_amount'));
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('tax_umkm_months', fn (Blueprint $table) => $table->dropColumn('settled_note'));
    }
};
