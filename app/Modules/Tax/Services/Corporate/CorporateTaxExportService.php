<?php

namespace App\Modules\Tax\Services\Corporate;

use App\Modules\Tax\Models\TaxFiscalAsset;
use App\Shared\Export\ExcelExportService;
use App\Shared\Tenant\TenantContext;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Kertas kerja PPh Badan untuk konsultan pajak: satu berkas Excel dengan rincian tiap langkahnya. */
class CorporateTaxExportService
{
    private const GROUPS = [
        'group_1' => 'Kelompok 1', 'group_2' => 'Kelompok 2', 'group_3' => 'Kelompok 3', 'group_4' => 'Kelompok 4',
        'building_permanent' => 'Bangunan permanen', 'building_temporary' => 'Bangunan tidak permanen', TaxFiscalAsset::NONE => 'Tidak disusutkan',
    ];

    private const CREDITS = ['pph_22' => 'PPh 22', 'pph_23' => 'PPh 23', 'pph_24' => 'PPh 24', 'pph_25' => 'PPh 25'];

    public function __construct(private readonly CorporateTaxService $service, private readonly ExcelExportService $excel, private readonly TenantContext $tenantContext) {}

    public function download(int $year): StreamedResponse
    {
        $data = $this->service->year($year);

        return $this->excel->downloadSheets([
            ['title' => 'Ringkasan', 'rows' => $this->summary($year, $data)],
            ['title' => 'Koreksi per Akun', 'headers' => ['Kode Akun', 'Nama Akun', 'Jenis', 'Nilai Pembukuan', 'Kode Koreksi', 'Bagian Dikoreksi (%)', 'Koreksi', 'Nilai Pajak'], 'rows' => array_map(fn (array $row): array => [
                $row['code'], $row['name'], $row['type'] === 'revenue' ? 'Pendapatan' : 'Beban', $row['amount'], $row['correction_code'], $row['correction_code'] === null ? null : $row['percent'],
                $row['correction'], round($row['amount'] + ($row['type'] === 'revenue' ? 1 : -1) * $row['correction'], 2),
            ], $data['accounts'])],
            ['title' => 'Semua Koreksi', 'headers' => ['Kode', 'Jenis Koreksi', 'Keterangan', 'Jumlah', 'Dasar', 'Asal'], 'rows' => array_map(fn (array $row): array => [
                $row['code'], $row['label'], $row['description'], $row['amount'], $row['source'], ['account' => 'Akun', 'asset' => 'Aset tetap', 'manual' => 'Diisi sendiri'][$row['origin']],
            ], $data['corrections'])],
            ['title' => 'Penyusutan Fiskal', 'headers' => ['Nomor Aset', 'Nama', 'Kelompok', 'Metode', 'Tanggal Perolehan', 'Harga Perolehan', 'Nilai Buku Fiskal Awal Tahun', 'Penyusutan Fiskal', 'Penyusutan Pembukuan', 'Nilai Buku Fiskal Akhir Tahun', 'Untung/Rugi Pelepasan Fiskal', 'Untung/Rugi Pelepasan Pembukuan'], 'rows' => array_map(fn (array $row): array => [
                $row['number'], $row['name'], self::GROUPS[$row['fiscal_group']], $row['life'] === null ? '-' : ($row['method'] === TaxFiscalAsset::DECLINING ? 'Saldo menurun' : 'Garis lurus'), $row['acquired_on'], $row['cost'],
                $row['opening_value'], $row['fiscal_depreciation'], $row['booked_depreciation'], $row['closing_value'], $row['fiscal_gain'], $row['booked_gain'],
            ], $data['assets'])],
            ['title' => 'Kompensasi Rugi', 'headers' => ['Tahun Rugi', 'Rugi Fiskal', 'Sudah Dipakai Sebelumnya', "Dipakai Tahun {$year}", 'Sisa', 'Terakhir Bisa Dipakai'], 'rows' => array_map(fn (array $row): array => [
                (string) $row['year'], $row['amount'], $row['used_before'], $row['used'], round($row['available'] - $row['used'], 2), (string) $row['last_year'],
            ], $data['losses'])],
            ['title' => 'Kredit Pajak', 'headers' => ['Jenis', 'Keterangan', 'Nomor Bukti', 'Jumlah'], 'rows' => [
                ...array_map(fn (array $row): array => [self::CREDITS[$row['code']], $row['description'], $row['proof_number'], $row['amount']], $data['credits']),
                ...collect($data['installments']['months'])->flatMap(fn (array $month): array => array_map(fn (array $payment): array => ['PPh 25', "Angsuran {$month['period']}, disetor {$payment['payment_date']}", $payment['ntpn'], $payment['amount']], $month['payments']))->all(),
            ]],
            ['title' => 'Peraturan', 'headers' => ['Aturan', 'Nilai', 'Dasar', 'Berlaku Sejak', 'Diperiksa Konsultan'], 'rows' => array_map(fn (array $rule): array => [
                $rule['name'], $rule['value'], $rule['source'], $rule['effective_from'], $rule['reviewed_at'] ?? 'Belum',
            ], $data['rules'])],
        ], "kertas-kerja-pph-badan-{$year}");
    }

