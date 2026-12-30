<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Modul Pajak, Fase 4: kode objek pajak yang diminta Coretax di setiap bukti potong. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->table('tax_withholdings', function (Blueprint $table) {
            // Kosong = memakai usulan dari jenis PPh-nya, lihat CoretaxSlipExportService.
            $table->string('tax_object_code', 9)->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('tax_withholdings', function (Blueprint $table) {
            $table->dropColumn('tax_object_code');
        });
    }
};
