<?php

namespace App\Modules\Tax\Services\Payroll;

use App\Modules\Tax\Models\TaxEmployee;
use App\Shared\Exceptions\ApiException;
use App\Shared\Export\ExcelExportService;
use App\Shared\Export\TabularFileReader;
use App\Shared\Tenant\TenantContext;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/** Isi gaji lewat Excel, dan rincian PPh 21 untuk disalin ke Coretax atau diperiksa konsultan. */
class PayrollSpreadsheetService
{
    /** Judul kolom templat => kolom isian. */
    private const INPUTS = [
        'Gaji / Upah / Imbalan' => 'salary', 'Tunjangan dan Lembur' => 'allowance', 'Bonus / THR' => 'bonus', 'Premi Asuransi Dibayar Perusahaan' => 'insurance', 'Natura' => 'in_kind',
        'Iuran Pensiun / JHT Karyawan' => 'pension', 'Zakat' => 'zakat', 'Potongan Lain' => 'other_deduction', 'Bahan atau Upah Orang Lain' => 'excluded_amount', 'Jumlah Hari Kerja' => 'days',
    ];

    private const KINDS = [
        TaxEmployee::PERMANENT => 'Pegawai tetap', TaxEmployee::MONTHLY => 'Tidak tetap, dibayar bulanan', TaxEmployee::DAILY => 'Harian atau borongan', TaxEmployee::NON_EMPLOYEE => 'Bukan pegawai',
    ];

    public function __construct(
        private readonly PayrollLedger $ledger,
        private readonly PayrollNotes $notes,
        private readonly ExcelExportService $excel,
        private readonly TabularFileReader $reader,
        private readonly TenantContext $tenantContext,
    ) {}

    /** Templat berisi semua orang yang bekerja di bulan itu, dengan gaji yang sudah diisi bila ada. */
    public function template(string $period): StreamedResponse
    {
        $rows = $this->ledger->year((int) substr($period, 0, 4))['rows'][$period] ?? [];

        return $this->excel->downloadSheets([
            ['title' => 'Gaji', 'headers' => ['ID', 'Nama', 'Jenis', ...array_keys(self::INPUTS)], 'rows' => $this->ledger->employees()->filter(fn (TaxEmployee $employee): bool => $employee->worksIn($period))->map(fn (TaxEmployee $employee): array => [
                (string) $employee->id, $employee->contact->name, self::KINDS[$employee->kind],
                ...array_map(fn (string $key): ?float => ($rows[$employee->id]['inputs'][$key] ?? 0) ?: null, array_values(self::INPUTS)),
            ])->values()->all()],
            ['title' => 'Petunjuk', 'rows' => [
                ['Gaji '.$this->notes->periodName($period)], [null],
                ['Isi angka di sheet "Gaji". Jangan ubah kolom ID, karena dipakai untuk mencocokkan orangnya.'],
                ['Baris yang semua angkanya kosong dilewati, jadi gaji orang itu tidak berubah.'],
                ['"Premi Asuransi Dibayar Perusahaan" adalah JKK, JKM, dan BPJS Kesehatan bagian perusahaan. Ikut dihitung pajaknya, tetapi tidak dibayarkan ke karyawan.'],
                ['"Natura" adalah barang atau fasilitas yang kena pajak, dalam nilai rupiah.'],
                ['"Iuran Pensiun / JHT Karyawan" hanya bagian yang dipotong dari gaji karyawan. Bagian perusahaan tidak perlu diisi.'],
                ['"Potongan Lain" misalnya BPJS Kesehatan bagian karyawan. Mengurangi gaji bersih, tetapi tidak mengurangi pajak.'],
                ['"Bahan atau Upah Orang Lain" hanya untuk bukan pegawai, dan harus ada buktinya.'],
                ['"Jumlah Hari Kerja" hanya untuk pekerja harian atau borongan.'],
            ]],
        ], "gaji-{$period}");
    }

