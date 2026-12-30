<?php

namespace Tests\Feature\Architecture;

use SplFileInfo;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Penegak batas modul setelah refactor modularisasi (Fase 8).
 *
 * Menjaga agar arsitektur tidak mundur: tidak ada namespace lama pra-refactor,
 * modul tidak saling meng-import internal (kecuali integrasi yang diizinkan),
 * dan Shared tidak bergantung ke Modules (kecuali pengecualian terdokumentasi).
 */
class ModuleBoundariesTest extends TestCase
{
    /** Prefix namespace lama yang harus sudah tidak ada lagi di app/. */
    private const LEGACY_NAMESPACES = [
        'App\\Http\\Controllers\\Api\\',
        'App\\Http\\Requests\\',
        'App\\Http\\Middleware\\',
        'App\\Services\\',
        'App\\Support\\',
        'App\\Models\\',
        'App\\Traits\\',
        'App\\Data\\',
        'App\\Contracts\\',
        'App\\Enums\\',
    ];

    /**
     * Baseline coupling lintas-modul yang SUDAH ADA sebelum/selama modularisasi.
     * Format: "{ModulSumber} → {FQCN target}". Ini didokumentasikan (bukan diizinkan
     * selamanya) — tujuan jangka panjang: kurangi via kontrak/event. Jangan tambah entri
     * baru tanpa alasan; test gagal untuk coupling di LUAR daftar ini.
     *
     * @var list<string>
     */
    private const KNOWN_MODULE_COUPLING = [
        'Accounting → App\\Modules\\Reports\\Services\\ProfitLossService',
        'Accounting → App\\Modules\\Reports\\Services\\TrialBalanceService',
        'Accounting → App\\Modules\\FixedAssets\\Services\\FixedAssetService',
        // Jurnal penutup tahun buku dibuat lewat pembangun jurnal sistem yang sama dengan modul lain.
        'Accounting → App\\Modules\\Journal\\Services\\SystemJournalBuilder',
        'CashBank → App\\Modules\\Reports\\Services\\LedgerBalanceCalculator',
        'Inventory → App\\Modules\\Purchase\\Services\\PurchaseAccountResolverService',
        'Inventory → App\\Modules\\Settings\\Services\\CompanySettingService',
        'Inventory → App\\Modules\\Journal\\Services\\SystemJournalBuilder',
        // Jembatan Kasir -> Accounting (Fase 5): jurnal Rekap Kasir dibuat lewat
        // pembangun jurnal sistem yang sama dengan Inventory, bukan menulis model
        // langsung, supaya penomoran dan status posted mengikuti aturan jurnal.
        'Pos → App\\Modules\\Journal\\Services\\SystemJournalBuilder',
        // Penyelesaian dana muka Workspace (Fase 5): jurnal biaya terverifikasi dan
        // pengembalian sisa dibuat lewat pembangun jurnal sistem yang sama.
        'CashBank → App\\Modules\\Journal\\Services\\SystemJournalBuilder',
        'Journal → App\\Modules\\Budget\\Services\\BudgetWarningService',
        'Journal → App\\Modules\\Settings\\Services\\CompanySettingService',
        // Gap B — peringatan over-budget disambungkan ke transaksi non-Journal
        // dengan pola yang sama (`BudgetWarningService::check()`, warning-only,
        // tidak pernah memblokir). Preseden arahnya sama dengan Journal di atas.
        'CashBank → App\\Modules\\Budget\\Services\\BudgetWarningService',
        'Sales → App\\Modules\\Budget\\Services\\BudgetWarningService',
        'Purchase → App\\Modules\\Budget\\Services\\BudgetWarningService',
        'Inventory → App\\Modules\\Budget\\Services\\BudgetWarningService',
        'FixedAssets → App\\Modules\\Budget\\Services\\BudgetWarningService',
        'OpeningBalance → App\\Modules\\Accounting\\Services\\FiscalYearService',
        // Papan pemantau saldo awal merekonsiliasi register aset dengan buku
        // besar, dan akun kontrol per kelas di-resolve di sisi FixedAssets —
        // menyalin logika akunnya ke modul ini pasti lepas sinkron.
        'OpeningBalance → App\\Modules\\FixedAssets\\Services\\FixedAssetService',
        'Purchase → App\\Modules\\Settings\\Services\\CompanySettingService',
        // Tarif PPN per tanggal hanya punya satu aturan, di Pengaturan. Dokumen penjualan dan
        // pembelian memakainya langsung supaya persennya tidak dihitung dengan dua cara.
        'Purchase → App\\Modules\\Settings\\Services\\TaxService',
        'Purchase → App\\Modules\\Inventory\\Services\\InventoryPurchaseIntegrationService',
        // Jembatan Gudang -> Accounting (Fase 4b Gudang): penerimaan Gudang dicatat sebagai
        // Goods Receipt lewat layanannya sendiri (nomor, status, jurnal interim), bukan menulis
        // model langsung, supaya tagihan vendor dari GR tidak menambah stok dua kali.
        'Inventory → App\\Modules\\Purchase\\Services\\GoodsReceiptService',
        'Purchase → App\\Modules\\MasterData\\Services\\AccountMappingStorageService',
        'Reports → App\\Modules\\Budget\\Requests\\BudgetComparisonRequest',
        'Reports → App\\Modules\\Budget\\Services\\BudgetComparisonService',
        'Reports → App\\Modules\\Inventory\\Services\\InventoryValuationService',
        'Reports → App\\Modules\\Purchase\\Services\\APSubsidiaryLedgerService',
        'Reports → App\\Modules\\Sales\\Services\\ARSubsidiaryLedgerService',
        'Reports → App\\Modules\\Accounting\\Services\\FiscalYearService',
        'Sales → App\\Modules\\Settings\\Services\\CompanySettingService',
        'Sales → App\\Modules\\Settings\\Services\\TaxService',
        'Sales → App\\Modules\\MasterData\\Services\\AccountMappingStorageService',
        'Sales → App\\Modules\\Inventory\\Services\\InventorySalesIntegrationService',
        'Setup → App\\Modules\\OpeningBalance\\Services\\OpeningBalanceService',
        // CoaTemplateService (apply COA template dari wizard) sengaja memakai ulang
        // service MasterData yang sudah divalidasi bisnisnya, bukan menduplikasi logic
        // create akun/sync mapping -- preseden arah yang sama sudah ada di
        // Sales/Purchase → AccountMappingStorageService dan Imports → ChartOfAccountService.
        'Setup → App\\Modules\\MasterData\\Services\\AccountMappingStorageService',
        'Setup → App\\Modules\\MasterData\\Services\\ChartOfAccountService',
        'Dashboard → App\\Modules\\Reports\\Services\\CashFlowService',
        'Dashboard → App\\Modules\\Reports\\Services\\FinancialSummaryService',
        'Budget → App\\Modules\\Settings\\Services\\CompanySettingService',
        // Actual anggaran WAJIB lahir dari query yang sama dengan seluruh
        // laporan lain (posted + bukan obsolete). Membangun ulang querynya di
        // dalam modul Budget persis kesalahan yang menghasilkan G4.
        // Preseden arah sebaliknya sudah ada: Reports → BudgetComparisonService.
        'Budget → App\\Modules\\Reports\\Services\\ReportQueryService',
        // Omzet PPh dibaca dari query jurnal yang sama dengan Laba Rugi, dan jurnal pajaknya
        // dibuat lewat pembangun jurnal sistem. Preseden keduanya ada di atas.
        'Tax → App\\Modules\\Reports\\Services\\ReportQueryService',
        // Kalender Pajak memakai angka PPN dari laporan yang sama dengan yang dilihat pengguna.
        'Tax → App\\Modules\\Reports\\Services\\Tax\\VatMonthlyService',
        'Tax → App\\Modules\\Journal\\Services\\SystemJournalBuilder',
        // Pemotongan PPh (add-on Pajak, Fase 3): tarif, akun, dan bukti potongnya hanya diatur di modul Pajak.
        'CashBank → App\\Modules\\Tax\\Services\\WithholdingService',
        'Sales → App\\Modules\\Tax\\Services\\WithholdingService',
        // Rencana impor data, Fase 1: aturan tunggal yang tidak boleh
        // dilanggar adalah importer WAJIB lewat service dokumen yang sudah
        // ada, bukan menulis model langsung -- lihat
        // Finlite_knowladge/plans/data-import/README.md. Coupling ini bukan
        // kebocoran lapis, ia SATU-SATUNYA cara mematuhi aturan itu.
        'Imports → App\\Modules\\MasterData\\Services\\ContactService',
        'Imports → App\\Modules\\MasterData\\Services\\ProductService',
        'Imports → App\\Modules\\MasterData\\Services\\ChartOfAccountService',
        // Committer profil transaksi (Fase 4) memanggil service modul lain untuk
        // benar-benar membuat dokumen — sama seperti coupling MasterData di atas.
        'Imports → App\\Modules\\Journal\\Services\\JournalEntryService',
        'Imports → App\\Modules\\Sales\\Services\\SalesInvoiceService',
        'Imports → App\\Modules\\Purchase\\Services\\VendorBillService',
        // Fase 7 (impor saldo awal & aset tetap awal) — alasan identik: satu-
        // satunya cara mematuhi "importer wajib lewat service dokumen".
        'Imports → App\\Modules\\OpeningBalance\\Services\\OpeningBalanceService',
        'Imports → App\\Modules\\FixedAssets\\Services\\FixedAssetService',
        // Kategori aset tetap disambungkan ke akun COA saat template diterapkan —
        // butuh chart_of_accounts.id, jadi harus setelah COA jadi. Arah yang sama
        // dengan Setup → MasterData\\Services\\* di atas.
        'Setup → App\\Modules\\FixedAssets\\Services\\FixedAssetCategoryAccountLinker',
        // Template COA membawa preset modul untuk jenis usahanya. Preset itu
        // ditulis lewat service Settings yang sama dengan halaman Pengaturan,
        // bukan langsung ke model, supaya aturan konsistensi modul/akuntansinya
        // tidak terlewati. Preseden arahnya sama dengan Sales/Purchase/Journal.
        'Setup → App\\Modules\\Settings\\Services\\CompanySettingService',
        // Impor COA custom di wizard (Step Template COA) membaca berkas
        // CSV/XLSX lewat infrastruktur pembaca spreadsheet & penebak kolom milik
        // modul Imports, bukan menduplikasinya -- hasilnya tetap lewat
        // `apply()` yang sudah ada, jadi tidak menulis model langsung.
        'Setup → App\\Modules\\Imports\\Services\\SpreadsheetReaderFactory',
        'Setup → App\\Modules\\Imports\\Services\\ImportBatchService',
        'Setup → App\\Modules\\Imports\\Services\\ImportTemplateService',
        // Impor Account Mapping (Pengaturan & wizard Step 3) membaca berkas
        // lewat infrastruktur yang sama, preseden identik dengan Setup di atas.
        'MasterData → App\\Modules\\Imports\\Services\\SpreadsheetReaderFactory',
        'MasterData → App\\Modules\\Imports\\Services\\ImportBatchService',
        // Pilihan sheet .xlsx untuk dua impor di atas: aturan "sheet mana" dan
        // pembacaan daftar sheet tinggal di Imports (satu sumber, dipakai juga
        // oleh ImportBatchService), bukan disalin ke Setup/MasterData.
        'Setup → App\\Modules\\Imports\\Services\\ImportSheetResolver',
        'Setup → App\\Modules\\Imports\\Services\\ImportSheetLister',
        'Setup → App\\Modules\\Imports\\Requests\\ListImportSheetsRequest',
        'MasterData → App\\Modules\\Imports\\Services\\ImportSheetResolver',
        'MasterData → App\\Modules\\Imports\\Services\\ImportSheetLister',
        'MasterData → App\\Modules\\Imports\\Requests\\ListImportSheetsRequest',
    ];

