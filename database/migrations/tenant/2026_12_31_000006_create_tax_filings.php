<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Modul Pajak, Fase 4: SPT yang ditandai pengguna sudah dilaporkan. */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection('tenant')->create('tax_filings', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            // Masa pajak YYYY-MM, atau YYYY untuk SPT Tahunan.
            $table->string('period', 7);
            $table->date('filed_on');
            $table->string('receipt_number', 60)->nullable();
            $table->string('note', 500)->nullable();
            // Pajak menurut Finlite saat ditandai, untuk mengenali angka yang berubah setelah dilaporkan.
            $table->decimal('amount', 18, 2)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['kind', 'period']);
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('tax_filings');
    }
};
