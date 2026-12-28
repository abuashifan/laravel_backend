<?php

namespace Tests\TenantPgsql;

use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockMovementLine;
use App\Modules\Inventory\Services\StockBalanceService;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Models\Unit;
use App\Modules\MasterData\Models\Warehouse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * Dua dokumen barang yang sama diposting bersamaan. SQLite tidak punya kunci baris,
 * jadi hanya Postgres sungguhan yang bisa membuktikan saldonya tidak saling menimpa.
 */
class StockBalanceConcurrencyTest extends PostgresTenantTestCase
{
    public function test_two_movements_posted_at_the_same_time_are_both_applied_to_the_balance(): void
    {
        $storage = $this->storage();
        $schema = $this->uniqueSchema('stocklock');
        $storage->create($schema, $schema);
        $storage->connect($schema, $schema);
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => 'database/migrations/tenant', '--force' => true]), Artisan::output());

        $unit = Unit::query()->create(['code' => 'PCS', 'name' => 'Pieces', 'precision' => 0, 'is_active' => true]);
        $warehouse = Warehouse::query()->create(['code' => 'WH-A', 'name' => 'Gudang A', 'is_active' => true]);
        $product = Product::query()->create(['product_code' => 'PRD-A', 'product_name' => 'Alpha', 'product_type' => 'inventory', 'unit_id' => $unit->id, 'is_stock_item' => true, 'is_active' => true]);
        app(StockBalanceService::class)->applyMovementLine($this->line($product->id, $warehouse->id, 'in', 100));
        $in = $this->line($product->id, $warehouse->id, 'in', 6);
        $out = $this->line($product->id, $warehouse->id, 'out', 4);

        $worker = new Process([PHP_BINARY, '-r', <<<'CODE'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.connections.tenant' => [
    'driver' => 'pgsql', 'url' => getenv('TENANT_TEST_PGSQL_URL'),
    'search_path' => $argv[1], 'charset' => 'utf8', 'prefix' => '',
]]);
$db = Illuminate\Support\Facades\DB::connection('tenant');
$db->statement("SET application_name = 'stock_balance_worker'");
$db->transaction(fn () => $app->make(App\Modules\Inventory\Services\StockBalanceService::class)
    ->applyMovementLine(App\Modules\Inventory\Models\StockMovementLine::query()->findOrFail((int) $argv[2])));
CODE
            , $schema, (string) $out->id], base_path(), ['TENANT_TEST_PGSQL_URL' => env('TENANT_TEST_PGSQL_URL')]);

        $db = DB::connection('tenant');
        $db->beginTransaction();
        try {
            app(StockBalanceService::class)->applyMovementLine($in);
            $worker->start();
            $deadline = microtime(true) + 12;
            do {
                $waiting = DB::connection($this->connection)->table('pg_stat_activity')
                    ->where('application_name', 'stock_balance_worker')
                    ->where('wait_event_type', 'Lock')->exists();
                if (! $waiting) {
                    usleep(30_000);
                }
            } while (! $waiting && $worker->isRunning() && microtime(true) < $deadline);
            $this->assertTrue($waiting, $worker->getErrorOutput().$worker->getOutput());
            $db->commit();
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());

            $balance = StockBalance::query()->firstOrFail();
            $this->assertEquals(102.0, (float) $balance->quantity_on_hand);
            $this->assertEquals(102000.0, (float) $balance->total_value);
        } finally {
            if ($db->transactionLevel()) {
                $db->rollBack();
            }
            $worker->stop();
            DB::disconnect('tenant');
        }
    }

    private function line(int $productId, int $warehouseId, string $direction, float $quantity): StockMovementLine
    {
        $movement = StockMovement::query()->create([
            'movement_number' => 'SM-'.uniqid(), 'movement_date' => '2026-12-28', 'movement_type' => 'adjustment_'.$direction,
            'direction' => $direction, 'status' => 'draft', 'warehouse_id' => $warehouseId,
        ]);

        return StockMovementLine::query()->create([
            'stock_movement_id' => $movement->id, 'movement_type' => 'adjustment_'.$direction, 'direction' => $direction,
            'product_id' => $productId, 'warehouse_id' => $warehouseId, 'quantity' => $quantity, 'unit_cost' => 1000, 'total_cost' => $quantity * 1000,
        ]);
    }
}