    /** @return list<list<mixed>> */
    private function summary(int $year, array $data): array
    {
        $tariff = $data['tariff'];
        $next = $data['next_installment'];
        $percent = fn (float $value): string => rtrim(rtrim(number_format($value, 2, ',', ''), '0'), ',').'%';

        return [
            ['Kertas Kerja PPh Badan', null], ['Perusahaan', $this->tenantContext->company()?->name], ['Tahun pajak', (string) $year],
            ['Status', $data['posted_tax'] === null ? 'Perkiraan, belum diposting' : 'Sudah diposting. Angka di bawah adalah hitungan terbaru.'], [null, null],
            ['Pendapatan menurut pembukuan', $data['profit']['revenue']], ['Beban menurut pembukuan (tanpa PPh Badan)', $data['profit']['expense']], ['Laba di luar Finlite', $data['profit']['outside']],
            ['Laba sebelum PPh Badan', $data['profit']['total']], ['Koreksi penambah', $data['positive_corrections']], ['Koreksi pengurang', $data['negative_corrections']],
            ['Laba menurut pajak (penghasilan neto fiskal)', $data['net_income']], ['Kompensasi rugi', $data['loss_used']], ['Penghasilan Kena Pajak, dibulatkan ke bawah ke ribuan', $tariff['taxable']], [null, null],
            ['Peredaran bruto', $data['turnover']],
            ["Bagian yang mendapat potongan tarif, {$percent($tariff['facility_rate'])}", $tariff['facility_taxable']], ['Pajak bagian itu', $tariff['facility_tax']],
            ["Bagian dengan tarif penuh, {$percent($tariff['rate'])}", $tariff['normal_taxable']], ['Pajak bagian itu', $tariff['normal_tax']], ['PPh terutang', $tariff['tax']], [null, null],
            ['Kredit pajak dan angsuran PPh 25', $data['credit_total']], [$data['payable'] < 0 ? 'Lebih bayar' : 'Kurang bayar (PPh 29)', abs($data['payable'])], [null, null],
            ['Angsuran PPh 25 tahun '.($year + 1), null], ['Penghasilan yang menjadi dasar', $next['base']], ['Kompensasi rugi', $next['loss']], ['Penghasilan Kena Pajak', $next['taxable']], ['PPh terutang', $next['tax']],
            ['Kredit pajak dari pihak lain', $next['credits']], ['Dibagi jumlah bulan', (string) $next['months']], ['Angsuran per bulan', $next['monthly']], [null, null],
            ['Catatan', $data['settings']['note']],
            ...array_map(fn (array $check): array => [['warning' => 'Perhatian', 'check' => 'Perlu dicek', 'info' => 'Info'][$check['level']], $check['text']], $data['checks']),
        ];
    }
}