    /**
     * Baseline dependensi Shared→Modules yang sudah ada (Shared mereferensi model/service
     * domain). Format: "{path relatif dari app/Shared/} → {FQCN}". Lihat 00-conventions §4.
     *
     * @var list<string>
     */
    private const KNOWN_SHARED_COUPLING = [
        'DocumentNumbering/DocumentNumberService.php → App\\Modules\\Accounting\\Services\\FiscalYearService',
        'SourceDocument/SourceDocumentPickerService.php → App\\Modules\\Purchase\\Models\\GoodsReceipt',
        'SourceDocument/SourceDocumentPickerService.php → App\\Modules\\Purchase\\Models\\PurchaseOrder',
        'SourceDocument/SourceDocumentPickerService.php → App\\Modules\\Purchase\\Models\\PurchaseRequest',
        'SourceDocument/SourceDocumentPickerService.php → App\\Modules\\Sales\\Models\\DeliveryOrder',
        'SourceDocument/SourceDocumentPickerService.php → App\\Modules\\Sales\\Models\\ProformaInvoice',
        'SourceDocument/SourceDocumentPickerService.php → App\\Modules\\Sales\\Models\\SalesOrder',
        'SourceDocument/SourceDocumentPickerService.php → App\\Modules\\Sales\\Models\\SalesQuotation',
        'TransactionLifecycle/PaymentTermDueDateService.php → App\\Modules\\MasterData\\Models\\Contact',
        'TransactionLifecycle/PaymentTermDueDateService.php → App\\Modules\\MasterData\\Models\\PaymentTerm',
        'TransactionLifecycle/PaymentTermDueDateService.php → App\\Modules\\Settings\\Services\\CompanySettingService',
        'TransactionLifecycle/TransactionDateGuardService.php → App\\Modules\\Accounting\\Services\\AnnualClosingGateService',
        'TransactionLifecycle/TransactionDateGuardService.php → App\\Modules\\Accounting\\Services\\FiscalYearService',
        'TransactionLifecycle/TransactionDateGuardService.php → App\\Modules\\Accounting\\Services\\PeriodLockService',
        'TransactionLifecycle/TransactionDateGuardService.php → App\\Modules\\Settings\\Services\\CompanySettingService',
        'TransactionLifecycle/TransactionPolicyService.php → App\\Modules\\Settings\\Services\\CompanySettingService',
        'TransactionLifecycle/TransactionVoidEffectService.php → App\\Modules\\Inventory\\Models\\StockMovement',
        'TransactionLifecycle/TransactionVoidEffectService.php → App\\Modules\\Inventory\\Services\\StockMovementService',
        'TransactionLifecycle/TransactionVoidEffectService.php → App\\Modules\\Journal\\Models\\JournalEntry',
        'Validation/BusinessReferenceValidator.php → App\\Modules\\MasterData\\Models\\AccountMapping',
        'Validation/BusinessReferenceValidator.php → App\\Modules\\MasterData\\Models\\ChartOfAccount',
        'Validation/BusinessReferenceValidator.php → App\\Modules\\MasterData\\Models\\Contact',
        'Validation/BusinessReferenceValidator.php → App\\Modules\\MasterData\\Models\\Department',
        'Validation/BusinessReferenceValidator.php → App\\Modules\\MasterData\\Models\\PaymentTerm',
        'Validation/BusinessReferenceValidator.php → App\\Modules\\MasterData\\Models\\Product',
        'Validation/BusinessReferenceValidator.php → App\\Modules\\MasterData\\Models\\Project',
        'Validation/BusinessReferenceValidator.php → App\\Modules\\MasterData\\Models\\Unit',
        'Validation/BusinessReferenceValidator.php → App\\Modules\\MasterData\\Models\\Warehouse',
        'Reports/HasReportVisibility.php → App\\Modules\\Reports\\Services\\ReportVisibilityService',
        // Rule validasi "akun induk tidak boleh dipakai transaksi" -- perlu cek
        // relasi children() langsung pada model, sama seperti BusinessReferenceValidator
        // di atas.
        'Rules/PostableAccount.php → App\\Modules\\MasterData\\Models\\ChartOfAccount',
    ];

