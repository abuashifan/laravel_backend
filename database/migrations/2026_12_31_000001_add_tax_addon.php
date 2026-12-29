<?php

use App\Shared\Permission\PermissionCatalogService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modul Pajak, Fase 0: paket add-on (harga 0 sebagai tempat, ditentukan pemilik
 * produk), kunci izin `tax.*`, dan katalog aturan pajak yang berlaku untuk
 * semua client. Angka aturan belum diperiksa konsultan pajak: `reviewed_at`
 * kosong sampai ada yang memeriksanya.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('plans')->where('code', 'tax')->exists()) {
            DB::table('plans')->insert([
                'code' => 'tax', 'name' => 'Pajak', 'product' => 'tax',
                'description' => 'Add-on Pajak untuk Finlite Accounting: pajak penghasilan usaha.',
                'max_users' => 1, 'max_companies' => 1, 'monthly_price' => 0, 'yearly_price' => 0,
                'features' => json_encode(['tax_income']), 'status' => 'active',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $catalog = app(PermissionCatalogService::class);
        foreach ((array) config('permissions.matrix_keys', []) as $index => $key) {
            if (str_starts_with((string) $key, 'tax.')) {
                DB::table('permissions')->updateOrInsert(['key' => $key], $catalog->fromKey($key, $index + 1) + [
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        Schema::create('tax_rules', function (Blueprint $table) {
            $table->id();
            $table->string('code', 60);
            $table->string('category', 30);
            $table->string('name');
            $table->decimal('value', 18, 4);
            // percent = persen, amount = rupiah, factor = pengali tarif.
            $table->string('unit', 10);
            $table->json('conditions')->nullable();
            $table->date('effective_from');
            $table->string('source');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->unique(['code', 'effective_from']);
        });

        foreach ($this->rules() as $rule) {
            DB::table('tax_rules')->insert([
                ...$rule,
                'conditions' => isset($rule['conditions']) ? json_encode($rule['conditions']) : null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_rules');
        DB::table('permissions')->where('key', 'like', 'tax.%')->delete();
        $ids = DB::table('plans')->where('product', 'tax')->pluck('id');
        DB::table('subscriptions')->whereIn('plan_id', $ids)->delete();
        DB::table('plans')->whereIn('id', $ids)->delete();
    }

    /** @return list<array<string, mixed>> */
    private function rules(): array
    {
        $rule = fn (string $category, string $source, string $from): Closure => fn (string $code, string $name, float $value, string $unit = 'percent', ?array $conditions = null): array => [
            'category' => $category, 'code' => $code, 'name' => $name, 'value' => $value, 'unit' => $unit,
            'conditions' => $conditions, 'effective_from' => $from, 'source' => $source,
        ];

        $umkmOld = $rule('pph_final_umkm', 'PP 55/2022', '2022-12-20');
        $umkmNew = $rule('pph_final_umkm', 'PP 55/2022 diubah PP 20/2026', '2026-04-22');
        $pph23 = $rule('pph_23', 'UU PPh Pasal 23 (UU 36/2008)', '2009-01-01');
        $rent = $rule('pph_4_2', 'PP 34/2017', '2018-01-02');
        $construction = $rule('pph_4_2', 'PP 9/2022', '2022-02-21');
        $corporate = $rule('pph_badan', 'UU PPh Pasal 17 (UU 7/2021)', '2022-01-01');
        $discount = $rule('pph_badan', 'UU PPh Pasal 31E', '2009-01-01');

        $still = ['individual', 'sole_company', 'cooperative'];

        return [
            $umkmOld('pph_final_umkm.rate', 'PPh final UMKM, dari omzet bulanan', 0.5, conditions: ['entity_types' => [...$still, 'partnership', 'company']]),
            $umkmNew('pph_final_umkm.rate', 'PPh final UMKM, dari omzet bulanan', 0.5, conditions: ['entity_types' => $still]),
            $umkmOld('pph_final_umkm.max_turnover', 'Batas omzet setahun', 4_800_000_000, 'amount'),
            $umkmOld('pph_final_umkm.free_turnover', 'Omzet setahun yang bebas pajak (orang pribadi)', 500_000_000, 'amount', ['entity_types' => ['individual']]),

            $pph23('pph_23.service', 'Jasa', 2),
            $pph23('pph_23.rent', 'Sewa selain tanah dan bangunan', 2),
            $pph23('pph_23.passive', 'Dividen, bunga, royalti, dan hadiah', 15),
            $pph23('pph_23.no_npwp_factor', 'Pengali tarif bila penerima tidak punya NPWP', 2, 'factor'),

            $rent('pph_4_2.land_building_rent', 'Sewa tanah dan bangunan', 10),
            $construction('pph_4_2.construction.small', 'Pekerjaan konstruksi, sertifikat kualifikasi kecil', 1.75, conditions: ['construction_certificate' => 'small']),
            $construction('pph_4_2.construction.medium_large', 'Pekerjaan konstruksi, sertifikat menengah atau besar', 2.65, conditions: ['construction_certificate' => 'medium_large']),
            $construction('pph_4_2.construction.none', 'Pekerjaan konstruksi, tanpa sertifikat', 4, conditions: ['construction_certificate' => 'none']),
            $construction('pph_4_2.integrated.certified', 'Konstruksi terintegrasi, bersertifikat', 2.65),
            $construction('pph_4_2.integrated.none', 'Konstruksi terintegrasi, tanpa sertifikat', 4),
            $construction('pph_4_2.consulting.certified', 'Konsultansi konstruksi, bersertifikat', 3.5),
            $construction('pph_4_2.consulting.none', 'Konsultansi konstruksi, tanpa sertifikat', 6),

            $corporate('pph_badan.rate', 'Tarif umum PPh Badan', 22),
            $discount('pph_badan.discount', 'Potongan tarif Pasal 31E', 50),
            $discount('pph_badan.discount_max_turnover', 'Batas omzet setahun untuk potongan tarif', 50_000_000_000, 'amount'),
            $discount('pph_badan.discount_turnover_part', 'Bagian omzet yang mendapat potongan tarif', 4_800_000_000, 'amount'),
        ];
    }
};
