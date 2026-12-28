<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Services\InventoryValuationService;
use App\Modules\Inventory\Services\StockBalanceRebuildService;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\Journal\Models\JournalEntryLine;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Models\Unit;
use App\Modules\MasterData\Models\Warehouse;
use App\Shared\AccountMapping\AccountMappingKey;
use Tests\TenantTestCase;

class StockMovementVoidTest extends TenantTestCase
{
    protected Unit $unit;

    protected Warehouse $warehouse;

    protected Product $product;

    protected int $inventoryAccountId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->inventoryAccountId = $this->seedInventoryMappings();
        $this->unit = Unit::query()->create([
            'code' => 'PCS',
            'name' => 'Pieces',
            'precision' => 0,
            'is_active' => true,
        ]);
        $this->warehouse = Warehouse::factory()->create([
            'code' => 'WH1',
            'name' => 'Main',
            'is_default' => true,
        ]);
        $this->product = Product::factory()->stockItem()->create([
            'product_code' => 'SKU-H5',
            'product_name' => 'H5 Stock Item',
            'unit_id' => $this->unit->id,
        ]);
    }

    public function test_creates_a_posted_journal_entry_when_stock_movement_is_posted(): void
    {
        $movement = $this->createDraftAdjustmentInMovement();

        $this->patchJson('/api/inventory/stock-movements/'.$movement->id.'/post', [], $this->headers)
            ->assertSuccessful();

        $movement->refresh();
        $journal = JournalEntry::query()
            ->where('source_type', 'stock_movement')
            ->where('source_id', $movement->id)
            ->firstOrFail();

        $this->assertSame((int) $journal->id, (int) $movement->journal_entry_id);
        $this->assertSame('posted', (string) $journal->status);
        $this->assertTrue((bool) $journal->is_system_generated);
        $this->assertJournalBalances($journal);
        $this->assertBalanceQuantity(10.0);
    }

    public function test_voids_the_original_journal_entry_when_stock_movement_is_voided(): void
    {
        $movement = $this->postAdjustmentInMovement();
        $originalJournalId = (int) $movement->journal_entry_id;

        $this->patchJson('/api/inventory/stock-movements/'.$movement->id.'/void', [
            'reason' => 'Test void H5',
        ], $this->headers)->assertSuccessful();

        $originalJournal = JournalEntry::query()->findOrFail($originalJournalId);
        $this->assertSame('void', (string) $originalJournal->status);

        $this->assertDatabaseHas('stock_movements', [
            'source_type' => 'reversal',
            'source_id' => $movement->id,
            'reversal_of_id' => $movement->id,
        ], 'tenant');
    }

    public function test_nets_off_gl_correctly_after_voiding_no_double_posted_journal(): void
    {
        $debitBeforePost = $this->postedDebitForInventoryAccount();
        $movement = $this->postAdjustmentInMovement();
        $debitAfterPost = $this->postedDebitForInventoryAccount();

        $this->assertSame($debitBeforePost + 1000.0, $debitAfterPost);

        $this->patchJson('/api/inventory/stock-movements/'.$movement->id.'/void', [
            'reason' => 'Test void H5',
        ], $this->headers)->assertSuccessful();

        $debitAfterVoid = $this->postedDebitForInventoryAccount();
        $this->assertSame($debitBeforePost, $debitAfterVoid);

        $this->assertSame(0, JournalEntry::query()
            ->where('source_type', 'stock_movement')
            ->where('source_id', $movement->id)
            ->where('status', 'posted')
            ->count());
    }

    public function test_void_leaves_no_posted_journal_and_valuation_follows_the_ledger(): void
    {
        $kept = $this->postAdjustmentInMovement();
        $voided = $this->postAdjustmentInMovement();
        $this->patchJson('/api/inventory/stock-movements/'.$voided->id.'/void', ['reason' => 'Salah input'], $this->headers)->assertSuccessful();

        $voided->refresh();
        $reversal = StockMovement::query()->findOrFail((int) $voided->reversed_by_id);
        $this->assertSame('void', (string) JournalEntry::query()->findOrFail((int) $reversal->journal_entry_id)->status);
        $this->assertLedgerAndValuationAgree(1000.0);
        $this->assertSame('posted', (string) JournalEntry::query()->findOrFail((int) $kept->refresh()->journal_entry_id)->status);

        // Hitung ulang saldo stok dari mutasi tidak boleh mengubah hasilnya.
        app(StockBalanceRebuildService::class)->rebuildProductWarehouse((int) $this->product->id, (int) $this->warehouse->id);
        $this->assertBalanceQuantity(10.0);
    }

    public function test_migration_voids_reversal_journals_left_posted_by_earlier_versions(): void
    {
        $this->postAdjustmentInMovement();
        $voided = $this->postAdjustmentInMovement();
        $this->patchJson('/api/inventory/stock-movements/'.$voided->id.'/void', ['reason' => 'Salah input'], $this->headers)->assertSuccessful();
        $reversal = StockMovement::query()->findOrFail((int) $voided->refresh()->reversed_by_id);
        JournalEntry::query()->whereKey((int) $reversal->journal_entry_id)->update(['status' => 'posted']);

        $migration = require database_path('migrations/tenant/2026_12_28_000001_void_reversal_journals_of_voided_stock_movements.php');
        $default = config('database.default');
        config(['database.default' => 'tenant']);
        try {
            $migration->up();
            $migration->up();
        } finally {
            config(['database.default' => $default]);
        }

        $this->assertLedgerAndValuationAgree(1000.0);
    }

    public function test_migration_corrects_a_balance_that_lost_a_movement_and_leaves_correct_ones_alone(): void
    {
        $this->postAdjustmentInMovement();
        $voided = $this->postAdjustmentInMovement();
        $this->patchJson('/api/inventory/stock-movements/'.$voided->id.'/void', ['reason' => 'Salah input'], $this->headers)->assertSuccessful();
        $before = StockBalance::query()->firstOrFail()->getAttributes();

        $this->runTenantMigration('2026_12_28_000002_correct_stock_balances_that_differ_from_movements.php');
        $this->assertSame($before, StockBalance::query()->firstOrFail()->getAttributes());

        // Saldo tertimpa: hanya memuat 4 dari 10 unit.
        StockBalance::query()->update(['quantity_on_hand' => 4, 'quantity_available' => 4, 'total_value' => 400]);
        $this->runTenantMigration('2026_12_28_000002_correct_stock_balances_that_differ_from_movements.php');

        $this->assertBalanceQuantity(10.0);
        $this->assertLedgerAndValuationAgree(1000.0);
        $this->assertEquals(100.0, (float) StockBalance::query()->firstOrFail()->average_cost);
    }

    private function runTenantMigration(string $file): void
    {
        $migration = require database_path('migrations/tenant/'.$file);
        $default = config('database.default');
        config(['database.default' => 'tenant']);
        try {
            $migration->up();
        } finally {
            config(['database.default' => $default]);
        }
    }

    public function test_voids_a_draft_movement_without_creating_reversal_journal(): void
    {
        $movement = $this->createDraftAdjustmentInMovement();

        $this->patchJson('/api/inventory/stock-movements/'.$movement->id.'/void', [
            'reason' => 'Void draft H5',
        ], $this->headers)->assertSuccessful();

        $movement->refresh();
        $this->assertSame('void', (string) $movement->status);
        $this->assertSame(0, JournalEntry::query()
            ->where('source_type', 'stock_movement')
            ->where('source_id', $movement->id)
            ->count());
        $this->assertSame(0, StockMovement::query()
            ->where('reversal_of_id', $movement->id)
            ->count());
    }

    public function test_blocks_voiding_an_already_voided_movement(): void
    {
        $movement = $this->postAdjustmentInMovement();

        $this->patchJson('/api/inventory/stock-movements/'.$movement->id.'/void', [
            'reason' => 'First void H5',
        ], $this->headers)->assertSuccessful();

        $this->patchJson('/api/inventory/stock-movements/'.$movement->id.'/void', [
            'reason' => 'Second void H5',
        ], $this->headers)->assertStatus(422);
    }

    private function createDraftAdjustmentInMovement(): StockMovement
    {
        $response = $this->postJson('/api/inventory/stock-movements', [
            'movement_date' => '2026-01-10',
            'movement_type' => 'adjustment_in',
            'description' => 'H5 adjustment in',
            'lines' => [
                [
                    'product_id' => $this->product->id,
                    'warehouse_id' => $this->warehouse->id,
                    'unit_id' => $this->unit->id,
                    'quantity' => 10,
                    'unit_cost' => 100,
                ],
            ],
        ], $this->headers)->assertCreated();

        return StockMovement::query()->findOrFail((int) $response->json('data.id'));
    }

    private function postAdjustmentInMovement(): StockMovement
    {
        $movement = $this->createDraftAdjustmentInMovement();

        $this->patchJson('/api/inventory/stock-movements/'.$movement->id.'/post', [], $this->headers)
            ->assertSuccessful();

        return $movement->refresh();
    }

    private function assertLedgerAndValuationAgree(float $expected): void
    {
        $posted = JournalEntryLine::query()
            ->where('account_id', $this->inventoryAccountId)
            ->whereHas('journalEntry', fn ($query) => $query->where('status', 'posted')->where('is_obsolete', false));
        $this->assertSame($expected, round((float) (clone $posted)->sum('debit') - (float) (clone $posted)->sum('credit'), 2));

        $valuation = app(InventoryValuationService::class)->valuationAsOf('2026-01-31');
        $this->assertSame($expected, round((float) collect($valuation['rows'])->sum('total_value'), 2));
    }

    private function postedDebitForInventoryAccount(): float
    {
        return (float) JournalEntryLine::query()
            ->where('account_id', $this->inventoryAccountId)
            ->whereHas('journalEntry', fn ($query) => $query
                ->where('status', 'posted')
                ->where('is_obsolete', false))
            ->sum('debit');
    }

    private function assertBalanceQuantity(float $expected): void
    {
        $balance = StockBalance::query()
            ->where('product_id', $this->product->id)
            ->where('warehouse_id', $this->warehouse->id)
            ->firstOrFail();

        $this->assertSame($expected, (float) $balance->quantity_on_hand);
    }

    private function assertJournalBalances(JournalEntry $journal): void
    {
        $journal->loadMissing('lines');

        $this->assertSame(
            round((float) $journal->lines->sum('debit'), 2),
            round((float) $journal->lines->sum('credit'), 2),
        );
    }

    private function seedInventoryMappings(): int
    {
        $inventory = ChartOfAccount::factory()->asset()->create([
            'account_code' => '1400',
            'account_name' => 'Inventory',
        ]);
        $cogs = ChartOfAccount::factory()->expense()->create([
            'account_code' => '5100',
            'account_name' => 'COGS',
        ]);
        $equity = ChartOfAccount::factory()->equity()->create([
            'account_code' => '3000',
            'account_name' => 'Equity',
        ]);
        $gain = ChartOfAccount::factory()->revenue()->create([
            'account_code' => '4100',
            'account_name' => 'Adjustment Gain',
        ]);
        $loss = ChartOfAccount::factory()->expense()->create([
            'account_code' => '5200',
            'account_name' => 'Adjustment Loss',
        ]);

        AccountMapping::factory()->create(['mapping_key' => AccountMappingKey::INVENTORY_ASSET, 'module' => 'inventory', 'account_id' => $inventory->id]);
        AccountMapping::factory()->create(['mapping_key' => AccountMappingKey::INVENTORY_COGS, 'module' => 'inventory', 'account_id' => $cogs->id]);
        AccountMapping::factory()->create(['mapping_key' => AccountMappingKey::OPENING_BALANCE_EQUITY, 'module' => 'opening_balance', 'account_id' => $equity->id]);
        AccountMapping::factory()->create(['mapping_key' => AccountMappingKey::INVENTORY_ADJUSTMENT_GAIN, 'module' => 'inventory', 'account_id' => $gain->id]);
        AccountMapping::factory()->create(['mapping_key' => AccountMappingKey::INVENTORY_ADJUSTMENT_LOSS, 'module' => 'inventory', 'account_id' => $loss->id]);

        return (int) $inventory->id;
    }
}