    public function test_no_legacy_namespaces_remain_in_app(): void
    {
        $offenders = [];

        foreach ($this->phpFiles(app_path()) as $file) {
            $contents = $file->getContents();

            foreach (self::LEGACY_NAMESPACES as $legacy) {
                // Cocokkan token FQCN (boleh diawali backslash), bukan substring nama lain.
                $pattern = '/(?<![A-Za-z0-9_])\\\\?'.preg_quote($legacy, '/').'[A-Za-z0-9_]/';
                if (preg_match($pattern, $contents) === 1) {
                    $offenders[] = $this->relative($file).' → '.$legacy;
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "Namespace lama masih ditemukan (harus dimigrasi ke App\\Shared / App\\Modules):\n".implode("\n", $offenders)
        );
    }

    public function test_modules_do_not_import_other_modules_internal_layers(): void
    {
        $offenders = [];

        foreach ($this->phpFiles(app_path('Modules')) as $file) {
            $contents = $file->getContents();
            $selfModule = $this->moduleOf($this->classNamespace($contents));
            if ($selfModule === null) {
                continue;
            }

            foreach ($this->imports($contents) as $import) {
                if (! str_starts_with($import, 'App\\Modules\\')) {
                    continue;
                }
                $targetModule = $this->moduleOf($import);
                if ($targetModule === null || $targetModule === $selfModule) {
                    continue;
                }
                // Model & Support (value object) lintas-modul diizinkan (dijembatani relasi/DTO).
                if (in_array($this->layerOf($import), ['Models', 'Support'], true)) {
                    continue;
                }
                $pair = "{$selfModule} → {$import}";
                if (in_array($pair, self::KNOWN_MODULE_COUPLING, true)) {
                    continue;
                }
                $offenders[] = $this->relative($file).' :: '.$pair;
            }
        }

        // Test ini bersifat regresi: hanya gagal untuk coupling BARU di luar baseline
        // known-coupling (didokumentasikan). Coupling nyata yang belum dilepas dicatat
        // di KNOWN_MODULE_COUPLING, bukan dipaksa refactor di Fase 8 (lihat plan §E).
        $this->assertSame(
            [],
            $offenders,
            "Coupling lintas-modul BARU (di luar baseline known-coupling):\n".implode("\n", $offenders)
        );
    }

    public function test_shared_does_not_depend_on_modules(): void
    {
        // Pengecualian terdokumentasi (00-conventions §4 + Fase 7):
        $allowedFiles = [
            // Checkers mengimplementasi contract bersama & mereferensi model domain.
            'Shared/TransactionLifecycle/Checkers',
            // SharedServiceProvider mendaftarkan morphMap seluruh model (butuh import model modul).
            'Shared/Providers/SharedServiceProvider.php',
        ];

        $offenders = [];

        foreach ($this->phpFiles(app_path('Shared')) as $file) {
            $rel = $this->relative($file);
            foreach ($allowedFiles as $allow) {
                if (str_contains($rel, $allow)) {
                    continue 2;
                }
            }

            $selfFile = str_replace('app/Shared/', '', $rel);
            foreach ($this->imports($file->getContents()) as $import) {
                if (! str_starts_with($import, 'App\\Modules\\')) {
                    continue;
                }
                if (in_array("{$selfFile} → {$import}", self::KNOWN_SHARED_COUPLING, true)) {
                    continue;
                }
                $offenders[] = $rel.' → '.$import;
            }
        }

        // Regresi: hanya gagal untuk dependensi Shared→Modules BARU. Coupling nyata yang
        // sudah ada (mis. BusinessReferenceValidator/TransactionLifecycle mereferensi model
        // domain) dicatat di KNOWN_SHARED_COUPLING (plan §E — jangan paksa refactor besar).
        $this->assertSame(
            [],
            $offenders,
            "Dependensi Shared→Modules BARU (di luar baseline known-coupling):\n".implode("\n", $offenders)
        );
    }

    /** @return iterable<SplFileInfo> */
    private function phpFiles(string $dir): iterable
    {
        if (! is_dir($dir)) {
            return [];
        }

        return (new Finder)->files()->in($dir)->name('*.php');
    }

    private function relative(SplFileInfo $file): string
    {
        // Separator dinormalkan ke '/' lebih dulu. Di Windows getPathname()
        // memakai '\', sehingga str_replace(base_path().'/') tidak pernah cocok
        // dan metode ini mengembalikan path absolut utuh — akibatnya daftar
        // pengecualian di test (yang ditulis dengan '/') tidak pernah cocok dan
        // file yang sudah sah terdaftar tetap dilaporkan sebagai pelanggaran.
        // Di Linux/CI gejala ini tidak pernah muncul.
        $path = str_replace('\\', '/', $file->getPathname());
        $base = str_replace('\\', '/', base_path()).'/';

        return str_replace($base, '', $path);
    }

    /** @return list<string> */
    private function imports(string $contents): array
    {
        preg_match_all('/^use\s+([A-Za-z0-9_\\\\]+)(?:\s+as\s+\w+)?;/m', $contents, $m);

        return $m[1] ?? [];
    }

    private function classNamespace(string $contents): ?string
    {
        return preg_match('/^namespace\s+([A-Za-z0-9_\\\\]+);/m', $contents, $m) === 1 ? $m[1] : null;
    }

    private function classFqcn(string $contents): ?string
    {
        $ns = $this->classNamespace($contents);
        if ($ns === null || preg_match('/^(?:final\s+|abstract\s+)?class\s+(\w+)/m', $contents, $m) !== 1) {
            return null;
        }

        return $ns.'\\'.$m[1];
    }

    /** Nama modul dari FQCN App\Modules\{X}\... */
    private function moduleOf(?string $fqcn): ?string
    {
        if ($fqcn !== null && preg_match('/^App\\\\Modules\\\\([A-Za-z0-9_]+)\\\\/', $fqcn, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /** Layer (Services|Controllers|Requests|Models|Support) dari FQCN modul. */
    private function layerOf(string $fqcn): ?string
    {
        return preg_match('/^App\\\\Modules\\\\[A-Za-z0-9_]+\\\\([A-Za-z0-9_]+)/', $fqcn, $m) === 1 ? $m[1] : null;
    }
}
