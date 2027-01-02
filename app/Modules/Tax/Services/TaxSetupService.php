<?php

namespace App\Modules\Tax\Services;

use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\Tax\Models\TaxProfile;
use App\Modules\Tax\Models\TaxUmkmMonth;
use App\Modules\Tax\Services\Corporate\CorporateTaxService;
use App\Modules\Tax\Services\Payroll\PayrollService;
use App\Shared\AccountMapping\AccountMappingKey;
use App\Shared\Models\Company;
use App\Shared\Models\FiscalYear;
use App\Shared\Permission\PermissionService;
use App\Shared\TransactionLifecycle\TransactionDateGuardService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Panduan Mulai: yang perlu diisi supaya pajak setahun penuh bisa dihitung, termasuk bila add-on dibeli di tengah tahun.
 *
 * Statusnya dibaca dari data, bukan dicentang pengguna: `done` sudah beres, `todo` harus dikerjakan, `check` hanya perlu bila
 * memang ada, `info` tidak perlu dikerjakan di sini. Tidak ada langkah yang mengunci layar lain.
 */
class TaxSetupService
{
    private const ACCOUNTS = [
        'final' => [AccountMappingKey::TAX_PPH_FINAL_EXPENSE, AccountMappingKey::TAX_PPH_FINAL_PAYABLE],
        'general' => [AccountMappingKey::TAX_CORPORATE_TAX_EXPENSE, AccountMappingKey::TAX_PPH29_PAYABLE, AccountMappingKey::TAX_PPH25_PREPAID, AccountMappingKey::TAX_PPH23_PREPAID],
        'payroll' => [AccountMappingKey::TAX_PPH21_PAYABLE, AccountMappingKey::TAX_PAYROLL_EXPENSE, AccountMappingKey::TAX_PAYROLL_DEDUCTIONS_PAYABLE],
    ];

    public function __construct(
        private readonly TaxProfileService $profiles,
        private readonly UmkmTaxService $umkm,
        private readonly CorporateTaxService $corporate,
        private readonly PayrollService $payroll,
        private readonly TaxCalendarService $calendar,
        private readonly PermissionService $permissions,
        private readonly TransactionDateGuardService $dateGuard,
    ) {}

    /** @return array{year:int,income_tax_scheme:?string,steps:list<array{key:string,title:string,status:string,text:string}>} */
    public function guide(Company $company, ?int $year = null): array
    {
        $year ??= $this->defaultYear();
        $profile = $this->profiles->profile();
        $ready = $profile->entity_type !== null && $profile->income_tax_scheme !== null;
        $payroll = $this->permissions->can('tax.payroll.view') ? $this->payroll->completeness($year) : null;

        return [
            'year' => $year,
            'income_tax_scheme' => $profile->income_tax_scheme,
            'steps' => array_values(array_filter([
                $this->profileStep($profile, $company, $ready),
                $this->accountStep($ready ? $profile->income_tax_scheme : null, ($payroll['employees'] ?? 0) > 0),
                $this->fiscalYearStep($company, $year),
                ...$this->incomeTaxSteps($profile, $year, $ready),
                $payroll === null ? null : $this->payrollStep($payroll, $year),
                $this->step('withholding', 'PPh 23 dan PPh 4(2) yang Anda potong', 'info', 'Potongan sebelum add-on aktif tidak muncul di sini. Bila sudah disetor dan dilaporkan, tidak perlu diisi ulang. Mulai sekarang, pilih jenis potongannya saat mencatat Pembayaran Lainnya, lalu bukti potongnya terbentuk sendiri.'),
                $this->step('calendar', 'Pengingat tenggat', 'info', 'Kalender Pajak mengingatkan mulai masa pajak '.$this->periodName($this->calendar->trackedFrom()).'. Yang lebih lama tetap tampil, tetapi tidak disebut terlambat, karena Finlite tidak tahu apakah sudah Anda laporkan.'),
            ])),
        ];
    }

    /** Sampai April yang dikerjakan biasanya masih tahun lalu, karena SPT Tahunannya belum dilaporkan. */
    private function defaultYear(): int
    {
        $year = (int) now()->format('Y');
        $previous = $year - 1;
        $hasRecords = now()->month <= 4 && DB::connection('tenant')->table('journal_entries')->where('status', 'posted')
            ->whereDate('journal_date', '>=', "{$previous}-01-01")->whereDate('journal_date', '<=', "{$previous}-12-31")->exists();

        return $hasRecords ? $previous : $year;
    }

