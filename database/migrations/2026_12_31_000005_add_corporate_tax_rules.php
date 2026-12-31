<?php

use App\Shared\Permission\PermissionCatalogService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Modul Pajak, Fase 5: masa manfaat fiskal, kompensasi rugi, batas setor PPh 25, dan izin `tax.corporate.*`. */
return new class extends Migration
{
    private const RULES = [
        ['pph_badan.loss_years', 'pph_badan', 'Rugi fiskal boleh dikurangkan paling lama', 5, 'years', '2009-01-01', 'UU PPh Pasal 6 ayat 2'],
        ['pph_25.due_day', 'pph_badan', 'Batas setor angsuran PPh 25, tanggal di bulan berikutnya', 15, 'day', '2025-01-01', 'PMK 81/2024 Pasal 94 ayat 2'],
        ['fiscal_life.group_1', 'pph_badan', 'Masa manfaat fiskal kelompok 1', 4, 'life', '2009-01-01', 'UU PPh Pasal 11 ayat 6 dan PMK 72/2023'],
        ['fiscal_life.group_2', 'pph_badan', 'Masa manfaat fiskal kelompok 2', 8, 'life', '2009-01-01', 'UU PPh Pasal 11 ayat 6 dan PMK 72/2023'],
        ['fiscal_life.group_3', 'pph_badan', 'Masa manfaat fiskal kelompok 3', 16, 'life', '2009-01-01', 'UU PPh Pasal 11 ayat 6 dan PMK 72/2023'],
        ['fiscal_life.group_4', 'pph_badan', 'Masa manfaat fiskal kelompok 4', 20, 'life', '2009-01-01', 'UU PPh Pasal 11 ayat 6 dan PMK 72/2023'],
        ['fiscal_life.building_permanent', 'pph_badan', 'Masa manfaat fiskal bangunan permanen', 20, 'life', '2009-01-01', 'UU PPh Pasal 11 ayat 6'],
        ['fiscal_life.building_temporary', 'pph_badan', 'Masa manfaat fiskal bangunan tidak permanen', 10, 'life', '2009-01-01', 'UU PPh Pasal 11 ayat 6'],
    ];

    public function up(): void
    {
        $catalog = app(PermissionCatalogService::class);
        foreach ((array) config('permissions.matrix_keys', []) as $index => $key) {
            if (str_starts_with((string) $key, 'tax.corporate.')) {
                DB::table('permissions')->updateOrInsert(['key' => $key], $catalog->fromKey($key, $index + 1) + ['created_at' => now(), 'updated_at' => now()]);
            }
        }
        foreach (self::RULES as [$code, $category, $name, $value, $unit, $from, $source]) {
            DB::table('tax_rules')->insert([
                'code' => $code, 'category' => $category, 'name' => $name, 'value' => $value, 'unit' => $unit,
                'effective_from' => $from, 'source' => $source, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('tax_rules')->whereIn('code', array_column(self::RULES, 0))->delete();
        DB::table('permissions')->where('key', 'like', 'tax.corporate.%')->delete();
    }
};
