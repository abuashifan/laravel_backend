<?php

namespace Tests\Feature\Tax;

use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\Contact;
use App\Modules\MasterData\Models\Department;
use App\Modules\Tax\Models\TaxProfile;
use App\Shared\Models\CompanyUser;
use App\Shared\Models\Permission;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Feature\Sales\SalesTestCase;

/** Modul Pajak, Fase 6: daftar karyawan, gaji bulanan, jurnal, setoran PPh 21, kalender, dan Excel. */
class PayrollTaxTest extends SalesTestCase
{
    /** @var array<string,string> */
    private array $headers;

    /** @var array<string,int> */
    private array $accounts = [];

    private CompanyUser $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-09-10 10:00:00');
        $context = $this->setUpTenant();
        $this->headers = $context['headers'];
        $this->member = CompanyUser::query()->where('company_id', $context['company']->id)->firstOrFail();
        TaxProfile::query()->create(['entity_type' => 'company', 'income_tax_scheme' => 'general', 'registered_year' => 2020]);
        foreach ([
            'cash' => ['1101', 'Kas', 'asset', null],
            'salary_payable' => ['2150', 'Utang Gaji', 'liability', null],
            'pph21' => ['2171', 'Hutang PPh 21', 'liability', 'tax.pph21_payable'],
            'deductions' => ['2176', 'Hutang Potongan Gaji', 'liability', 'tax.payroll_deductions_payable'],
            'expense' => ['6130', 'Beban Gaji', 'expense', 'tax.payroll_expense'],
            'driver' => ['6131', 'Beban Upah Sopir', 'expense', null],
        ] as $key => [$code, $name, $type, $mapping]) {
            $account = ChartOfAccount::query()->create([
                'account_code' => $code, 'account_name' => $name, 'account_type' => $type, 'is_cash_bank' => $key === 'cash',
                'normal_balance' => in_array($type, ['asset', 'expense'], true) ? 'debit' : 'credit', 'is_active' => true,
            ]);
            $this->accounts[$key] = (int) $account->id;
            if ($mapping) {
                AccountMapping::query()->create(['mapping_key' => $mapping, 'module' => 'tax', 'account_id' => $account->id, 'is_required' => false, 'is_active' => true]);
            }
        }
    }

    public function test_salaries_are_taxed_posted_and_deposited(): void
    {
        $budi = $this->employee('Budi', ['ptkp_status' => 'K/0']);
        $sari = $this->employee('Sari', ['tax_borne' => 'company', 'expense_account_id' => $this->accounts['driver'], 'department_id' => $this->department()]);
        // Budi: 15.000.000 + tunjangan 500.000 + premi 80.000 = 15.580.000, tarif A 7% = 1.090.600.
        $this->line('2027-08', $budi, ['salary' => 15_000_000, 'allowance' => 500_000, 'insurance' => 80_000, 'pension' => 300_000, 'other_deduction' => 150_000])->assertOk();
        // Sari: gaji bersih 10.000.000, pajak 2,25% ditanggung perusahaan.
        $month = $this->line('2027-08', $sari, ['salary' => 10_000_000])->assertOk()->json('data');

        $rows = collect($month['rows'])->keyBy('name');
        $this->assertEquals(['ter_monthly', 'A', 7, 15_580_000, 1_090_600, 13_959_400], [$rows['Budi']['calculation']['method'], $rows['Budi']['calculation']['category'], $rows['Budi']['calculation']['rate'], $rows['Budi']['gross'], $rows['Budi']['tax'], $rows['Budi']['net_pay']]);
        $this->assertEquals($rows['Sari']['tax'], $rows['Sari']['tax_allowance']);
        $this->assertEquals([10_000_000, 10_000_000 + $rows['Sari']['tax']], [$rows['Sari']['net_pay'], $rows['Sari']['gross']]);
        $this->assertSame(['draft', '2027-09-15'], [$month['status'], $month['due_date']]);

        $posted = $this->postMonth('2027-08')->assertOk()->json('data');
        $tax = 1_090_600 + $rows['Sari']['tax'];
        $this->assertEquals(['posted', $tax, $tax], [$posted['status'], $posted['due'], $posted['remaining']]);
        $entry = JournalEntry::query()->with('lines')->findOrFail($posted['journal_entry_id']);
        $this->assertSame('2027-08-31', $entry->journal_date->toDateString());
        $sum = fn (string $account, string $side): float => (float) $entry->lines->where('account_id', $this->accounts[$account])->sum($side);
        $this->assertEquals([15_500_000, 10_000_000 + $rows['Sari']['tax'], $tax, 450_000, 23_959_400], [$sum('expense', 'debit'), $sum('driver', 'debit'), $sum('pph21', 'credit'), $sum('deductions', 'credit'), $sum('cash', 'credit')]);
        // Kas dipecah per departemen, supaya arus kas per departemen ikut benar; nama orang tidak ditulis.
        $this->assertEquals(10_000_000, $entry->lines->where('account_id', $this->accounts['cash'])->whereNotNull('department_id')->sum('credit'));
        $this->assertStringNotContainsString('Budi', json_encode($entry->toArray()));

        $this->line('2027-08', $budi, ['salary' => 1])->assertConflict();
        $this->pay('2027-08', $tax + 1)->assertUnprocessable();
        $paid = $this->pay('2027-08', $tax)->assertOk()->json('data');
        $this->assertEquals(['paid', 0], [$paid['status'], $paid['remaining']]);
        $this->assertEquals(0, $this->balance('pph21'));

        $this->postJson('/api/tax/payroll/payments/'.$paid['payments'][0]['id'].'/void', ['reason' => 'salah tanggal'], $this->headers)->assertOk()->assertJsonPath('data.status', 'posted');
        $this->postJson('/api/tax/payroll/2027-08/void', ['reason' => 'salah gaji'], $this->headers)->assertOk()->assertJsonPath('data.status', 'draft');
        $this->assertEquals([0, 0], [$this->balance('pph21'), $this->balance('cash')]);
    }

    /** Tuan D di PMK 168/2023: berhenti setelah gaji Agustus, kelebihan potong Rp3.620.000. */
    public function test_an_employee_who_leaves_gets_the_excess_back_and_it_lowers_the_next_deposit(): void
    {
        $id = $this->employee('Tuan D');
        foreach (range(1, 8) as $month) {
            $this->line("2027-0{$month}", $id, ['salary' => 17_500_000, 'pension' => 100_000])->assertOk();
        }
        $this->postMonth('2027-03')->assertUnprocessable()->assertJsonPath('code', 'TAX_EARLIER_DRAFTS');
        foreach (range(1, 8) as $month) {
            $this->postMonth("2027-0{$month}")->assertOk()->assertJsonPath('data.due', 1_400_000);
        }

        // Baru ketahuan berhenti: bulan terakhirnya dihitung ulang setahun.
        $this->employee('Tuan D', ['last_period' => '2027-08'], $id);
        $stale = $this->month('2027-08');
        $this->assertEquals([-5_020_000, 'warning'], [$stale['rows'][0]['difference'], $stale['checks'][0]['level']]);
        $this->postJson('/api/tax/payroll/2027-08/void', ['reason' => 'berhenti'], $this->headers)->assertOk();
        $final = $this->postMonth('2027-08')->assertOk()->json('data');
        $annual = $final['rows'][0]['calculation']['annual'];
        $this->assertEquals([140_000_000, 4_000_000, 800_000, 135_200_000, 81_200_000, 6_180_000, 9_800_000], [$annual['gross'], $annual['occupation'], $annual['pension'], $annual['net'], $annual['taxable'], $annual['tax'], $annual['withheld']]);
        $this->assertEquals([-3_620_000, 21_020_000, 0, 'nil', 3_620_000], [$final['rows'][0]['tax'], $final['rows'][0]['net_pay'], $final['due'], $final['status'], $final['credit_next']]);
        $this->assertEquals(-7 * 1_400_000 + 3_620_000, $this->balance('pph21'));

        // Bulan yang dipakai hitungan setahun tidak bisa dibuka sebelum bulan terakhirnya dibuka.
        $this->postJson('/api/tax/payroll/2027-05/void', ['reason' => 'ubah'], $this->headers)->assertConflict()->assertJsonPath('code', 'TAX_LATER_MONTH_POSTED');
        $this->line('2027-09', $id, ['salary' => 1_000_000])->assertUnprocessable();

        $other = $this->employee('Budi', ['start_period' => '2027-09']);
        $next = $this->line('2027-09', $other, ['salary' => 30_000_000])->assertOk()->json('data');
        // TK/0 30.000.000 = 12% = 3.600.000, habis oleh kelebihan; sisanya diteruskan.
        $this->assertEquals([3_600_000, 3_600_000, 0], [$next['tax'], $next['credit_used'], $next['due']]);
        $this->assertEquals(20_000, $this->postMonth('2027-09')->assertOk()->json('data.credit_next'));
    }

    /** Membuka bulan yang sudah disetor tidak menghapus setorannya; kelebihannya dipakai bulan berikutnya. */
    public function test_a_corrected_month_carries_the_overpaid_deposit(): void
    {
        $id = $this->employee('Budi');
        $this->line('2027-07', $id, ['salary' => 15_500_000]);
        $this->postMonth('2027-07')->assertOk();
        $this->pay('2027-07', 1_085_000)->assertOk();
        $this->postJson('/api/tax/payroll/2027-07/void', ['reason' => 'salah ketik'], $this->headers)->assertOk()->assertJsonPath('data.paid', 1_085_000);
        $this->line('2027-07', $id, ['salary' => 10_000_000])->assertOk();
        $month = $this->postMonth('2027-07')->assertOk()->json('data');

        $this->assertEquals([200_000, 'paid', 885_000], [$month['due'], $month['status'], $month['credit_next']]);
        $this->postJson('/api/tax/payroll/2027-08/copy', [], $this->headers)->assertOk()->assertJsonPath('data.due', 0);
    }

    public function test_journal_choices(): void
    {
        $id = $this->employee('Budi');
        foreach (['2027-06', '2027-07', '2027-08'] as $period) {
            $this->line($period, $id, ['salary' => 15_500_000, 'pension' => 100_000]);
        }
        $this->postJson('/api/tax/payroll/2027-06/post', ['journal_mode' => 'none'], $this->headers)->assertOk()->assertJsonPath('data.journal_entry_id', null)->assertJsonPath('data.due', 1_085_000);
        $this->postJson('/api/tax/payroll/2027-07/post', ['journal_mode' => 'tax_only', 'journal_date' => '2027-07-31'], $this->headers)->assertOk();
        $this->assertEquals([1_085_000, -1_085_000, 0], [$this->balance('expense'), $this->balance('pph21'), $this->balance('cash')]);

        $this->postMonth('2027-08', ['credit_account_id' => $this->accounts['expense']])->assertUnprocessable();
        $this->postMonth('2027-08', ['journal_date' => '2027-09-01'])->assertUnprocessable();
        $this->postMonth('2027-08', ['credit_account_id' => $this->accounts['salary_payable'], 'journal_date' => '2027-08-25'])->assertOk();
        $this->assertEquals(-14_315_000, $this->balance('salary_payable'));
        $this->assertEquals(['full', $this->accounts['salary_payable'], 'Utang Gaji', false], array_values($this->month('2027-09')['last_journal']));
        $this->postMonth('2027-08')->assertConflict();
        $this->line('2027-10', $id, ['salary' => 1_000_000])->assertOk();
        $this->postMonth('2027-10')->assertUnprocessable();
    }

    public function test_december_recalculates_the_year_with_salaries_from_before_finlite(): void
    {
        $this->travelTo('2028-01-05 10:00:00');
        // Tuan B: mulai September, dua bulan pertamanya dicatat sebelum memakai Finlite.
        $id = $this->employee('Tuan B', ['start_period' => '2027-09', 'outside_months' => 1, 'outside_gross' => 15_500_000, 'outside_deductions' => 100_000, 'outside_tax' => 1_085_000]);
        foreach (['2027-11', '2027-12'] as $period) {
            $month = $this->line($period, $id, ['salary' => 15_500_000, 'pension' => 100_000])->assertOk()->json('data');
        }
        $this->assertStringContainsString('Gaji 1 bulan di tahun 2027 belum ada', $month['rows'][0]['issues'][0]['text']);
        // Selama datanya belum lengkap, kelebihan potongnya belum disebut.
        $this->assertStringContainsString('belum lengkap', json_encode($month['checks']));
        $this->assertStringNotContainsString('kelebihan dipotong', json_encode($month['checks']));
        $this->employee('Tuan B', ['start_period' => '2027-09', 'outside_months' => 3, 'outside_gross' => 46_500_000], $id);
        $month = $this->month('2027-12');
        $this->assertStringContainsString('Gaji 1 bulan terhitung dua kali', $month['rows'][0]['issues'][0]['text']);
        $this->assertStringContainsString('terhitung dua kali', json_encode($month['checks']));

        $this->employee('Tuan B', ['start_period' => '2027-09', 'outside_months' => 2, 'outside_gross' => 31_000_000, 'outside_deductions' => 200_000, 'outside_tax' => 2_170_000], $id);
        $month = $this->month('2027-12');
        $this->assertEquals([280_000, 4, -2_975_000, []], [$month['rows'][0]['calculation']['annual']['tax'], $month['rows'][0]['calculation']['annual']['months'], $month['rows'][0]['tax'], $month['rows'][0]['issues']]);
        // Status PTKP diteruskan ke tahun berikutnya, gaji sebelum Finlite tidak.
        $next = $this->getJson('/api/tax/payroll/2028', $this->headers)->assertOk()->json('data.employees.0');
        $this->assertEquals(['TK/0', 0, 0], [$next['ptkp_status'], $next['outside_months'], $next['outside_gross']]);
    }

    public function test_freelancers_daily_workers_and_people_without_an_id_number(): void
    {
        $daily = $this->employee('Pak Kuli', ['kind' => 'daily', 'tax_number' => null]);
        $designer = $this->employee('Desainer', ['kind' => 'non_employee', 'object_code' => '21-100-07']);
        $this->line('2027-08', $daily, ['salary' => 5_000_000, 'days' => 10]);
        $month = $this->line('2027-08', $designer, ['salary' => 10_000_000, 'excluded_amount' => 5_500_000, 'pension' => 500_000])->assertOk()->json('data');

        $rows = collect($month['rows'])->keyBy('name');
        // Tanpa NIK 20% lebih tinggi: 25.000 menjadi 30.000.
        $this->assertEquals([30_000, 'ter_daily', 500_000], [$rows['Pak Kuli']['tax'], $rows['Pak Kuli']['calculation']['method'], $rows['Pak Kuli']['calculation']['daily_average']]);
        $this->assertStringContainsString('NIK', $rows['Pak Kuli']['issues'][0]['text']);
        // Iuran pensiun tidak berlaku untuk bukan pegawai.
        $this->assertEquals([112_500, 9_887_500, 0], [$rows['Desainer']['tax'], $rows['Desainer']['net_pay'], $rows['Desainer']['pension']]);
        $this->assertFalse((bool) Contact::query()->where('name', 'Desainer')->value('is_employee'));
        $this->assertTrue((bool) Contact::query()->where('name', 'Pak Kuli')->value('is_employee'));
    }

    public function test_employee_list_rules(): void
    {
        $contact = (int) Contact::query()->create(['name' => 'Rina', 'contact_type' => 'employee', 'is_active' => true])->id;
        $id = $this->employee('abaikan', ['contact_id' => $contact]);
        $this->assertSame(['nik', '3201010101010001'], [Contact::query()->find($contact)->tax_id_type, Contact::query()->find($contact)->tax_number]);
        $this->postJson('/api/tax/payroll/2027/employees', $this->employeeData('Rina', ['contact_id' => $contact]), $this->headers)->assertUnprocessable();
        $this->putJson("/api/tax/payroll/2027/employees/{$id}", $this->employeeData('Rina', ['start_period' => '2027-05', 'last_period' => '2027-04', 'tax_number' => '123']), $this->headers)
            ->assertUnprocessable()->assertJsonValidationErrors(['last_period', 'tax_number']);

        $known = (int) Contact::query()->create(['name' => 'Tono', 'tax_number' => '3201010101010002', 'tax_id_type' => 'nik', 'is_active' => true])->id;
        $this->deleteJson('/api/tax/payroll/2027/employees/'.$this->employee('Tono', ['contact_id' => $known, 'tax_number' => null]), [], $this->headers)->assertOk();
        $this->assertSame('3201010101010002', Contact::query()->find($known)->tax_number);

        $this->line('2027-08', $id, ['salary' => 5_000_000])->assertOk();
        $this->deleteJson("/api/tax/payroll/2027/employees/{$id}", [], $this->headers)->assertConflict();
        $this->putJson("/api/tax/payroll/2027/employees/{$id}", $this->employeeData('Rina', ['last_period' => '2027-07']), $this->headers)->assertUnprocessable();
        $this->deleteJson("/api/tax/payroll/2027-08/lines/{$id}", [], $this->headers)->assertOk()->assertJsonPath('data.status', 'empty')->assertJsonPath('data.available.0.name', 'Rina');
        $this->deleteJson("/api/tax/payroll/2027/employees/{$id}", [], $this->headers)->assertOk()->assertJsonCount(0, 'data.employees');
        $this->getJson('/api/tax/payroll/2023', $this->headers)->assertUnprocessable();
    }

    public function test_salaries_can_be_copied_and_filled_in_excel(): void
    {
        $budi = $this->employee('Budi');
        $sari = $this->employee('Sari');
        $this->line('2027-07', $budi, ['salary' => 15_500_000, 'bonus' => 2_000_000]);
        $copied = $this->postJson('/api/tax/payroll/2027-08/copy', [], $this->headers)->assertOk()->json('data.rows');
        $this->assertEquals([1, 15_500_000, 0], [count($copied), $copied[0]['salary'], $copied[0]['bonus']]);

        $book = $this->book($this->get('/api/tax/payroll/2027-08/template', $this->headers)->assertOk());
        $sheet = $book->getSheet(0);
        $this->assertEquals([(string) $budi, 'Budi', 15_500_000, null], [$sheet->getCell('A2')->getValue(), $sheet->getCell('B2')->getValue(), $sheet->getCell('D2')->getValue(), $sheet->getCell('D3')->getValue()]);
        $sheet->setCellValue('D3', 'Rp 10.000.000');
        $sheet->setCellValue('E3', 'sepuluh');
        $this->import('2027-08', $book)->assertUnprocessable()->assertJsonPath('errors.file.0', 'Baris 3, kolom Tunjangan dan Lembur: "sepuluh" bukan angka yang benar.');
        $sheet->setCellValue('E3', 250000);
        $rows = collect($this->import('2027-08', $book)->assertOk()->json('data.rows'))->keyBy('employee_id');
        $this->assertEquals([10_250_000, 15_500_000], [$rows[$sari]['gross'], $rows[$budi]['gross']]);
        $sheet->setCellValue('B3', 'Orang Lain');
        $this->import('2027-08', $book)->assertUnprocessable();
    }

    public function test_year_export_has_the_bpa1_figures(): void
    {
        $id = $this->employee('Tuan D', ['last_period' => '2027-08', 'start_period' => '2027-08']);
        $this->line('2027-08', $id, ['salary' => 17_500_000, 'pension' => 100_000]);
        $book = $this->book($this->get('/api/tax/payroll/2027/export', $this->headers)->assertOk());

        $this->assertSame(['Keterangan', 'Per Bulan', 'BPA1'], $book->getSheetNames());
        [$titles, $row] = $book->getSheetByName('BPA1')->toArray(null, false, false);
        $this->assertCount(count(array_filter($titles)), array_filter($row, fn ($value): bool => $value !== null && $value !== '') + [2 => '']);
        $data = array_combine($titles, $row);
        $this->assertEquals(['3201010101010001', '21-100-01', 17_500_000, 500_000, 16_900_000, 54_000_000, 0], [$data['NIK / NPWP'], $data['Kode Objek Pajak'], $data['8. Penghasilan Bruto'], $data['9. Biaya Jabatan'], $data['13. Penghasilan Neto'], $data['16. PTKP'], $data['23. Masa Pajak Terakhir']]);
    }

    public function test_calendar_and_salaries_are_only_for_people_with_payroll_permission(): void
    {
        $id = $this->employee('Budi');
        $this->line('2027-07', $id, ['salary' => 15_500_000]);
        $items = collect($this->getJson('/api/tax/calendar/2027', $this->headers)->assertOk()->json('data.items'))->keyBy(fn (array $item): string => $item['type'].'|'.$item['period']);
        $this->assertEquals(['calculate', 1_085_000, '2027-08-16'], [$items['pph_21|2027-07']['status'], $items['pph_21|2027-07']['amount'], $items['pph_21|2027-07']['due_date']]);
        // Agustus belum diisi sama sekali, jadi diingatkan tanpa angka.
        $this->assertSame(['calculate', null], [$items['pph_21|2027-08']['status'], $items['pph_21|2027-08']['amount']]);
        $this->assertSame(['report', '2027-08-20'], [$items['spt_21|2027-07']['status'], $items['spt_21|2027-07']['due_date']]);
        $this->assertFalse($items->has('spt_21|2027-08'));
        $this->postMonth('2027-07')->assertOk();
        $this->pay('2027-07', 1_085_000)->assertOk();
        $this->putJson('/api/tax/calendar/filings/spt_21/2027-07', ['filed_on' => '2027-08-18', 'receipt_number' => null, 'note' => null], $this->headers)->assertOk();

        $this->member->update(['full_access' => false, 'is_owner' => false, 'role' => 'viewer']);
        $this->member->assignedPermissions()->sync(Permission::query()->whereIn('key', ['tax.calendar.view', 'tax.calendar.edit', 'tax.umkm.view'])->pluck('id'));
        $calendar = $this->getJson('/api/tax/calendar/2027', $this->headers)->assertOk()->json('data');
        $this->assertSame([true, []], [$calendar['payroll_hidden'], $calendar['payments']]);
        $this->assertSame([], array_filter($calendar['items'], fn (array $item): bool => str_ends_with($item['type'], '_21')));
        $this->deleteJson('/api/tax/calendar/filings/spt_21/2027-07', [], $this->headers)->assertForbidden();
        $this->getJson('/api/tax/payroll/2027', $this->headers)->assertForbidden();
        $this->getJson('/api/tax/payroll/2027-07', $this->headers)->assertForbidden();
        $this->get('/api/tax/payroll/2027/export', $this->headers)->assertForbidden();
    }

    private function employee(string $name, array $data = [], ?int $id = null): int
    {
        $payload = $this->employeeData($name, $data);
        $response = $id === null ? $this->postJson('/api/tax/payroll/2027/employees', $payload, $this->headers) : $this->putJson("/api/tax/payroll/2027/employees/{$id}", $payload, $this->headers);

        return (int) max(array_column($response->assertOk()->json('data.employees'), 'id'));
    }

    private function employeeData(string $name, array $data = []): array
    {
        return $data + [
            'contact_id' => null, 'name' => $name, 'tax_number' => '3201 0101 0101 0001', 'kind' => 'permanent', 'position' => null, 'start_period' => null, 'last_period' => null, 'tax_borne' => 'employee',
            'object_code' => null, 'expense_account_id' => null, 'department_id' => null, 'ptkp_status' => 'TK/0', 'outside_months' => 0, 'outside_gross' => 0, 'outside_deductions' => 0, 'outside_tax' => 0,
            'prior_net' => 0, 'prior_tax' => 0, 'annualized' => false,
        ];
    }

    private function line(string $period, int $employee, array $data): TestResponse
    {
        $zero = array_fill_keys(['salary', 'allowance', 'bonus', 'insurance', 'in_kind', 'pension', 'zakat', 'other_deduction', 'excluded_amount', 'days'], 0);

        return $this->putJson("/api/tax/payroll/{$period}/lines/{$employee}", $data + $zero, $this->headers);
    }

    private function month(string $period): array
    {
        return $this->getJson("/api/tax/payroll/{$period}", $this->headers)->assertOk()->json('data');
    }

    private function postMonth(string $period, array $data = []): TestResponse
    {
        $end = date('Y-m-t', strtotime("{$period}-01"));

        return $this->postJson("/api/tax/payroll/{$period}/post", $data + ['journal_mode' => 'full', 'credit_account_id' => $this->accounts['cash'], 'journal_date' => $end], $this->headers);
    }

    private function pay(string $period, float $amount): TestResponse
    {
        return $this->postJson("/api/tax/payroll/{$period}/payments", ['payment_date' => '2027-09-10', 'amount' => $amount, 'cash_bank_account_id' => $this->accounts['cash']], $this->headers);
    }

    private function import(string $period, $book): TestResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'gaji');
        (new Xlsx($book))->save($path);

        return $this->upload($period, $path);
    }

    private function upload(string $period, string $path): TestResponse
    {
        $response = $this->call('POST', "/api/tax/payroll/{$period}/import", [], [], ['file' => new UploadedFile($path, 'gaji.xlsx', null, null, true)], $this->transformHeadersToServerVars($this->headers + ['Accept' => 'application/json']));
        unlink($path);

        return $response;
    }

    private function book(TestResponse $response)
    {
        $path = tempnam(sys_get_temp_dir(), 'pph21');
        file_put_contents($path, $response->streamedContent());
        $book = IOFactory::load($path);
        unlink($path);

        return $book;
    }

    private function department(): int
    {
        return (int) Department::query()->create(['code' => 'OPS', 'department_code' => 'OPS', 'name' => 'Operasional', 'department_name' => 'Operasional', 'is_active' => true])->id;
    }

    /** Saldo akun dari jurnal yang berlaku, positif = debit. */
    private function balance(string $account): float
    {
        return round(JournalEntry::query()->where('status', 'posted')->with('lines')->get()->flatMap->lines->where('account_id', $this->accounts[$account])->sum(fn ($line): float => $line->debit - $line->credit), 2) + 0.0;
    }
}