    private function profileStep(TaxProfile $profile, Company $company, bool $ready): array
    {
        $missing = array_keys(array_filter([
            'bentuk usaha' => $profile->entity_type === null, 'skema PPh' => $profile->income_tax_scheme === null,
            'tahun terdaftar NPWP' => $profile->registered_year === null, 'NPWP perusahaan' => blank($company->tax_number),
        ]));

        return match (true) {
            ! $ready => $this->step('profile', 'Profil Pajak', 'todo', 'Isi '.$this->join($missing).'. Langkah berikutnya menyesuaikan isian ini.'),
            $missing !== [] => $this->step('profile', 'Profil Pajak', 'check', 'Skemanya sudah dipilih. Lengkapi juga '.$this->join($missing).'.'),
            default => $this->step('profile', 'Profil Pajak', 'done', $profile->income_tax_scheme === 'final' ? 'Memakai PPh final UMKM, dihitung dari omzet.' : 'Memakai tarif umum, dihitung dari laba.'),
        };
    }

    private function accountStep(?string $scheme, bool $hasEmployees): ?array
    {
        $keys = [...($scheme === null ? [] : self::ACCOUNTS[$scheme]), ...($hasEmployees ? self::ACCOUNTS['payroll'] : [])];
        if ($keys === []) {
            return null;
        }
        $mapped = AccountMapping::query()->active()->whereIn('mapping_key', $keys)->whereNotNull('account_id')->pluck('mapping_key')->all();
        $missing = array_map(fn (string $key): string => '"'.(config('account_mappings.required_mappings')[$key]['label'] ?? $key).'"', array_values(array_diff($keys, $mapped)));

        return $missing === []
            ? $this->step('accounts', 'Akun pajak', 'done', 'Semua akun yang diperlukan sudah dipilih.')
            : $this->step('accounts', 'Akun pajak', 'todo', 'Akun '.$this->join($missing).' belum dipilih, jadi pajaknya belum bisa diposting. Buat akunnya di Data Utama bila belum ada, lalu pilih di Pemetaan Akun.');
    }

    private function fiscalYearStep(Company $company, int $year): array
    {
        $title = "Tahun buku {$year}";
        $fiscal = FiscalYear::query()->where('company_id', $company->id)->where('year', $year)->first();
        if ($fiscal === null) {
            return $this->step('fiscal_year', $title, 'todo', "Tahun buku {$year} belum dibuat, jadi transaksi dan pajak di tahun itu belum bisa dicatat.");
        }
        if ($fiscal->isClosed()) {
            return $this->step('fiscal_year', $title, 'check', 'Sudah ditutup. Menandai pajak yang sudah dibayar tetap bisa. Buka kembali tahun bukunya hanya bila ada pajak yang masih harus diposting.');
        }
        $last = min("{$year}-12", now()->format('Y-m'));
        $locked = array_filter(array_map(fn (int $month): string => sprintf('%d-%02d', $year, $month), range(1, 12)), fn (string $period): bool => $period <= $last
            && $this->dateGuard->lockDenialForCompany($company, Carbon::parse("{$period}-01")->endOfMonth()->toDateString()) !== null);

        return $locked === []
            ? $this->step('fiscal_year', $title, 'done', 'Terbuka, jadi pajaknya bisa diposting.')
            : $this->step('fiscal_year', $title, 'check', $this->periodRange(array_values($locked)).' terkunci. Menandai pajak yang sudah dibayar tetap bisa, tetapi posting di bulan itu ditolak sampai kuncinya dibuka.');
    }

    /** @return list<array<string,string>> */
    private function incomeTaxSteps(TaxProfile $profile, int $year, bool $ready): array
    {
        return match (true) {
            ! $ready => [],
            $profile->income_tax_scheme === 'final' => $this->permissions->can('tax.umkm.view') ? $this->umkmSteps($profile, $year) : [],
            // PPh Badan hanya untuk badan usaha.
            $profile->entity_type === 'individual' => [$this->step('individual', 'PPh orang pribadi', 'info', 'Pajak orang pribadi dengan tarif umum belum bisa dihitung di Finlite. Pakai laporan Laba Rugi sebagai bahan menghitungnya bersama konsultan pajak.')],
            default => $this->permissions->can('tax.corporate.view') ? $this->corporateSteps($profile, $year) : [],
        };
    }

