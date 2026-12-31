<?php

namespace Tests\Feature\Tax;

use App\Modules\FixedAssets\Models\FixedAsset;
use App\Modules\FixedAssets\Models\FixedAssetCategory;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\Tax\Models\TaxProfile;
use App\Modules\Tax\Models\TaxWithholding;
use App\Modules\Tax\Services\Corporate\CorporateTaxCalculator;
use App\Modules\Tax\Services\Corporate\FiscalDepreciation;
use App\Shared\AccountMapping\AccountMappingKey;
use App\Shared\Models\FiscalYear;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Sales\SalesTestCase;

/** Modul Pajak, Fase 5: PPh Badan, PPh 25, dan PPh 29, dengan contoh di rencana dan di penjelasan UU PPh. */
class CorporateTaxTest extends SalesTestCase
{
    /** @var array<string,string> */
    private array $headers;

    /** @var array<string,int> */
    private array $accounts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-10 10:00:00');
        $this->headers = $this->setUpTenant()['headers'];
        foreach ([
            'cash' => ['1101', 'Kas Toko', 'asset', null],
            'ar' => ['1120', 'Piutang Usaha', 'asset', null],
            'pph22' => ['1149', 'PPh 22 Dibayar di Muka', 'asset', null],
            'pph23' => ['1150', 'PPh 23 Dibayar di Muka', 'asset', 'tax.pph23_prepaid'],
            'pph25' => ['1151', 'PPh 25 Dibayar di Muka', 'asset', 'tax.pph25_prepaid'],
            'pph29' => ['2175', 'Hutang PPh 29', 'liability', 'tax.pph29_payable'],
            'sales' => ['4100', 'Pendapatan Penjualan', 'revenue', null],
            'interest' => ['7100', 'Pendapatan Bunga Bank', 'revenue', null],
            'cost' => ['5100', 'Harga Pokok Penjualan', 'expense', null],
            'phone' => ['6130', 'Beban Telepon', 'expense', null],
            'donation' => ['6180', 'Beban Sumbangan', 'expense', null],
            'tax' => ['8310', 'Beban PPh Badan', 'expense', 'tax.corporate_tax_expense'],
        ] as $key => [$code, $name, $type, $mapping]) {
            $account = ChartOfAccount::query()->create([
                'account_code' => $code, 'account_name' => $name, 'account_type' => $type, 'is_cash_bank' => $key === 'cash',
                'normal_balance' => in_array($type, ['asset', 'expense'], true) ? 'debit' : 'credit', 'is_active' => true,
            ]);
            $this->accounts[$key] = (int) $account->id;
            if ($mapping) {
                AccountMapping::query()->updateOrCreate(['mapping_key' => $mapping], ['module' => 'tax', 'account_id' => $account->id, 'is_required' => false, 'is_active' => true]);
            }
        }
        $this->profile('company');
    }

    /** Pasal 31E, dan pembulatan ke bawah ke ribuan (Pasal 17 ayat 4). Contoh 1 dari rencana Fase 5. */
    #[DataProvider('tariffs')]
    public function test_tariff(float $turnover, float $net, float $taxable, float $facility, float $tax): void
    {
        $calculator = app(CorporateTaxCalculator::class);
        $result = $calculator->tax($net, $turnover, $calculator->rules(2026));

        $this->assertEquals([$taxable, $facility, $tax], [$result['taxable'], $result['facility_taxable'], $result['tax']]);
    }

    /** @return array<string,array{float,float,float,float,float}> */
    public static function tariffs(): array
    {
        return [
            'contoh rencana' => [10_000_000_000, 1_000_000_000, 1_000_000_000, 480_000_000, 167_200_000],
            'contoh penjelasan UU, omzet 30 M' => [30_000_000_000, 3_000_000_000, 3_000_000_000, 480_000_000, 607_200_000],
            'omzet sampai 4,8 M' => [4_800_000_000, 500_000_000, 500_000_000, 500_000_000, 55_000_000],
            'omzet tepat 50 M' => [50_000_000_000, 1_000_000_000, 1_000_000_000, 96_000_000, 209_440_000],
            'omzet di atas 50 M' => [50_000_000_001, 1_000_000_000, 1_000_000_000, 0, 220_000_000],
            'dibulatkan ke bawah' => [1_000_000_000, 5_050_900, 5_050_000, 5_050_000, 555_500],
            'rugi' => [1_000_000_000, -5_000_000, 0, 0, 0],
        ];
    }

    /** Penjelasan UU PPh Pasal 11: mesin 100 juta dibeli Juli 2009, dan contoh setahun penuh 150 juta. */
    public function test_fiscal_depreciation(): void
    {
        $service = new FiscalDepreciation;
        $years = fn (int $from, float $cost, string $date, float $life, string $method, int $count): array => array_map(fn (int $i): float => $service->year($from + $i, $cost, $date, $life, $method)['depreciation'], range(0, $count - 1));

        $this->assertEquals([25_000_000, 37_500_000, 18_750_000, 9_375_000, 9_375_000, 0], $years(2009, 100_000_000, '2009-07-15', 4, 'declining_balance', 6));
        $this->assertEquals([12_500_000, 25_000_000, 25_000_000, 25_000_000, 12_500_000, 0], $years(2009, 100_000_000, '2009-07-15', 4, 'straight_line', 6));
        $this->assertEquals([75_000_000, 37_500_000, 18_750_000, 18_750_000, 0], $years(2026, 150_000_000, '2026-01-02', 4, 'declining_balance', 5));
        // Jumlahnya selalu tepat harga perolehan.
        $this->assertEquals(10_000_000, array_sum($years(2026, 10_000_000, '2026-03-31', 8, 'straight_line', 10)));
        // Tanah tidak disusutkan. Harta yang dijual: sisa nilai bukunya dibebankan di tahun penjualan.
        $this->assertEquals([0, 5_000_000], array_values(array_intersect_key($service->year(2026, 5_000_000, '2020-01-01', null, 'straight_line'), array_flip(['depreciation', 'closing']))));
        $sold = $service->year(2027, 100_000_000, '2026-01-01', 4, 'straight_line', '2027-06-30');
        $this->assertEquals([75_000_000, 0, 75_000_000, 0], [$sold['opening'], $sold['depreciation'], $sold['released'], $sold['closing']]);
        $this->assertEquals(0, $service->year(2028, 100_000_000, '2026-01-01', 4, 'straight_line', '2027-06-30')['opening']);
    }

    public function test_corrections_come_from_accounts_assets_and_the_user(): void
    {
        $this->revenue('2026-05-10', 1_000_000_000);
        $this->revenue('2026-06-30', 2_000_000, 'interest');
        $this->expense('2026-05-10', 700_000_000, 'cost');
        $this->expense('2026-07-01', 10_000_000, 'phone');
        $this->expense('2026-07-01', 5_000_000, 'donation');

        $data = $this->year(2026);
        $this->assertEquals([287_000_000, 5_000_000, -2_000_000, 290_000_000], [$data['profit']['total'], $data['positive_corrections'], $data['negative_corrections'], $data['net_income']]);
        // Omzet untuk Pasal 31E memuat juga pendapatan yang sudah final.
        $this->assertEquals([1_002_000_000, 31_900_000, 31_900_000, 'ready'], [$data['turnover'], $data['tariff']['tax'], $data['payable'], $data['status']]);
        $this->assertSame(['FNE-01', 'FPO-05'], array_column($data['corrections'], 'code'));
        $this->assertTrue($this->hasNote($data, 'tebakan dari nama akunnya') && $this->hasNote($data, 'FPO-11'));

        // Telepon dipakai pribadi 50%, sumbangannya ternyata boleh, dan ada koreksi isian sendiri.
        $this->putJson('/api/tax/corporate/2026/accounts', ['accounts' => [
            ['account_id' => $this->accounts['phone'], 'correction_code' => 'FPO-01', 'percent' => 50], ['account_id' => $this->accounts['donation'], 'correction_code' => null, 'percent' => 100],
        ]], $this->headers)->assertOk();
        $this->entry(['kind' => 'correction', 'code' => 'FPO-12', 'description' => 'Biaya tanpa nota', 'amount' => 3_000_000])->assertOk();
        $data = $this->entry(['kind' => 'correction', 'code' => 'FNE-04', 'description' => 'Zakat', 'amount' => 1_000_000])->assertOk()->json('data');
        $this->assertEquals([8_000_000, -3_000_000, 292_000_000], [$data['positive_corrections'], $data['negative_corrections'], $data['net_income']]);

        $manual = collect($data['corrections'])->firstWhere('description', 'Biaya tanpa nota');
        $this->putJson("/api/tax/corporate/2026/entries/{$manual['id']}", ['kind' => 'correction', 'code' => 'FPO-12', 'description' => 'Biaya tanpa nota', 'amount' => 4_000_000], $this->headers)->assertOk()->assertJsonPath('data.positive_corrections', 9_000_000);
        $this->deleteJson("/api/tax/corporate/2026/entries/{$manual['id']}", [], $this->headers)->assertOk()->assertJsonPath('data.positive_corrections', 5_000_000);

        // Kode harus cocok dengan jenis akun, dan kode yang dihitung sendiri tidak bisa diisi.
        $this->putJson('/api/tax/corporate/2026/accounts', ['accounts' => [['account_id' => $this->accounts['sales'], 'correction_code' => 'FPO-01', 'percent' => 100]]], $this->headers)->assertStatus(422);
        $this->entry(['kind' => 'correction', 'code' => 'FPO-09', 'description' => 'x', 'amount' => 1])->assertStatus(422);
    }

    public function test_fiscal_depreciation_replaces_the_booked_one(): void
    {
        $this->revenue('2026-05-10', 500_000_000);
        $car = $this->asset('VEHICLE', '2026-01-10', 160_000_000);
        $laptop = $this->asset('IT_EQUIP', '2026-07-05', 40_000_000);
        $land = $this->asset('LAND', '2020-01-01', 300_000_000);
        // Pembukuan: mobil 30 juta, laptop 2 juta.
        $this->depreciation($car, '2026-06', 30_000_000);
        $this->depreciation($laptop, '2026-12', 2_000_000);

        $data = $this->year(2026);
        $assets = collect($data['assets'])->keyBy('id');
        $this->assertEquals([20_000_000, 5_000_000, 0], [$assets[$car->id]['fiscal_depreciation'], $assets[$laptop->id]['fiscal_depreciation'], $assets[$land->id]['fiscal_depreciation']]);
        $this->assertSame(['group_2', 'group_1', 'none'], [$assets[$car->id]['fiscal_group'], $assets[$laptop->id]['fiscal_group'], $assets[$land->id]['fiscal_group']]);
        // 32 juta di pembukuan, 25 juta menurut pajak.
        $this->assertEquals([['FPO-09', 7_000_000]], array_map(fn (array $row): array => [$row['code'], $row['amount']], $data['corrections']));

        $data = $this->putJson('/api/tax/corporate/2026/assets', ['assets' => [['fixed_asset_id' => $car->id, 'fiscal_group' => 'group_2', 'method' => 'declining_balance']]], $this->headers)->assertOk()->json('data');
        $this->assertEquals([['FNE-02', -13_000_000]], array_map(fn (array $row): array => [$row['code'], $row['amount']], $data['corrections']));
        $this->putJson('/api/tax/corporate/2026/assets', ['assets' => [['fixed_asset_id' => $car->id, 'fiscal_group' => 'building_permanent', 'method' => 'declining_balance']]], $this->headers)->assertStatus(422);

        // Laptop dijual Februari 2027 seharga 30 juta: nilai buku pembukuan 38 juta, menurut pajak 35 juta.
        $laptop->disposals()->create(['disposal_number' => 'D-1', 'disposal_date' => '2027-02-01', 'disposal_type' => 'sale', 'disposed_quantity' => 1, 'disposal_cost_amount' => 40_000_000,
            'disposal_accumulated_depreciation_amount' => 2_000_000, 'disposal_net_book_value' => 38_000_000, 'proceeds_amount' => 30_000_000, 'gain_loss_amount' => -8_000_000]);
        $laptop->forceFill(['acquisition_cost' => 0, 'status' => 'disposed', 'disposed_at' => '2027-02-01'])->save();
        $row = collect($this->year(2027)['assets'])->firstWhere('id', $laptop->id);
        $this->assertEquals([35_000_000, 0, -5_000_000, -8_000_000], [$row['opening_value'], $row['fiscal_depreciation'], $row['fiscal_gain'], $row['booked_gain']]);
        $this->assertContains('FPO-12', array_column($this->year(2027)['corrections'], 'code'));
        // Tahun sebelumnya tidak berubah.
        $this->assertEquals(5_000_000, collect($this->year(2026)['assets'])->firstWhere('id', $laptop->id)['fiscal_depreciation']);
    }

    public function test_post_pay_and_reverse(): void
    {
        $this->revenue('2026-05-10', 10_000_000_000);
        $this->expense('2026-05-10', 9_000_000_000, 'cost');
        $this->slip('2026-08', 12_000_000);
        $this->entry(['kind' => 'credit', 'code' => 'pph_22', 'description' => 'PPh 22 impor', 'amount' => 5_200_000, 'account_id' => $this->accounts['pph22']])->assertOk();
        $this->entry(['kind' => 'credit', 'code' => 'pph_22', 'description' => 'Tanpa akun', 'amount' => 1])->assertStatus(422);
        // Angsuran 2026 diisi dari SPT; Januari-Maret memakai angka lama.
        $this->settings(2026, ['installment_before' => 1_000_000, 'installment_amount' => 2_000_000])->assertOk()
            ->assertJsonPath('data.installments.months.2.amount', 1_000_000)->assertJsonPath('data.installments.months.3.amount', 2_000_000);
        $this->installment('2026-03', 1_000_000)->assertOk();
        $this->installment('2026-04', 2_500_000)->assertStatus(422);
        $data = $this->installment('2026-04', 2_000_000)->assertOk()->json('data');
        $this->assertSame(['paid', 'paid', 'due', '2026-06-15'], [$data['installments']['months'][2]['status'], $data['installments']['months'][3]['status'], $data['installments']['months'][4]['status'], $data['installments']['months'][4]['due_date']]);

        $this->assertEquals([167_200_000, 20_200_000, 147_000_000], [$data['tariff']['tax'], $data['credit_total'], $data['payable']]);
        // PPh 25 tahun depan: (167.200.000 - 17.200.000) / 12, tanpa mengurangkan PPh 25 yang sudah dibayar.
        $this->assertEquals(12_500_000, $data['next_installment']['monthly']);
        $this->pay(2026, 1)->assertStatus(409);

        $posted = $this->postJson('/api/tax/corporate/2026/post', [], $this->headers)->assertOk()->json('data');
        $this->assertEquals(['posted', 147_000_000, 147_000_000, '2027-04-30'], [$posted['status'], $posted['posted_payable'], $posted['remaining'], $posted['due_date']]);
        $this->assertSame('2026-12-31', JournalEntry::query()->findOrFail($posted['journal_entry_id'])->journal_date->toDateString());
        $this->assertEquals([167_200_000, -12_000_000, -5_200_000, 0, -147_000_000], array_map($this->balance(...), ['tax', 'pph23', 'pph22', 'pph25', 'pph29']));
        // Laba sebelum pajaknya tidak berubah karena jurnal pajaknya sendiri.
        $this->assertEquals([1_000_000_000, 0, 0], [$posted['profit']['total'], $posted['difference'], $posted['tax_difference']]);
        $this->postJson('/api/tax/corporate/2026/post', [], $this->headers)->assertStatus(409);

        // Angsuran 2027 memakai Desember 2026 sampai SPT 2026 dilaporkan, lalu hitungan baru.
        $months = $this->year(2027)['installments']['months'];
        $this->assertEquals([2_000_000, 2_000_000, 12_500_000], [$months[0]['amount'], $months[2]['amount'], $months[3]['amount']]);
        $this->putJson('/api/tax/calendar/filings/spt_tahunan/2026', ['filed_on' => '2027-02-05', 'receipt_number' => null, 'note' => null], $this->headers)->assertOk();
        $this->assertEquals([2_000_000, 12_500_000], array_column(array_slice($this->year(2027)['installments']['months'], 0, 2), 'amount'));

        $this->pay(2026, 150_000_000)->assertStatus(422);
        $paid = $this->pay(2026, 147_000_000)->assertOk()->assertJsonPath('data.status', 'paid')->json('data');
        $this->assertEquals(0, $this->balance('pph29'));
        $this->postJson('/api/tax/corporate/2026/void', ['reason' => 'Salah'], $this->headers)->assertStatus(409);

        // Biaya susulan mengecilkan pajaknya: tampil sebagai selisih sampai dihitung ulang.
        $this->expense('2026-12-31', 100_000_000, 'phone');
        $this->assertEquals([-16_720_000, 'paid'], [$this->year(2026)['difference'], $this->year(2026)['status']]);
        $again = $this->postJson('/api/tax/corporate/2026/recalculate', [], $this->headers)->assertOk()->json('data');
        $this->assertEquals([130_280_000, 16_720_000, 0], [$again['posted_payable'], $again['excess_paid'], $again['difference']]);
        $this->assertEquals(150_480_000, $this->balance('tax'));

        $this->postJson("/api/tax/corporate/payments/{$paid['payments'][0]['id']}/void", ['reason' => 'Salah'], $this->headers)->assertOk();
        $this->postJson('/api/tax/corporate/2026/void', ['reason' => 'Salah'], $this->headers)->assertOk()->assertJsonPath('data.status', 'ready');
        $this->assertEquals([0, 0, 0], array_map($this->balance(...), ['tax', 'pph23', 'pph29']));
    }

    /** Kelebihan tetap tercatat sebagai pajak dibayar di muka, tidak menjadi utang negatif. */
    public function test_overpaid_year_leaves_the_rest_as_prepaid(): void
    {
        $this->revenue('2026-05-10', 100_000_000);
        $this->slip('2026-05', 15_000_000);

        $data = $this->postJson('/api/tax/corporate/2026/post', [], $this->headers)->assertOk()->json('data');
        $this->assertEquals([11_000_000, -4_000_000, 'overpaid', 0], [$data['posted_tax'], $data['posted_payable'], $data['status'], $data['remaining']]);
        $this->assertEquals([11_000_000, -11_000_000, 0], array_map($this->balance(...), ['tax', 'pph23', 'pph29']));
        $this->assertTrue($this->hasNote($data, 'Kelebihannya dikembalikan setelah diperiksa'));
        $this->assertEquals(0, $data['next_installment']['monthly']);
    }

    public function test_losses_are_used_oldest_first_for_five_years(): void
    {
        $this->putJson('/api/tax/corporate/2026/losses', ['losses' => [
            ['year' => 2020, 'amount' => 90_000_000, 'used_before' => 0], ['year' => 2021, 'amount' => 50_000_000, 'used_before' => 20_000_000], ['year' => 2024, 'amount' => 100_000_000, 'used_before' => 0],
        ]], $this->headers)->assertOk();
        $this->putJson('/api/tax/corporate/2026/losses', ['losses' => [['year' => 2023, 'amount' => 1, 'used_before' => 2]]], $this->headers)->assertStatus(422);
        $this->revenue('2026-05-10', 80_000_000);

        $data = $this->year(2026);
        // 2020 sudah lewat 5 tahun; sisa 2021 (30 juta) habis dulu, lalu 2024.
        $this->assertEquals([2020 => 0, 2021 => 30_000_000, 2024 => 50_000_000], array_column($data['losses'], 'used', 'year'));
        $this->assertEquals([80_000_000, 0, 'ready'], [$data['loss_used'], $data['tariff']['tax'], $data['status']]);
        $this->assertTrue($this->hasNote($data, 'Rugi tahun 2020 sudah lewat 5 tahun'));
        // Angsuran tahun depan memperhitungkan rugi 2024 yang masih tersisa 50 juta: 30 juta x 11% / 12.
        $this->assertEquals([50_000_000, 275_000], [$data['next_installment']['loss'], $data['next_installment']['monthly']]);

        $this->postJson('/api/tax/corporate/2026/post', [], $this->headers)->assertOk()->assertJsonPath('data.journal_entry_id', null)->assertJsonPath('data.status', 'nil');
        $this->revenue('2027-01-10', 70_000_000);
        $this->assertEquals([2020 => 0, 2021 => 0, 2024 => 50_000_000], array_column($this->year(2027)['losses'], 'used', 'year'));

        // Tahun yang rugi di Finlite ikut otomatis setelah diposting.
        $this->travelTo('2028-01-10 10:00:00');
        $this->expense('2027-12-10', 200_000_000, 'cost');
        $this->postJson('/api/tax/corporate/2027/post', [], $this->headers)->assertOk();
        $loss = collect($this->year(2028)['losses'])->firstWhere('year', 2027);
        $this->assertEquals([130_000_000, 'posted', 2032], [$loss['amount'], $loss['origin'], $loss['last_year']]);
    }

    public function test_calendar_lists_installments_and_the_annual_payment(): void
    {
        $this->revenue('2026-05-10', 1_000_000_000);
        $this->settings(2027, ['installment_before' => 500_000])->assertOk();

        $find = fn (string $type, string $period, int $year = 2026): ?array => collect($this->getJson("/api/tax/calendar/{$year}", $this->headers)->assertOk()->json('data.items'))->first(fn (array $item): bool => $item['type'] === $type && $item['period'] === $period);
        $this->assertEquals(['calculate', 110_000_000, '2027-04-30'], [$find('pph_29', '2026-12')['status'], $find('pph_29', '2026-12')['amount'], $find('pph_29', '2026-12')['due_date']]);
        $this->assertEquals(['pay', 500_000, '2027-02-15'], [$find('pph_25', '2027-01', 2027)['status'], $find('pph_25', '2027-01', 2027)['remaining'], $find('pph_25', '2027-01', 2027)['due_date']]);
        $this->assertSame('running', $find('pph_25', '2027-02', 2027)['status']);
        $this->assertNull($find('pph_25', '2027-03', 2027));
        $this->assertNull($find('pph_25', '2026-05'));

        $this->postJson('/api/tax/corporate/2026/post', [], $this->headers)->assertOk();
        $this->pay(2026, 110_000_000)->assertOk();
        $this->installment('2027-01', 500_000)->assertOk();
        $this->assertSame(['done', 'done'], [$find('pph_29', '2026-12')['status'], $find('pph_25', '2027-01', 2027)['status']]);
        $this->assertSame(['pph_29'], array_column($this->getJson('/api/tax/calendar/2026', $this->headers)->json('data.payments'), 'tax_type'));
    }

    public function test_refuses_what_would_make_the_figure_wrong(): void
    {
        $this->revenue('2027-01-10', 100_000_000);
        $this->postJson('/api/tax/corporate/2027/post', [], $this->headers)->assertStatus(422)->assertJsonPath('code', 'TAX_PERIOD_NOT_FINISHED');
        $this->postJson('/api/tax/corporate/2026/post', [], $this->headers)->assertStatus(422)->assertJsonPath('code', 'TAX_NOTHING_RECORDED');
        // Angsuran yang belum diketahui tidak ditebak.
        $this->assertNull($this->year(2027)['installments']['months'][0]['amount']);
        $this->profile('company', year: 2027);
        $this->assertEquals([0, 'nil'], [$this->year(2027)['installments']['months'][0]['amount'], $this->year(2027)['installments']['months'][0]['status']]);

        $this->profile('company', 'final');
        $this->assertSame('final_scheme', $this->year(2026)['problem']);
        $this->profile('individual');
        $this->assertSame('individual', $this->year(2026)['problem']);
        $this->postJson('/api/tax/corporate/2026/post', [], $this->headers)->assertStatus(422)->assertJsonPath('code', 'TAX_PROFILE_NOT_READY');
        $this->installment('2027-01', 1)->assertStatus(422)->assertJsonPath('code', 'TAX_PROFILE_NOT_READY');
    }

    public function test_locked_period_and_permission(): void
    {
        $this->revenue('2026-05-10', 100_000_000);
        $fiscal = FiscalYear::query()->forceCreate(['company_id' => $this->headers['X-Company-ID'], 'year' => 2026, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open', 'is_active' => true, 'locked_until' => '2026-12-31']);
        $this->postJson('/api/tax/corporate/2026/post', [], $this->headers)->assertStatus(422)->assertJsonPath('code', 'TRANSACTION_PERIOD_LOCKED');
        // Tutup buku mengingatkan bahwa pajaknya belum diposting.
        $retained = ChartOfAccount::query()->create(['account_code' => '3200', 'account_name' => 'Laba Ditahan', 'account_type' => 'equity', 'normal_balance' => 'credit', 'is_active' => true]);
        AccountMapping::query()->updateOrCreate(['mapping_key' => AccountMappingKey::CLOSING_RETAINED_EARNINGS], ['module' => 'closing', 'account_id' => $retained->id, 'is_required' => true, 'is_active' => true]);
        $preview = fn (): array => $this->getJson("/api/accounting/fiscal-years/{$fiscal->id}/closing-preview", $this->headers)->assertOk()->json('data.warnings');
        $this->assertStringContainsString('PPh Badan tahun 2026 belum diposting', $preview()['corporate_tax'][0]);
        $this->profile('company', 'final');
        $this->assertSame([], $preview());
        $this->profile('company');
        $fiscal->forceFill(['status' => 'closed', 'is_active' => false])->save();
        $response = $this->postJson('/api/tax/corporate/2026/post', [], $this->headers)->assertStatus(422)->assertJsonPath('code', 'FISCAL_YEAR_CLOSED');
        $this->assertStringContainsString('Buka kembali tahun bukunya', $response->json('message'));
        $this->assertTrue($this->hasNote($this->year(2026), 'Tahun buku 2026 sudah ditutup'));
        $this->assertSame('ready', $this->year(2026)['status']);

        $headers = $this->setUpTenant('sales')['headers'];
        $this->getJson('/api/tax/corporate/2026', $headers)->assertForbidden();
        $this->getJson('/api/tax/corporate/2026/export', $headers)->assertForbidden();
        $this->settings(2026, [], $headers)->assertForbidden();
        $this->postJson('/api/tax/corporate/2026/post', [], $headers)->assertForbidden();
    }

    public function test_worksheet_for_the_consultant(): void
    {
        $this->revenue('2026-05-10', 10_000_000_000);
        $this->expense('2026-05-10', 9_000_000_000, 'cost');
        $this->asset('VEHICLE', '2026-01-10', 0.01);
        $this->entry(['kind' => 'correction', 'code' => 'FPO-12', 'description' => '=1+1', 'amount' => 0.01])->assertOk();
        $response = $this->get('/api/tax/corporate/2026/export', $this->headers)->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'pph');
        file_put_contents($path, $response->streamedContent());
        $book = IOFactory::load($path);
        unlink($path);
        $this->assertSame(['Ringkasan', 'Koreksi per Akun', 'Semua Koreksi', 'Penyusutan Fiskal', 'Kompensasi Rugi', 'Kredit Pajak', 'Peraturan'], $book->getSheetNames());
        $summary = collect($book->getSheetByName('Ringkasan')->toArray(null, false, false))->pluck(1, 0);
        $this->assertEquals([167_200_000, 'Perkiraan, belum diposting'], [$summary['PPh terutang'], $summary['Status']]);
        // Isian pengguna tidak boleh menjadi rumus.
        $this->assertSame('s', $book->getSheetByName('Semua Koreksi')->getCell('C2')->getDataType());
        $this->assertSame('=1+1', $book->getSheetByName('Semua Koreksi')->getCell('C2')->getValue());
    }

    private function profile(string $entity, string $scheme = 'general', ?int $year = 2015): void
    {
        TaxProfile::query()->updateOrCreate(['id' => 1], ['entity_type' => $entity, 'income_tax_scheme' => $scheme, 'registered_year' => $year]);
    }

    private function year(int $year): array
    {
        return $this->getJson("/api/tax/corporate/{$year}", $this->headers)->assertOk()->json('data');
    }

    private function hasNote(array $data, string $part): bool
    {
        return collect($data['checks'])->contains(fn (array $check): bool => str_contains($check['text'], $part));
    }

    private function settings(int $year, array $data, ?array $headers = null): TestResponse
    {
        return $this->putJson("/api/tax/corporate/{$year}", $data + ['outside_revenue' => 0, 'outside_net_income' => 0, 'irregular_income' => 0, 'active_months' => 12, 'installment_before' => null, 'installment_amount' => null], $headers ?? $this->headers);
    }

    private function entry(array $data): TestResponse
    {
        return $this->postJson('/api/tax/corporate/2026/entries', $data, $this->headers);
    }

    private function pay(int $year, float $amount): TestResponse
    {
        return $this->postJson("/api/tax/corporate/{$year}/payments", ['payment_date' => '2027-02-08', 'amount' => $amount, 'cash_bank_account_id' => $this->accounts['cash']], $this->headers);
    }

    private function installment(string $period, float $amount): TestResponse
    {
        return $this->postJson("/api/tax/corporate/installments/{$period}/payments", ['payment_date' => '2027-02-08', 'amount' => $amount, 'cash_bank_account_id' => $this->accounts['cash']], $this->headers);
    }

    private function revenue(string $date, float $amount, string $account = 'sales'): void
    {
        $this->journal($date, 'ar', $account, $amount);
    }

    private function expense(string $date, float $amount, string $account): void
    {
        $this->journal($date, $account, 'cash', $amount);
    }

    private function journal(string $date, string $debit, string $credit, float $amount): void
    {
        static $number = 0;
        $journal = JournalEntry::query()->create(['journal_number' => 'B-'.++$number, 'journal_date' => $date, 'description' => 'Uji', 'status' => 'posted', 'source_type' => 'manual_journal', 'posted_at' => now()]);
        $journal->lines()->createMany([
            ['account_id' => $this->accounts[$debit], 'debit' => $amount, 'credit' => 0, 'line_order' => 1], ['account_id' => $this->accounts[$credit], 'debit' => 0, 'credit' => $amount, 'line_order' => 2],
        ]);
    }

    private function slip(string $period, float $tax): void
    {
        TaxWithholding::query()->create(['direction' => 'received', 'tax_type' => 'pph_23', 'rule_code' => 'pph_23.services', 'rule_name' => 'Jasa', 'contact_name' => 'PT Pembeli', 'withheld_on' => "{$period}-10",
            'period' => $period, 'base_amount' => $tax * 50, 'rate' => 2, 'tax_amount' => $tax, 'source_type' => 'sales_receipt', 'source_id' => 1, 'source_number' => 'SR-1', 'status' => 'posted']);
    }

    private function asset(string $category, string $date, float $cost): FixedAsset
    {
        static $number = 0;
        $model = FixedAssetCategory::query()->where('code', $category)->firstOrFail();

        return FixedAsset::query()->create([
            'asset_number' => 'FA-'.++$number, 'fixed_asset_category_id' => $model->id, 'name' => $model->name, 'asset_class' => $model->asset_class, 'depreciation_type' => $model->depreciation_type,
            'acquisition_date' => $date, 'service_start_date' => $date, 'quantity' => 1, 'remaining_quantity' => 1, 'acquisition_cost' => $cost, 'depreciable_basis' => $cost, 'net_book_value' => $cost, 'status' => 'active',
        ]);
    }

    private function depreciation(FixedAsset $asset, string $period, float $amount): void
    {
        $asset->schedules()->create(['period' => $period, 'period_year' => (int) substr($period, 0, 4), 'period_month' => (int) substr($period, 5), 'depreciation_amount' => $amount, 'status' => 'posted']);
        $this->expense("{$period}-28", $amount, 'cost');
    }

    private function balance(string $account): float
    {
        return round((float) DB::connection('tenant')->table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->where('j.status', 'posted')->whereIn('j.source_type', ['tax_corporate', 'tax_payment'])->where('l.account_id', $this->accounts[$account])->sum(DB::raw('l.debit - l.credit')), 2) + 0.0;
    }
}
