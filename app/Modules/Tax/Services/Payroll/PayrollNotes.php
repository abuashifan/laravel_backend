<?php

namespace App\Modules\Tax\Services\Payroll;

use App\Modules\Tax\Models\TaxEmployee;
use Illuminate\Support\Carbon;

/** Kalimat yang menjelaskan hal yang perlu dicek pada gaji satu bulan. Tidak ada yang mengunci pengguna. */
class PayrollNotes
{
    /**
     * @param  array<string,mixed>  $summary
     * @param  array<int,array<string,mixed>>  $rows
     * @param  list<string>  $drafts
     * @return list<array{level:string,text:string,source:?string}>
     */
    public function month(string $period, array $summary, array $rows, int $missing, array $drafts): array
    {
        $checks = [];
        $add = function (string $level, string $text, ?string $source = null) use (&$checks): void {
            $checks[] = ['level' => $level, 'text' => $text, 'source' => $source];
        };
        if ($rows === []) {
            return [];
        }
        if (array_filter($rows, fn (array $row): bool => $row['difference'] !== 0.0) !== []) {
            $add('warning', 'Data karyawan berubah setelah bulan ini diposting, jadi pajak setahunnya tidak cocok lagi. Lihat baris yang bertanda, lalu batalkan posting dan posting lagi.');
        }
        if ($drafts !== []) {
            $add('check', 'Gaji '.$this->periodList($drafts).' masih draf. Posting bulan itu dulu, karena pajak akhir tahun dihitung dari bulan-bulan sebelumnya.');
        }
        if ($missing > 0) {
            $add('check', "{$missing} pegawai tetap belum masuk daftar gaji bulan ini. Tambahkan, atau isi bulan gaji terakhirnya bila sudah berhenti.");
        }
        $incomplete = count(array_filter($rows, fn (array $row): bool => $row['missing_months'] > 0));
        if ($incomplete > 0) {
            $add('warning', "Gaji {$incomplete} orang di tahun ini belum lengkap, jadi pajak bulan ini belum bisa dipakai. Lengkapi dulu sebelum memposting, atau isi bulan mulai bekerjanya bila memang baru masuk.");
        }
        $double = count(array_filter($rows, fn (array $row): bool => $row['double_months'] > 0));
        if ($double > 0) {
            $add('warning', "Gaji {$double} orang terhitung dua kali di tahun ini, jadi pajak bulan ini terlalu besar. Lihat baris yang bertanda.");
        }
        $refunds = array_filter($rows, fn (array $row): bool => $row['is_final'] && $row['tax'] < 0 && $row['missing_months'] === 0 && $row['double_months'] === 0);
        if ($refunds !== []) {
            $add('warning', count($refunds).' orang kelebihan dipotong sebesar Rp'.$this->number(-array_sum(array_column($refunds, 'tax'))).' sepanjang tahun. Kelebihan ini milik karyawan dan harus dikembalikan kepadanya paling lambat akhir bulan berikutnya. Di sini sudah ditambahkan ke gaji bersihnya.', 'PMK 168/2023 Pasal 21 ayat 1');
        }
        if ($summary['credit_used'] > 0) {
            $add('info', 'Kelebihan Rp'.$this->number($summary['credit_used']).' dari bulan sebelumnya mengurangi yang harus disetor bulan ini.', 'PMK 168/2023 Pasal 21 ayat 3');
        }
        if ($summary['credit_next'] > 0) {
            $add('info', 'Ada kelebihan Rp'.$this->number($summary['credit_next']).' yang mengurangi setoran bulan berikutnya.', 'PMK 168/2023 Pasal 21 ayat 3');
        }
        if (str_ends_with($period, '-12') && array_filter($rows, fn (array $row): bool => $row['is_final']) !== []) {
            $add('info', 'Desember adalah bulan hitung ulang. Pajak pegawai tetap dihitung untuk setahun penuh, lalu dikurangi yang sudah dipotong dari Januari. Karena itu potongannya bisa jauh berbeda dari bulan biasa.', 'PMK 168/2023 Pasal 15 ayat 1');
        }

        return $checks;
    }

    /** @return list<array{level:string,text:string}> */
    public function row(array $row, int $year): array
    {
        $issues = [];
        if (! $row['has_tax_id']) {
            $issues[] = ['level' => 'warning', 'text' => 'NIK atau NPWP belum diisi, jadi pajaknya dihitung 20% lebih tinggi dan bukti potongnya belum bisa dibuat. Isi di data karyawan.'];
        }
        if ($row['difference'] !== 0.0) {
            $issues[] = ['level' => 'warning', 'text' => 'Dengan data terbaru, pajaknya berbeda Rp'.$this->number($row['difference']).' dari yang diposting.'];
        }
        if ($row['missing_months'] > 0) {
            $issues[] = ['level' => 'check', 'text' => "Gaji {$row['missing_months']} bulan di tahun {$year} belum ada, jadi pajak setahunnya belum lengkap. Isi bulan yang kosong, atau isi \"Gaji sebelum memakai Finlite\" di data karyawan."];
        }
        if ($row['double_months'] > 0) {
            $issues[] = ['level' => 'warning', 'text' => "Gaji {$row['double_months']} bulan terhitung dua kali. Periksa bulan mulai bekerja dan \"Gaji sebelum memakai Finlite\" di data karyawan. Jumlah bulannya jangan memasukkan bulan yang gajinya diisi di Finlite."];
        }
        if ($row['net_pay'] < 0) {
            $issues[] = ['level' => 'warning', 'text' => 'Gaji bersihnya di bawah nol. Periksa potongannya.'];
        }
        if ($row['kind'] === TaxEmployee::DAILY && $row['gross'] > 0 && $row['inputs']['days'] === 1) {
            $issues[] = ['level' => 'check', 'text' => 'Dihitung sebagai upah satu hari. Isi jumlah hari kerjanya bila lebih, karena pajaknya mengikuti rata-rata sehari.'];
        }

        return $issues;
    }

    public function periodName(string $period): string
    {
        return Carbon::parse("{$period}-01")->locale('id')->translatedFormat('F Y');
    }

    /** @param  list<string>  $periods */
    public function periodList(array $periods): string
    {
        $names = array_map($this->periodName(...), $periods);

        return count($names) < 2 ? $names[0] : implode(', ', array_slice($names, 0, -1)).' dan '.end($names);
    }

    private function number(float $value): string
    {
        return number_format($value, 0, ',', '.');
    }
}
