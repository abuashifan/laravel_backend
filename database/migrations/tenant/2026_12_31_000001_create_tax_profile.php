<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Modul Pajak, Fase 0: profil pajak perusahaan dan identitas pajak kontak. */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection('tenant')->create('tax_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('entity_type', 30)->nullable();
            $table->unsignedSmallInteger('registered_year')->nullable();
            // final = PPh final UMKM, general = tarif umum.
            $table->string('income_tax_scheme', 20)->nullable();
            $table->string('nitku', 22)->nullable();
            $table->string('signer_name')->nullable();
            $table->string('signer_position')->nullable();
            $table->string('signer_tax_number', 16)->nullable();
            $table->timestamps();
        });

        Schema::connection('tenant')->table('contacts', function (Blueprint $table) {
            $table->string('tax_id_type', 10)->nullable()->after('tax_number');
            $table->string('construction_certificate', 20)->nullable()->after('tax_id_type');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('contacts', function (Blueprint $table) {
            $table->dropColumn(['tax_id_type', 'construction_certificate']);
        });
        Schema::connection('tenant')->dropIfExists('tax_profiles');
    }
};
