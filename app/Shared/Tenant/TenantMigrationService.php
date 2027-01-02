<?php

namespace App\Shared\Tenant;

use App\Shared\Models\Company;
use App\Shared\Models\TenantDatabase;
use App\Shared\Tenant\Storage\TenantStorageManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Throwable;

class TenantMigrationService
{
    public function __construct(
        private readonly TenantConnectionManager $connectionManager,
        private readonly TenantStorageManager $storages,
    ) {}

    /**
     * @return array{
     *   success: bool,
     *   reason?: string,
     *   company?: Company,
     *   tenant_database?: TenantDatabase,
     *   exit_code?: int,
     *   output?: string,
     * }
     */
    public function migrateCompany(int $companyId): array
    {
        $company = Company::query()->find($companyId);
        if (! $company) {
            return ['success' => false, 'reason' => 'Company tidak ditemukan.'];
        }

        if (isset($company->status) && ! in_array($company->status, ['active', 'trial'], true)) {
            return ['success' => false, 'reason' => 'Company tidak aktif.'];
        }

        $tenantDatabase = TenantDatabase::query()->where('company_id', $company->id)->first();
        if (! $tenantDatabase) {
            return ['success' => false, 'reason' => 'Tenant database tidak ditemukan.'];
        }

        if (isset($tenantDatabase->status) && $tenantDatabase->status !== 'active') {
            return ['success' => false, 'reason' => 'Tenant database belum aktif.'];
        }

        return $this->migrateTenantDatabase($company, $tenantDatabase);
    }

    /**
     * @return array{
     *   total: int,
     *   success: int,
     *   failed: int,
     *   results: array<int, array{
     *     company_id: int,
     *     database_name: string,
     *     success: bool,
     *     reason?: string
     *   }>
     * }
     */
    public function migrateAllActive(): array
    {
        // Semua produk ikut: tenant POS dimigrasikan bersama tenant akuntansi,
        // masing-masing dengan folder migrasinya sendiri.
        $tenantDatabases = TenantDatabase::allProducts()
            ->where('status', 'active')
            ->get();

        $results = [];
        $successCount = 0;
        $failedCount = 0;

        foreach ($tenantDatabases as $tenantDatabase) {
            // Perusahaan terhapus masih bisa dipulihkan, jadi datanya ikut diperbarui sampai dibuang permanen.
            $company = Company::withTrashed()->find($tenantDatabase->company_id);
            $databaseName = (string) $tenantDatabase->database_name;

            if (! $company) {
                $failedCount++;
                $results[] = [
                    'company_id' => (int) $tenantDatabase->company_id,
                    'database_name' => $databaseName,
                    'success' => false,
                    'reason' => 'Company tidak ditemukan.',
                ];

                continue;
            }

            if (isset($company->status) && ! in_array($company->status, ['active', 'trial'], true)) {
                $failedCount++;
                $results[] = [
                    'company_id' => (int) $company->id,
                    'database_name' => $databaseName,
                    'success' => false,
                    'reason' => 'Company tidak aktif.',
                ];

                continue;
            }

            if (isset($tenantDatabase->status) && $tenantDatabase->status !== 'active') {
                $failedCount++;
                $results[] = [
                    'company_id' => (int) $company->id,
                    'database_name' => $databaseName,
                    'success' => false,
                    'reason' => 'Tenant database belum aktif.',
                ];

                continue;
            }

            $result = $this->migrateTenantDatabase($company, $tenantDatabase);

            if ($result['success']) {
                $successCount++;
                $results[] = [
                    'company_id' => (int) $company->id,
                    'database_name' => $databaseName,
                    'success' => true,
                ];
            } else {
                $failedCount++;
                $results[] = [
                    'company_id' => (int) $company->id,
                    'database_name' => $databaseName,
                    'success' => false,
                    'reason' => $result['reason'] ?? 'Unknown error',
                ];
            }
        }

        return [
            'total' => $tenantDatabases->count(),
            'success' => $successCount,
            'failed' => $failedCount,
            'results' => $results,
        ];
    }

    /** Folder migrasi untuk produk sebuah tenant, relatif ke base_path. */
    public static function migrationPathFor(string $product): string
    {
        return (string) config(
            'tenant.products.'.$product.'.migration_path',
            'database/migrations/tenant',
        );
    }

    /**
     * @return array{
     *   success: bool,
     *   reason?: string,
     *   company: Company,
     *   tenant_database: TenantDatabase,
     *   exit_code?: int,
     *   output?: string
     * }
     */
    public function migrateTenantDatabase(Company $company, TenantDatabase $tenantDatabase): array
    {
        $product = (string) ($tenantDatabase->product ?: TenantDatabase::PRODUCT_ACCOUNTING);
        $relativePath = self::migrationPathFor($product);
        $connection = TenantConnectionManager::connectionFor($product);

        $databaseName = (string) ($tenantDatabase->database_name ?? '');
        if (trim($databaseName) === '') {
            return [
                'success' => false,
                'reason' => 'database_name tidak boleh kosong.',
                'company' => $company,
                'tenant_database' => $tenantDatabase,
            ];
        }

        $migrationPath = base_path($relativePath);
        if (! File::isDirectory($migrationPath)) {
            return [
                'success' => false,
                'reason' => "Migration path {$relativePath} tidak ditemukan.",
                'company' => $company,
                'tenant_database' => $tenantDatabase,
            ];
        }

        // Keberadaan wadah tenant ditanyakan ke penyimpanannya sendiri: berkas di
        // disk untuk SQLite, schema untuk Postgres. Pemeriksaan `is_writable()`
        // yang dulu ada di sini dibuang — hanya bermakna untuk berkas, dan untuk
        // SQLite pun sudah tercakup saat koneksi dibuka di bawah.
        $storage = $this->storages->for($tenantDatabase);

        if (! $storage->exists($databaseName, (string) $tenantDatabase->database_path)) {
            return [
                'success' => false,
                'reason' => $storage->driver() === 'sqlite'
                    ? 'File SQLite tenant tidak ditemukan.'
                    : 'Schema Postgres tenant tidak ditemukan.',
                'company' => $company,
                'tenant_database' => $tenantDatabase,
            ];
        }

        try {
            $this->connectionManager->connect($tenantDatabase, $connection);

            $exitCode = Artisan::call('migrate', [
                '--database' => $connection,
                '--path' => $relativePath,
                '--force' => true,
            ]);

            $output = Artisan::output();

            if ($exitCode !== 0) {
                return [
                    'success' => false,
                    'reason' => 'Migration gagal (non-zero exit code).',
                    'company' => $company,
                    'tenant_database' => $tenantDatabase,
                    'exit_code' => $exitCode,
                    'output' => $output,
                ];
            }

            return [
                'success' => true,
                'company' => $company,
                'tenant_database' => $tenantDatabase,
                'exit_code' => $exitCode,
                'output' => $output,
            ];
        } catch (Throwable $e) {
            return [
                'success' => false,
                'reason' => $e->getMessage(),
                'company' => $company,
                'tenant_database' => $tenantDatabase,
            ];
        } finally {
            try {
                $this->connectionManager->disconnect($connection);
            } catch (Throwable $e) {
                // ignore disconnect errors
            }
        }
    }
}
