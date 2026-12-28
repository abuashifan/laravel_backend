<?php

namespace Tests\TenantPgsql;

use App\Modules\Journal\Models\JournalEntry;
use App\Shared\TransactionLifecycle\DocumentLock;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * Permintaan kedua harus benar-benar menunggu, lalu melihat status yang baru.
 * SQLite tidak punya kunci baris, jadi hanya bisa dibuktikan di Postgres.
 */
class DocumentLockConcurrencyTest extends PostgresTenantTestCase
{
    public function test_second_request_waits_and_reads_the_status_left_by_the_first(): void
    {
        $storage = $this->storage();
        $schema = $this->uniqueSchema('doclock');
        $storage->create($schema, $schema);
        $storage->connect($schema, $schema);
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => 'database/migrations/tenant', '--force' => true]), Artisan::output());
        $journal = JournalEntry::query()->create(['journal_number' => 'JE-1', 'journal_date' => '2026-12-28', 'status' => 'draft', 'revision_no' => 1]);

        // Pekerja membaca jurnal saat masih draft, baru kemudian meminta kuncinya.
        $worker = new Process([PHP_BINARY, '-r', <<<'CODE'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.connections.tenant' => [
    'driver' => 'pgsql', 'url' => getenv('TENANT_TEST_PGSQL_URL'),
    'search_path' => $argv[1], 'charset' => 'utf8', 'prefix' => '',
]]);
Illuminate\Support\Facades\DB::connection('tenant')->statement("SET application_name = 'document_lock_worker'");
$journal = App\Modules\Journal\Models\JournalEntry::query()->findOrFail((int) $argv[2]);
$before = $journal->status;
App\Shared\TransactionLifecycle\DocumentLock::run($journal, function () use ($journal, $before): void {
    echo $before.'>'.$journal->status;
});
CODE
            , $schema, (string) $journal->id], base_path(), ['TENANT_TEST_PGSQL_URL' => env('TENANT_TEST_PGSQL_URL')]);

        try {
            DocumentLock::run($journal, function () use ($journal, $worker): void {
                $worker->start();
                $deadline = microtime(true) + 12;
                do {
                    usleep(30_000);
                    $waiting = DB::connection($this->connection)->table('pg_stat_activity')
                        ->where('application_name', 'document_lock_worker')
                        ->where('wait_event_type', 'Lock')->exists();
                } while (! $waiting && $worker->isRunning() && microtime(true) < $deadline);
                $this->assertTrue($waiting, $worker->getErrorOutput().$worker->getOutput());
                $journal->update(['status' => 'posted']);
            });

            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
            $this->assertSame('draft>posted', $worker->getOutput());
        } finally {
            $worker->stop();
            DB::disconnect('tenant');
        }
    }
}