    /** @return list<array<string,string>> */
    private function umkmSteps(TaxProfile $profile, int $year): array
    {
        $data = $this->umkm->year($year);
        $months = collect($data['months']);
        $steps = [];

        $finished = $months->where('period', '<', now()->format('Y-m'));
        $outside = TaxUmkmMonth::query()->where('period', 'like', "{$year}-%")->where('outside_turnover', '>', 0)->exists();
        $opening = round((float) $months->sum('opening_revenue'), 2);
        $empty = $finished->takeWhile(fn (array $month): bool => $month['turnover'] <= 0);
        $steps[] = match (true) {
            $outside => $this->step('umkm_turnover', 'Omzet sebelum memakai Finlite', 'done', 'Omzet di luar Finlite sudah diisi.'),
            $opening > 0 => $this->step('umkm_turnover', 'Omzet sebelum memakai Finlite', 'todo', 'Ada pendapatan '.$this->money($opening).' dari saldo awal. Bulannya tidak diketahui, jadi belum ikut dihitung. Buka tiap bulan itu, lalu isi "Omzet di luar Finlite" di Isian Tambahan.'),
            $empty->isNotEmpty() && $profile->registered_year !== $year => $this->step('umkm_turnover', 'Omzet sebelum memakai Finlite', 'check', $this->periodRange($empty->pluck('period')->values()->all()).' belum ada omzetnya. Bila waktu itu sudah berjualan, buka bulannya dan isi "Omzet di luar Finlite" di Isian Tambahan.'),
            default => $this->step('umkm_turnover', 'Omzet sebelum memakai Finlite', 'done', 'Omzet tiap bulan dibaca dari pembukuan, tidak perlu diisi.'),
        };

        $known = $data['previous_year_turnover'] !== null || $data['recorded_previous_year_turnover'] > 0 || $profile->registered_year === $year;
        $steps[] = $known
            ? $this->step('umkm_previous', 'Omzet tahun '.($year - 1), 'done', 'Sudah diketahui, dipakai memeriksa batas omzet setahun.')
            : $this->step('umkm_previous', 'Omzet tahun '.($year - 1), 'check', 'Belum diketahui. Isi di Pengaturan Omzet, karena skema 0,5% punya batas omzet setahun.');

        $guesses = count(array_filter($data['accounts'], fn (array $account): bool => $account['is_guess']));
        $steps[] = $guesses === 0
            ? $this->step('umkm_accounts', 'Akun pendapatan', 'done', 'Pilihan akun yang kena 0,5% sudah diperiksa.')
            : $this->step('umkm_accounts', 'Akun pendapatan', 'check', "{$guesses} akun masih ditebak dari namanya. Periksa di Pilih Akun, lalu simpan.");

        $waiting = $months->where('status', 'ready');
        $steps[] = $waiting->isEmpty()
            ? $this->step('umkm_months', 'Pajak bulan yang sudah lewat', 'done', 'Semua bulan yang ada pajaknya sudah diposting atau ditandai sudah dibayar.')
            : $this->step('umkm_months', 'Pajak bulan yang sudah lewat', 'todo', $waiting->count().' bulan ada pajaknya, jumlahnya '.$this->money((float) $waiting->sum('due')).': '.$this->join($waiting->map(fn (array $month): string => $this->periodName($month['period']))->values()->all()).'. Yang sudah dibayar dan dicatat sendiri: tekan Sudah Dibayar Sebelumnya, jangan diposting lagi. Yang belum dibayar: posting, lalu catat setorannya.');

        return $steps;
    }