    /**
     * Membaca isian. Satu baris salah membatalkan semuanya, supaya tidak ada gaji yang masuk sebagian.
     *
     * @return array<int,array<string,float|int>> per karyawan
     */
    public function read(string $period, UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        try {
            $headers = $this->reader->fileHeaders($extension, $file->getRealPath());
            $rows = iterator_to_array($this->reader->fileRows($extension, $file->getRealPath()));
        } catch (Throwable) {
            throw $this->invalid(['Berkas tidak bisa dibaca. Gunakan berkas Excel (.xlsx) dari tombol "Unduh templat".']);
        }
        if ($missing = array_diff(['ID', 'Gaji / Upah / Imbalan'], $headers)) {
            throw $this->invalid(['Kolom '.implode(' dan ', $missing).' tidak ada. Gunakan berkas dari tombol "Unduh templat".']);
        }

        $employees = $this->ledger->employees()->keyBy('id');
        $lines = [];
        $errors = [];
        foreach ($rows as $number => $values) {
            $inputs = array_map(fn (string $header): string => trim((string) ($values[$header] ?? '')), array_flip(self::INPUTS));
            if (implode('', $inputs) === '') {
                continue;
            }
            $name = trim((string) ($values['Nama'] ?? ''));
            $employee = $employees->get((int) $values['ID']);
            if ($employee === null) {
                $errors[] = "Baris {$number}: {$name} tidak ada di daftar karyawan.";

                continue;
            }
            if ($name !== '' && mb_strtolower($name) !== mb_strtolower($employee->contact->name)) {
                $errors[] = "Baris {$number}: ID {$employee->id} adalah {$employee->contact->name}, tetapi namanya tertulis {$name}.";
            }
            if (! $employee->worksIn($period)) {
                $errors[] = "Baris {$number}: {$employee->contact->name} tidak bekerja di bulan ini menurut data karyawannya.";
            }
            if (isset($lines[$employee->id])) {
                $errors[] = "Baris {$number}: {$employee->contact->name} tertulis dua kali.";
            }
            $line = [];
            foreach ($inputs as $key => $text) {
                $value = $this->number($text);
                if ($value === null || $value > 9999999999999 || ($key === 'days' && ($value > 31 || floor($value) !== $value))) {
                    $errors[] = "Baris {$number}, kolom ".array_search($key, self::INPUTS, true).": \"{$text}\" bukan angka yang benar.";
                }
                $line[$key] = $key === 'days' ? (int) $value : (float) $value;
            }
            $lines[$employee->id] = $line;
        }
        if ($errors !== []) {
            throw $this->invalid(array_slice($errors, 0, 20));
        }
        if ($lines === []) {
            throw $this->invalid(['Tidak ada gaji yang diisi di berkas ini.']);
        }

        return $lines;
    }

