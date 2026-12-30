<?php

use App\Shared\Permission\PermissionCatalogService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modul Pajak, Fase 4: hari libur untuk menggeser tenggat, batas lapor, dan izin `tax.calendar.*`.
 *
 * Hari libur tahun berikutnya ditambah lewat migrasi baru setelah SKB-nya terbit (biasanya bulan September).
 */
return new class extends Migration
{
    private const RULES = [
        ['ppn.due_day', 'Batas setor dan lapor PPN, akhir bulan berikutnya', 31, 'day', 'PMK 81/2024 Pasal 94 ayat 3 dan Pasal 171 ayat 13'],
        ['spt_unifikasi.due_day', 'Batas lapor SPT Masa PPh Unifikasi (PPh 23 dan 4(2)), tanggal di bulan berikutnya', 20, 'day', 'PMK 81/2024 Pasal 171 ayat 1'],
        ['spt_tahunan.individual', 'Batas lapor SPT Tahunan orang pribadi, sejak tahun pajak berakhir', 3, 'months', 'PMK 81/2024 Pasal 169 ayat 1'],
        ['spt_tahunan.corporate', 'Batas lapor SPT Tahunan badan usaha, sejak tahun pajak berakhir', 4, 'months', 'PMK 81/2024 Pasal 169 ayat 2'],
    ];

    /** SKB 3 Menteri. Yang bertanda true adalah cuti bersama. */
    private const HOLIDAYS = [
        'SKB 3 Menteri 19 September 2025 (Menag 1497/2025)' => [
            ['2026-01-01', 'Tahun Baru 2026'], ['2026-01-16', 'Isra Mikraj'], ['2026-02-16', 'Tahun Baru Imlek', true], ['2026-02-17', 'Tahun Baru Imlek'],
            ['2026-03-18', 'Nyepi', true], ['2026-03-19', 'Nyepi'], ['2026-03-20', 'Idulfitri', true], ['2026-03-21', 'Idulfitri'], ['2026-03-22', 'Idulfitri'],
            ['2026-03-23', 'Idulfitri', true], ['2026-03-24', 'Idulfitri', true], ['2026-04-03', 'Wafat Yesus Kristus'], ['2026-04-05', 'Paskah'],
            ['2026-05-01', 'Hari Buruh'], ['2026-05-14', 'Kenaikan Yesus Kristus'], ['2026-05-15', 'Kenaikan Yesus Kristus', true], ['2026-05-27', 'Iduladha'],
            ['2026-05-28', 'Iduladha', true], ['2026-05-31', 'Waisak'], ['2026-06-01', 'Hari Lahir Pancasila'], ['2026-06-16', 'Tahun Baru Islam'],
            ['2026-08-17', 'Hari Kemerdekaan'], ['2026-08-25', 'Maulid Nabi'], ['2026-12-24', 'Natal', true], ['2026-12-25', 'Natal'],
        ],
        'SKB 3 Menteri 15 September 2026 (Menag 1205/2026)' => [
            ['2027-01-01', 'Tahun Baru 2027'], ['2027-01-05', 'Isra Mikraj'], ['2027-02-05', 'Tahun Baru Imlek', true], ['2027-02-06', 'Tahun Baru Imlek'],
            ['2027-03-08', 'Nyepi'], ['2027-03-09', 'Idulfitri', true], ['2027-03-10', 'Idulfitri'], ['2027-03-11', 'Idulfitri'], ['2027-03-12', 'Idulfitri', true],
            ['2027-03-15', 'Idulfitri', true], ['2027-03-25', 'Wafat Yesus Kristus', true], ['2027-03-26', 'Wafat Yesus Kristus'], ['2027-03-28', 'Paskah'],
            ['2027-05-01', 'Hari Buruh'], ['2027-05-06', 'Kenaikan Yesus Kristus'], ['2027-05-17', 'Iduladha'], ['2027-05-18', 'Iduladha', true],
            ['2027-05-19', 'Waisak', true], ['2027-05-20', 'Waisak'], ['2027-06-01', 'Hari Lahir Pancasila'], ['2027-06-06', 'Tahun Baru Islam'],
            ['2027-08-15', 'Maulid Nabi'], ['2027-08-17', 'Hari Kemerdekaan'], ['2027-12-24', 'Natal', true], ['2027-12-25', 'Natal'], ['2027-12-26', 'Isra Mikraj'],
        ],
    ];

    public function up(): void
    {
        Schema::create('national_holidays', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->string('name');
            $table->boolean('is_joint_leave')->default(false);
            $table->string('source');
            $table->timestamps();
        });
        foreach (self::HOLIDAYS as $source => $days) {
            DB::table('national_holidays')->insert(array_map(fn (array $day): array => [
                'date' => $day[0], 'name' => $day[1], 'is_joint_leave' => $day[2] ?? false, 'source' => $source, 'created_at' => now(), 'updated_at' => now(),
            ], $days));
        }

        foreach (self::RULES as [$code, $name, $value, $unit, $source]) {
            DB::table('tax_rules')->insert([
                'code' => $code, 'category' => 'spt', 'name' => $name, 'value' => $value, 'unit' => $unit,
                'effective_from' => '2025-01-01', 'source' => $source, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $catalog = app(PermissionCatalogService::class);
        foreach ((array) config('permissions.matrix_keys', []) as $index => $key) {
            if (str_starts_with((string) $key, 'tax.calendar.')) {
                DB::table('permissions')->updateOrInsert(['key' => $key], $catalog->fromKey($key, $index + 1) + [
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('national_holidays');
        DB::table('tax_rules')->whereIn('code', array_column(self::RULES, 0))->delete();
        DB::table('permissions')->where('key', 'like', 'tax.calendar.%')->delete();
    }
};
