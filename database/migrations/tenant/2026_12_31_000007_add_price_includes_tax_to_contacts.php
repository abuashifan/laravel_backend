<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->table('contacts', function (Blueprint $table) {
            // Isian awal "harga sudah termasuk PPN" untuk dokumen baru dengan kontak ini.
            $table->boolean('price_includes_tax')->default(false)->after('construction_certificate');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('contacts', function (Blueprint $table) {
            $table->dropColumn('price_includes_tax');
        });
    }
};