    /** Rincian setahun: per orang per bulan, lalu isian bukti potong BPA1 pegawai tetap. */
    public function year(int $year): StreamedResponse
    {
        ['months' => $months, 'rows' => $rows] = $this->ledger->year($year);
        $status = fn (string $period): string => $months->get($period)->isPosted() ? 'Sudah diposting' : 'Draf';
        $monthly = [];
        $annual = [];
        foreach ($rows as $period => $people) {
            foreach ($people as $row) {
                $result = $row['result'];
                $identity = [$row['employee']->contact->tax_number, $row['employee']->contact->name];
                $monthly[] = [
                    $period, $status($period), ...$identity, $row['employee']->position, self::KINDS[$row['kind']], $row['ptkp_status'], $this->objectCode($row),
                    ...array_map(fn (string $key): float => (float) $row['inputs'][$key], ['salary', 'allowance', 'bonus', 'insurance', 'in_kind']), $row['tax_allowance'], $row['gross'],
                    $this->rateLabel($result), $row['tax'],
                    (float) $row['inputs']['pension'], (float) $row['inputs']['zakat'], (float) $row['inputs']['other_deduction'], $row['net_pay'],
                ];
                if ($row['is_final']) {
                    $a = $result['annual'];
                    $parts = $a['parts'];
                    $annual[] = [
                        ...$identity, $row['employee']->position, $row['ptkp_status'], $this->objectCode($row), $period, $status($period), (string) $a['months'], $a['annualized'] ? 'Ya' : 'Tidak',
                        round($parts['salary'] + $parts['outside'], 2), $parts['tax_allowance'], $parts['allowance'], 0.0, $parts['insurance'], $parts['in_kind'], $parts['bonus'], $a['gross'],
                        $a['occupation'], $a['pension'], $a['zakat'], round($a['occupation'] + $a['pension'] + $a['zakat'], 2), $a['net'], $a['prior_net'], $a['yearly_net'], $a['ptkp'], $a['taxable'],
                        $a['full_year_tax'], $a['tax'], $a['prior_tax'], round($a['tax'] - $a['prior_tax'], 2), $a['withheld'], $row['tax'],
                    ];
                }
            }
        }

        return $this->excel->downloadSheets([
            ['title' => 'Keterangan', 'rows' => [
                ['PPh 21 karyawan', (string) $year], ['Perusahaan', $this->tenantContext->company()?->name], [null, null],
                ['Angka ini perkiraan dari gaji yang diisi di Finlite. Cocokkan dengan Coretax atau konsultan pajak sebelum dilaporkan.', null],
                ['Sheet "Per Bulan" untuk bukti potong bulanan. Sheet "BPA1" untuk bukti potong setahun pegawai tetap; nomor di judul kolom mengikuti nomor di formulir BPA1.', null],
                ['Berkas ini berisi data gaji. Simpan dan bagikan hanya ke orang yang berhak.', null],
            ]],
            ['title' => 'Per Bulan', 'headers' => [
                'Masa Pajak', 'Status', 'NIK / NPWP', 'Nama', 'Jabatan', 'Jenis', 'Status PTKP', 'Kode Objek Pajak', 'Gaji / Upah / Imbalan', 'Tunjangan dan Lembur', 'Bonus / THR', 'Premi Dibayar Perusahaan', 'Natura', 'Tunjangan PPh',
                'Penghasilan Bruto', 'Tarif', 'PPh 21', 'Iuran Pensiun / JHT', 'Zakat', 'Potongan Lain', 'Gaji Bersih',
            ], 'rows' => $monthly],
            ['title' => 'BPA1', 'headers' => [
                'NIK / NPWP', 'Nama', 'Jabatan', 'Status PTKP', 'Kode Objek Pajak', 'Masa Pajak Terakhir', 'Status', 'Jumlah Bulan', 'Disetahunkan', '1. Gaji', '2. Tunjangan PPh', '3. Tunjangan Lain dan Lembur', '4. Honorarium', '5. Premi Asuransi',
                '6. Natura', '7. Bonus dan THR', '8. Penghasilan Bruto', '9. Biaya Jabatan', '10. Iuran Pensiun / JHT', '11. Zakat', '12. Jumlah Pengurangan', '13. Penghasilan Neto', '14. Neto dari Tempat Sebelumnya', '15. Neto untuk Hitung PPh',
                '16. PTKP', '17. Penghasilan Kena Pajak', '18. PPh Setahun', '19. PPh Terutang', '20. Dipotong di Tempat Sebelumnya', '21. Dapat Dikreditkan', '22. Dipotong Selain Masa Terakhir', '23. Masa Pajak Terakhir',
            ], 'rows' => $annual],
        ], "pph-21-{$year}");
    }

    private function objectCode(array $row): string
    {
        return match ($row['kind']) {
            TaxEmployee::DAILY => (string) config($row['result']['method'] === 'daily_progressive' ? 'payroll_tax.daily_above_limit' : 'payroll_tax.daily'),
            TaxEmployee::NON_EMPLOYEE => $row['object_code'] ?? (string) config('payroll_tax.non_employee_default'),
            default => (string) config('payroll_tax.'.$row['kind']),
        };
    }

    private function rateLabel(array $result): string
    {
        return match (true) {
            $result['method'] === 'final' => 'Hitung ulang setahun',
            isset($result['rate']) => rtrim(rtrim(number_format($result['rate'], 2, ',', ''), '0'), ',').'%',
            default => 'Tarif Pasal 17',
        };
    }

    /** Angka dari Excel, atau teks seperti "5.000.000", "5,000,000", dan "Rp 5.000.000,50". null = bukan angka. */
    private function number(string $text): ?float
    {
        $text = preg_replace('/^rp\.?|\s/iu', '', $text);

        return match (true) {
            $text === '' || $text === '-' => 0.0,
            (bool) preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $text) => (float) str_replace(['.', ','], ['', '.'], $text),
            (bool) preg_match('/^\d{1,3}(,\d{3})+(\.\d{1,2})?$/', $text) => (float) str_replace(',', '', $text),
            (bool) preg_match('/^\d+([.,]\d{1,2})?$/', $text) => (float) str_replace(',', '.', $text),
            default => null,
        };
    }

    /** @param  list<string>  $messages */
    private function invalid(array $messages): ApiException
    {
        return ApiException::make('IMPORT_FILE_INVALID', $messages[0].(count($messages) > 1 ? ' Ada '.(count($messages) - 1).' masalah lain.' : ''), 422, ['file' => $messages]);
    }
}
