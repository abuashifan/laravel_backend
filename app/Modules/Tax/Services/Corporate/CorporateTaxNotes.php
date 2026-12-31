<?php

namespace App\Modules\Tax\Services\Corporate;

use App\Modules\Tax\Models\TaxCorporateYear;
use App\Modules\Tax\Models\TaxProfile;
use App\Shared\Models\FiscalYear;
use App\Shared\Tenant\TenantContext;
use Illuminate\Support\Facades\DB;

/** Hal yang perlu dicek sebelum hitungan PPh Badan dipakai. Hanya peringatan, tidak ada yang menghalangi posting. */
class CorporateTaxNotes
{
    public function __construct(private readonly FiscalProfitService $profit, private readonly TenantContext $tenantContext) {}

    /**
     * @param  array<string,mixed>  $figures
     * @return list<array{level:string,text:string,source:string}>
     */
    public function for(int $year, TaxCorporateYear $record, array $figures, TaxProfile $profile): array
    {
        $notes = [];
        $add = function (string $level, string $text, string $source = '') use (&$notes): void {
            $notes[] = ['level' => $level, 'text' => $text, 'source' => $source];
        };
        $previous = $year - 1;
        $accounts = collect($figures['accounts']);
        $assets = collect($figures['assets']);

        $fiscal = FiscalYear::query()->where('company_id', $this->tenantContext->company()?->id)->where('year', $year)->first();
        if ($fiscal && ! str_ends_with($fiscal->start_date->toDateString(), '-01-01')) {
            $add('warning', 'Tahun buku perusahaan ini tidak mulai 1 Januari. Halaman ini selalu menghitung Januari sampai Desember, jadi angkanya belum bisa dipakai.', 'UU KUP Pasal 1');
        }
        if ($fiscal?->isClosed() && ! $record->isPosted()) {
            $add('check', "Tahun buku {$year} sudah ditutup, padahal PPh Badan belum diposting. Buka kembali tahun bukunya, posting PPh Badan, lalu tutup lagi, supaya Laba Ditahan sudah dikurangi pajak.");
        }
        if ($this->profit->hasOpening($year)) {
            $add('check', "Sebagian pendapatan dan biaya {$year} berasal dari saldo awal. Rinciannya tidak ada di Finlite, jadi periksa koreksi fiskal dan penyusutan untuk bulan-bulan sebelum memakai Finlite.");
        }
        $registered = $profile->registered_year;
        if (! $this->isPosted($previous) && ($registered === null || $registered < $year)) {
            $add('check', "PPh Badan {$previous} belum diposting di Finlite. Bila tahun itu atau sebelumnya rugi menurut SPT, isi di Rugi Tahun Lalu supaya ikut dikurangkan.", 'UU PPh Pasal 6 ayat 2');
        }
        $until = min("{$year}-12", now()->subMonthNoOverflow()->format('Y-m'));
        $pending = DB::connection('tenant')->table('fixed_asset_depreciation_schedules')->where('status', 'scheduled')->where('period', '>=', "{$year}-01")->where('period', '<=', $until)->distinct()->count('period');
        if ($pending > 0) {
            $add('check', "Penyusutan aset {$pending} bulan di tahun {$year} belum diposting, jadi laba di pembukuan masih terlalu besar. Pajaknya tetap memakai penyusutan fiskal.");
        }
        $drafts = DB::connection('tenant')->table('sales_invoices')->whereIn('status', ['draft', 'approved'])->whereDate('invoice_date', '>=', "{$year}-01-01")->whereDate('invoice_date', '<=', "{$year}-12-31")->count();
        if ($drafts > 0) {
            $add('check', "Masih ada {$drafts} faktur penjualan tahun {$year} yang belum diposting, jadi belum ikut dihitung.");
        }
        if ($accounts->where('is_guess')->isNotEmpty()) {
            $add('check', $accounts->where('is_guess')->count().' akun memakai koreksi fiskal tebakan dari nama akunnya. Periksa di Koreksi per Akun.');
        }
        if ($assets->where('is_guess')->isNotEmpty()) {
            $add('check', $assets->where('is_guess')->count().' aset memakai kelompok pajak tebakan dari kategorinya. Periksa di Penyusutan Pajak.', 'PMK 72/2023 Lampiran');
        }
        $corrections = collect($figures['corrections']);
        if ($corrections->where('code', 'FNE-01')->isNotEmpty() && $corrections->where('code', 'FPO-11')->isEmpty()) {
            $add('check', 'Ada pendapatan yang sudah kena PPh final atau bukan objek pajak. Biaya untuk mendapatkannya juga tidak boleh dikurangkan. Bila ada, tambahkan koreksi FPO-11.', 'PP 94/2010 Pasal 13');
        }
        $missing = (int) collect($figures['credits'])->sum('missing_proofs');
        if ($missing > 0) {
            $add('check', "{$missing} potongan PPh 23 dari pelanggan belum ada nomor bukti potongnya. Kredit pajak perlu bukti potong, jadi minta ke pelanggan.", 'UU PPh Pasal 28');
        }
        $expired = collect($figures['losses'])->filter(fn (array $loss): bool => $loss['last_year'] < $year && $loss['available'] > 0);
        if ($expired->isNotEmpty()) {
            $add('info', 'Rugi tahun '.$expired->pluck('year')->implode(', ').' sudah lewat 5 tahun, jadi tidak dikurangkan lagi.', 'UU PPh Pasal 6 ayat 2');
        }
        if ($figures['payable'] < 0) {
            $add('info', 'Pajak yang sudah dibayar lebih besar dari yang terutang. Kelebihannya dikembalikan setelah diperiksa kantor pajak, tidak otomatis mengurangi pajak tahun depan.', 'UU PPh Pasal 28A');
        }
        if (! $figures['tariff']['facility_applies']) {
            $add('info', 'Omzet di atas Rp50 miliar, jadi semua laba kena pajak memakai tarif penuh.', 'UU PPh Pasal 31E');
        }
        $add('info', 'Bank, BUMN, BUMD, dan perusahaan terbuka punya cara menghitung angsuran PPh 25 dan tarif sendiri, yang belum dihitung di sini.', 'PMK 81/2024 Pasal 227-231');

        return $notes;
    }

    private function isPosted(int $year): bool
    {
        return TaxCorporateYear::query()->where('year', $year)->where('status', TaxCorporateYear::POSTED)->exists();
    }
}
