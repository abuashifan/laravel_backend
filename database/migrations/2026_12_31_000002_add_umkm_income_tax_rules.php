<?php

use App\Shared\Permission\PermissionCatalogService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Modul Pajak, Fase 2: jangka waktu skema final, tanggal setor, dan izin `tax.umkm.*`. */
return new class extends Migration
{
    public function up(): void
    {
        $catalog = app(PermissionCatalogService::class);
        foreach ((array) config('permissions.matrix_keys', []) as $index => $key) {
            if (str_starts_with((string) $key, 'tax.umkm.')) {
                DB::table('permissions')->updateOrInsert(['key' => $key], $catalog->fromKey($key, $index + 1) + [
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        foreach ($this->rules() as [$code, $name, $value, $unit, $entities, $from, $source]) {
            DB::table('tax_rules')->insert([
                'code' => 'pph_final_umkm.'.$code, 'category' => 'pph_final_umkm', 'name' => $name, 'value' => $value, 'unit' => $unit,
                'conditions' => $entities ? json_encode(['entity_types' => $entities]) : null,
                'effective_from' => $from, 'source' => $source, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('tax_rules')->whereIn('code', array_map(fn (array $rule): string => 'pph_final_umkm.'.$rule[0], $this->rules()))->delete();
        DB::table('permissions')->where('key', 'like', 'tax.umkm.%')->delete();
    }

    /** @return list<array{string,string,int,string,?list<string>,string,string}> */
    private function rules(): array
    {
        return [
            ['due_day', 'Batas setor sendiri, tanggal di bulan berikutnya', 15, 'day', null, '2023-12-29', 'PMK 164/2023 Pasal 7 ayat 2'],
            ['years_cooperative', 'Lama boleh memakai skema final: koperasi', 4, 'years', ['cooperative'], '2022-12-20', 'PP 55/2022 Pasal 59, PP 20/2026 Pasal 57 ayat 2'],
            ['years_partnership', 'Lama boleh memakai skema final: CV dan firma', 4, 'years', ['partnership'], '2022-12-20', 'PP 55/2022 Pasal 59, PP 20/2026 Pasal II'],
            ['years_company', 'Lama boleh memakai skema final: PT', 3, 'years', ['company'], '2022-12-20', 'PP 55/2022 Pasal 59, PP 20/2026 Pasal II'],
            ['years_other', 'Lama boleh memakai skema final: BUMDes', 4, 'years', ['other'], '2022-12-20', 'PP 55/2022 Pasal 59, PP 20/2026 Pasal II'],
            ['cooperative_until', 'Koperasi yang masa lamanya habis 2024-2029, boleh sampai tahun pajak', 2029, 'year', ['cooperative'], '2026-04-22', 'PP 20/2026 Pasal II angka 1 huruf b'],
        ];
    }
};
