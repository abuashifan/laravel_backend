<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->table('sales_invoices', function (Blueprint $table) {
            // Alasan faktur dibuat tanpa PPN. Tidak wajib; dipakai laporan Selisih Omzet dan PPN.
            $table->string('untaxed_reason')->nullable()->after('tax_included');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('sales_invoices', function (Blueprint $table) {
            $table->dropColumn('untaxed_reason');
        });
    }
};
