<?php

use App\Shared\Permission\PermissionCatalogService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Modul Pajak, Fase 6: PTKP, biaya jabatan, tabel tarif PPh 21, dan izin `tax.payroll.*`. */
return new class extends Migration
{
    private const PTKP = 'UU PPh Pasal 7 ayat 1 dan PMK 168/2023 Pasal 9';

    private const RULES = [
        ['pph_21.ptkp_self', 'PTKP diri sendiri, setahun', 54000000, 'amount', '2024-01-01', self::PTKP],
        ['pph_21.ptkp_married', 'Tambahan PTKP bila kawin, setahun', 4500000, 'amount', '2024-01-01', self::PTKP],
        ['pph_21.ptkp_dependent', 'Tambahan PTKP per tanggungan (paling banyak 3), setahun', 4500000, 'amount', '2024-01-01', self::PTKP],
        ['pph_21.occupation_rate', 'Biaya jabatan dari penghasilan bruto', 5, 'percent', '2024-01-01', 'PMK 168/2023 Pasal 10'],
        ['pph_21.occupation_month', 'Biaya jabatan paling banyak sebulan', 500000, 'amount', '2024-01-01', 'PMK 168/2023 Pasal 10'],
        ['pph_21.occupation_year', 'Biaya jabatan paling banyak setahun', 6000000, 'amount', '2024-01-01', 'PMK 168/2023 Pasal 10'],
        ['pph_21.daily_limit', 'Batas upah sehari untuk tarif harian', 2500000, 'amount', '2024-01-01', 'PMK 168/2023 Pasal 12 ayat 2'],
        ['pph_21.service_base', 'Bagian imbalan yang kena pajak untuk bukan pegawai dan upah harian di atas batas', 50, 'percent', '2024-01-01', 'PMK 168/2023 Pasal 12 ayat 2 dan 3'],
        ['pph_21.no_tax_id', 'Pajak bila penerima tidak punya NIK atau NPWP', 120, 'percent', '2009-01-01', 'UU PPh Pasal 21 ayat 5a'],
        ['pph_21.due_day', 'Batas setor PPh 21, tanggal di bulan berikutnya', 15, 'day', '2025-01-01', 'PMK 81/2024 Pasal 94 ayat 2'],
        ['spt_21.due_day', 'Batas lapor SPT Masa PPh 21, tanggal di bulan berikutnya', 20, 'day', '2025-01-01', 'PMK 81/2024 Pasal 171 ayat 1'],
    ];

    /** Tabel tarif: berlaku sejak dan dasarnya. Isinya di database/data/pph21_brackets.csv. */
    private const TABLES = [
        'ter_monthly_a' => ['2024-01-01', 'PP 58/2023 Lampiran huruf A'],
        'ter_monthly_b' => ['2024-01-01', 'PP 58/2023 Lampiran huruf B'],
        'ter_monthly_c' => ['2024-01-01', 'PP 58/2023 Lampiran huruf C'],
        'ter_daily' => ['2024-01-01', 'PP 58/2023 Lampiran huruf D'],
        'pasal_17' => ['2022-01-01', 'UU PPh Pasal 17 ayat 1 huruf a'],
    ];

    public function up(): void
    {
        $catalog = app(PermissionCatalogService::class);
        foreach ((array) config('permissions.matrix_keys', []) as $index => $key) {
            if (str_starts_with((string) $key, 'tax.payroll.')) {
                DB::table('permissions')->updateOrInsert(['key' => $key], $catalog->fromKey($key, $index + 1) + ['created_at' => now(), 'updated_at' => now()]);
            }
        }
        foreach (self::RULES as [$code, $name, $value, $unit, $from, $source]) {
            DB::table('tax_rules')->insert([
                'code' => $code, 'category' => 'pph_21', 'name' => $name, 'value' => $value, 'unit' => $unit,
                'effective_from' => $from, 'source' => $source, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // Tarif berlapis: satu baris per lapisan. Perubahan tarif = set baris baru dengan tanggal berlaku baru.
        Schema::create('tax_brackets', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30);
            $table->date('effective_from');
            $table->decimal('above', 18, 2);
            $table->decimal('up_to', 18, 2)->nullable();
            $table->decimal('rate', 7, 4);
            $table->string('source');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['code', 'effective_from', 'above']);
        });
        $rows = array_map(str_getcsv(...), file(database_path('data/pph21_brackets.csv'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        DB::table('tax_brackets')->insert(array_map(fn (array $row): array => [
            'code' => $row[0], 'above' => $row[1], 'up_to' => $row[2] === '' ? null : $row[2], 'rate' => $row[3],
            'effective_from' => self::TABLES[$row[0]][0], 'source' => self::TABLES[$row[0]][1], 'created_at' => now(), 'updated_at' => now(),
        ], array_slice($rows, 1)));
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_brackets');
        DB::table('tax_rules')->where('category', 'pph_21')->delete();
        DB::table('permissions')->where('key', 'like', 'tax.payroll.%')->delete();
    }
};
