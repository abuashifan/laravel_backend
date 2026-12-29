<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->create('taxes', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            // Pajak yang dipilih otomatis saat form ditandai kena PPN.
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Satu pajak punya banyak tarif bertanggal, supaya perubahan aturan tidak mengubah dokumen lama.
        Schema::connection('tenant')->create('tax_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tax_id')->constrained('taxes')->cascadeOnDelete();
            $table->decimal('rate', 8, 4);
            $table->date('effective_from');
            $table->timestamps();

            $table->unique(['tax_id', 'effective_from']);
        });

        // Tarif awal. Sejak 2025 tarif resminya 12%, tetapi untuk barang/jasa biasa dasar pengenaannya
        // 11/12 dari harga jual (PMK 131/2024), jadi efektif tetap 11% dari harga jual.
        $now = now();
        $taxes = [
            ['name' => 'PPN', 'is_default' => true, 'rates' => ['2010-04-01' => 10, '2022-04-01' => 11]],
            ['name' => 'PPN Barang Mewah', 'is_default' => false, 'rates' => ['2025-01-01' => 12]],
        ];
        foreach ($taxes as $tax) {
            $taxId = DB::connection('tenant')->table('taxes')->insertGetId([
                'name' => $tax['name'], 'is_default' => $tax['is_default'], 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($tax['rates'] as $from => $rate) {
                DB::connection('tenant')->table('tax_rates')->insert([
                    'tax_id' => $taxId, 'rate' => $rate, 'effective_from' => $from, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('tax_rates');
        Schema::connection('tenant')->dropIfExists('taxes');
    }
};