    /** @return list<array<string,string>> */
    private function corporateSteps(TaxProfile $profile, int $year): array
    {
        $data = $this->corporate->year($year);
        $credits = collect($data['credits']);
        $months = collect($data['installments']['months'])->where('period', '<', now()->format('Y-m'));
        $steps = [];

        $unpaid = $months->whereIn('status', ['due', 'partial'])->count();
        $steps[] = match (true) {
            $credits->contains('code', 'pph_25') => $this->step('corporate_installments', 'Angsuran PPh 25', 'done', 'Angsuran yang sudah dibayar sudah diisi sebagai kredit pajak.'),
            $months->contains('status', 'unknown') => $this->step('corporate_installments', 'Angsuran PPh 25', 'check', 'Besar angsurannya belum diketahui. Isi di tab Angsuran PPh 25 sesuai SPT Tahunan terakhir, atau 0 bila memang tidak ada.'),
            $unpaid > 0 => $this->step('corporate_installments', 'Angsuran PPh 25', 'check', "{$unpaid} bulan belum ada setorannya di Finlite. Yang sudah dibayar dan dijurnal sendiri jangan dicatat lagi. Jumlahkan, lalu tambahkan sebagai kredit pajak PPh 25 dengan akun yang dulu dipakai."),
            default => $this->step('corporate_installments', 'Angsuran PPh 25', 'done', 'Tidak ada angsuran yang menunggu.'),
        };

        $others = $credits->where('code', '!=', 'pph_25');
        $steps[] = $others->isNotEmpty()
            ? $this->step('corporate_credits', 'PPh yang dipotong pihak lain', 'done', 'Sudah ada kredit pajak '.$this->money((float) $others->sum('amount')).'. Tambahkan bila ada bukti potong lain.')
            : $this->step('corporate_credits', 'PPh yang dipotong pihak lain', 'check', 'Bila pelanggan pernah memotong PPh 23, atau ada PPh 22 impor, tambahkan sebagai kredit pajak dari bukti potongnya. Kalau tidak diisi, pajaknya terhitung terlalu besar.');

        $previous = $year - 1;
        if (collect($data['losses'])->isNotEmpty() || ($profile->registered_year !== null && $profile->registered_year >= $year)) {
            $steps[] = $this->step('corporate_losses', 'Rugi tahun lalu', 'done', 'Sudah diisi, atau usahanya baru mulai tahun ini.');
        } else {
            $steps[] = $this->step('corporate_losses', 'Rugi tahun lalu', 'check', "Bila SPT Tahunan {$previous} atau sebelumnya menyatakan rugi, isi di Rugi Tahun Lalu supaya mengurangi pajak tahun ini.");
        }

        $accounts = collect($data['accounts'])->where('is_guess')->count();
        $assets = collect($data['assets'])->where('is_guess')->count();
        $guesses = array_keys(array_filter(["{$accounts} akun" => $accounts > 0, "{$assets} aset" => $assets > 0]));
        $steps[] = $guesses === []
            ? $this->step('corporate_fiscal', 'Koreksi dan penyusutan menurut pajak', 'done', 'Perlakuan akun dan aset sudah diperiksa.')
            : $this->step('corporate_fiscal', 'Koreksi dan penyusutan menurut pajak', 'check', $this->join($guesses).' masih ditebak dari nama atau kategorinya. Periksa di tab Koreksi per Akun dan Penyusutan Pajak.');

        $steps[] = match (true) {
            $data['status'] === 'running' => $this->step('corporate_post', "Posting PPh Badan {$year}", 'info', 'Dilakukan terakhir, setelah tahunnya selesai dan langkah lain beres. Sesudah itu baru tutup buku.'),
            $data['status'] === 'ready' && $data['has_records'] => $this->step('corporate_post', "Posting PPh Badan {$year}", 'todo', 'Belum diposting. Lakukan terakhir, setelah langkah lain beres dan sebelum tutup buku.'),
            $data['status'] === 'ready' => $this->step('corporate_post', "Posting PPh Badan {$year}", 'info', "Belum ada transaksi di tahun {$year}, jadi belum ada yang diposting."),
            default => $this->step('corporate_post', "Posting PPh Badan {$year}", 'done', 'Sudah diposting.'),
        };

        return $steps;
    }

    /** @param  array{employees:int,incomplete:int}  $payroll */
    private function payrollStep(array $payroll, int $year): array
    {
        return match (true) {
            $payroll['employees'] === 0 => $this->step('payroll', 'PPh 21 karyawan', 'check', 'Belum ada karyawan. Bila ada orang yang digaji, tambahkan dulu. Kalau tidak ada, lewati langkah ini.'),
            $payroll['incomplete'] > 0 => $this->step('payroll', 'PPh 21 karyawan', 'todo', "Gaji {$payroll['incomplete']} pegawai tetap di tahun {$year} belum lengkap. Untuk bulan sebelum memakai Finlite, cukup isi sekali jumlah gaji dan pajaknya di data karyawan. Tidak perlu mengetik ulang tiap bulan."),
            default => $this->step('payroll', 'PPh 21 karyawan', 'done', 'Gaji pegawai tetap sudah lengkap sampai bulan lalu.'),
        };
    }

    /** @return array{key:string,title:string,status:string,text:string} */
    private function step(string $key, string $title, string $status, string $text): array
    {
        return ['key' => $key, 'title' => $title, 'status' => $status, 'text' => $text];
    }

    /** @param  list<string>  $words */
    private function join(array $words): string
    {
        return count($words) < 2 ? ($words[0] ?? '') : implode(', ', array_slice($words, 0, -1)).' dan '.end($words);
    }

    /** @param  list<string>  $periods  berurutan */
    private function periodRange(array $periods): string
    {
        $first = $this->periodName($periods[0]);

        return count($periods) === 1 ? $first : count($periods).' bulan ('.$first.' sampai '.$this->periodName(end($periods)).')';
    }

    private function periodName(string $period): string
    {
        return Carbon::parse("{$period}-01")->locale('id')->translatedFormat('F Y');
    }

    private function money(float $amount): string
    {
        return 'Rp'.number_format($amount, 0, ',', '.');
    }
}
