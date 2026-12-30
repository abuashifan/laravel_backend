<?php

use App\Shared\Permission\PermissionCatalogService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Modul Pajak, Fase 3: aturan tambahan untuk pemotongan PPh dan izin `tax.withholding.*`. */
return new class extends Migration
{
    private const RULES = [
        ['pph_4_2.umkm', 'pph_4_2', 'Jasa dari usaha kecil yang punya Surat Keterangan PPh final', 0.5, 'percent', '2023-12-29', 'PMK 164/2023 Pasal 8 ayat 1'],
        ['pph_23.due_day', 'pph_23', 'Batas setor PPh 23, tanggal di bulan berikutnya', 15, 'day', '2025-01-01', 'PMK 81/2024 Pasal 94 ayat 2'],
        ['pph_4_2.due_day', 'pph_4_2', 'Batas setor PPh 4(2), tanggal di bulan berikutnya', 15, 'day', '2025-01-01', 'PMK 81/2024 Pasal 94 ayat 2'],
    ];

    public function up(): void
    {
        $catalog = app(PermissionCatalogService::class);
        foreach ((array) config('permissions.matrix_keys', []) as $index => $key) {
            if (str_starts_with((string) $key, 'tax.withholding.')) {
                DB::table('permissions')->updateOrInsert(['key' => $key], $catalog->fromKey($key, $index + 1) + [
                    'created_at' => now(), 'updated_at' => now(),
                ]);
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
        DB::table('permissions')->where('key', 'like', 'tax.withholding.%')->delete();
    }
};
