<?php

namespace Tests\Feature\FixedAssets;

use App\Modules\FixedAssets\Models\FixedAsset;
use App\Modules\FixedAssets\Models\FixedAssetCategory;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\Department;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Purchase\PurchaseTestCase;

/**
 * Pembelian aset lewat Faktur Pembelian: tautan ke kartu aset dan tempatnya di arus kas.
 */
class AssetFromPurchaseTest extends PurchaseTestCase
{
    private array $ctx;

    private array $accounts;

    private int $category;

    private int $clearing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ctx = $this->setUpTenant();
        $this->accounts = $this->seedPurchaseMappings();
        $this->clearing = $this->createAccount('asset', '1590');
        AccountMapping::query()->create(['mapping_key' => 'fixed_assets.clearing', 'module' => 'fixed_assets', 'account_id' => $this->clearing, 'is_required' => true, 'is_active' => true]);
        $category = FixedAssetCategory::query()->where('code', 'VEHICLE')->firstOrFail();
        $category->update([
            'asset_account_id' => $this->createAccount('asset', '1520'),
            'accumulated_depreciation_account_id' => $this->createAccount('asset', '1521'),
            'depreciation_expense_account_id' => $this->createAccount('expense', '6131'),
            'clearing_account_id' => $this->clearing,
            'disposal_gain_account_id' => $this->createAccount('revenue', '7110'),
            'disposal_loss_account_id' => $this->createAccount('expense', '8110'),
        ]);
        $this->category = (int) $category->id;
    }

    public function test_purchased_asset_is_linked_to_its_bill_line_and_cannot_be_capitalized_twice(): void
    {
        $bill = $this->assetBill(1000);
        $line = $bill['lines'][0]['id'];
        $this->assertSame([], $this->pending());

        $this->postDoc('bills', $bill['id']);
        $pending = $this->pending();
        $this->assertSame([$line, 1000, 1000], [$pending[0]['line_id'], (int) $pending[0]['remaining_amount'], (int) $pending[0]['available_amount']]);
        $this->assertSame('VEHICLE', $pending[0]['category']['code']);

        // Kartu tidak boleh melebihi nilai barisnya, termasuk bila digabung dengan kartu draf lain.
        $this->postJson('/api/fixed-assets', $this->card(['source_line_id' => $line, 'acquisition_cost' => 1001]), $this->ctx['headers'])->assertStatus(422)->assertJsonPath('code', 'ASSET_COST_EXCEEDS_SOURCE_LINE');
        $asset = $this->postJson('/api/fixed-assets', $this->card(['source_line_id' => $line]), $this->ctx['headers'])->assertCreated()->json('data');
        $this->assertSame(['vendor_bill', $bill['id']], [$asset['source_type'], $asset['source_id']]);
        $this->postJson('/api/fixed-assets', $this->card(['source_line_id' => $line, 'acquisition_cost' => 1]), $this->ctx['headers'])->assertStatus(422);
        $this->assertSame([0, $asset['id']], [(int) $this->pending()[0]['available_amount'], $this->pending()[0]['draft_assets'][0]['id']]);

        // Ubah kartu tidak memutus tautannya.
        $this->patchJson('/api/fixed-assets/'.$asset['id'], $this->card(['name' => 'Pikap baru', 'source_type' => 'vendor_bill', 'source_id' => $bill['id']]), $this->ctx['headers'])->assertOk();
        $this->postJson('/api/fixed-assets/'.$asset['id'].'/capitalize', [], $this->ctx['headers'])->assertOk();
        $this->assertSame([], $this->pending());
        $this->assertSame(0.0, $this->balance($this->clearing));
        $this->assertDatabaseHas('fixed_asset_acquisitions', ['fixed_asset_id' => $asset['id'], 'source_line_id' => $line, 'vendor_id' => $bill['vendor_id']], 'tenant');

        $second = $this->postJson('/api/fixed-assets', $this->card(), $this->ctx['headers'])->assertCreated()->json('data');
        $this->postJson('/api/fixed-assets/'.$second['id'].'/capitalize', ['source_line_id' => $line], $this->ctx['headers'])->assertStatus(422)->assertJsonPath('code', 'CAPITALIZATION_EXCEEDS_SOURCE_LINE');
        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/void', ['reason' => 'Coba'], $this->ctx['headers'])->assertStatus(422);
    }

    public function test_source_can_be_chosen_when_capitalizing_and_must_be_posted(): void
    {
        $bill = $this->assetBill(1000);
        $line = $bill['lines'][0]['id'];
        $asset = $this->postJson('/api/fixed-assets', $this->card(), $this->ctx['headers'])->assertCreated()->json('data');

        $this->postJson('/api/fixed-assets/'.$asset['id'].'/capitalize', ['source_line_id' => $line], $this->ctx['headers'])->assertStatus(422)->assertJsonPath('code', 'SOURCE_VENDOR_BILL_NOT_POSTED');
        $this->postDoc('bills', $bill['id']);
        $this->postJson('/api/fixed-assets/'.$asset['id'].'/capitalize', ['source_line_id' => $line], $this->ctx['headers'])->assertOk();
        $this->assertSame($bill['id'], FixedAsset::query()->findOrFail($asset['id'])->source_id);
        $this->assertSame([], $this->pending());
    }

    /** Kartu lama dikapitalisasi tanpa menunjuk faktur: akun perantaranya sudah kosong, jadi tidak ditagih lagi. */
    public function test_purchase_already_cleared_without_link_is_not_reported_as_pending(): void
    {
        $old = $this->assetBill(1000);
        $this->postDoc('bills', $old['id']);
        $asset = $this->postJson('/api/fixed-assets', $this->card(), $this->ctx['headers'])->assertCreated()->json('data');
        $this->postJson('/api/fixed-assets/'.$asset['id'].'/capitalize', [], $this->ctx['headers'])->assertOk();
        $this->assertSame([], $this->pending());

        $new = $this->assetBill(1000);
        $this->postDoc('bills', $new['id']);
        $this->assertSame([$new['lines'][0]['id']], array_column($this->pending(), 'line_id'));
        $this->assertSame([], $this->pending($old['id']));
    }

    public function test_useful_life_follows_the_books_not_the_tax_groups(): void
    {
        $asset = $this->postJson('/api/fixed-assets', $this->card(['useful_life_years' => 5, 'service_start_date' => '2026-05-20']), $this->ctx['headers'])->assertCreated()->json('data');
        $this->postJson('/api/fixed-assets/'.$asset['id'].'/capitalize', [], $this->ctx['headers'])->assertOk();
        $this->assertSame(60, FixedAsset::query()->findOrFail($asset['id'])->schedules()->count());

        foreach ([0, 51, 2.5] as $life) {
            $this->postJson('/api/fixed-assets', $this->card(['useful_life_years' => $life]), $this->ctx['headers'])->assertStatus(422);
        }
    }

    public function test_mixed_bill_payment_is_split_between_operating_and_investing_in_every_cash_flow_report(): void
    {
        $shop = Department::query()->create(['code' => 'D1', 'name' => 'Toko', 'is_active' => true])->id;
        $fleet = Department::query()->create(['code' => 'D2', 'name' => 'Armada', 'is_active' => true])->id;
        // Barang 1.000 + PPN 110 dan aset 3.000 + PPN 330 = 4.440; aset 75%.
        $bill = $this->bill([
            ['product_id' => $this->defaultStockProductId, 'description' => 'Barang', 'quantity' => 1, 'unit_id' => $this->defaultUnitId, 'unit_price' => 1000, 'warehouse_id' => $this->defaultWarehouseId, 'tax_rate' => 11, 'department_id' => $shop],
            ['line_classification' => 'fixed_asset', 'fixed_asset_category_id' => $this->category, 'description' => 'Pikap', 'quantity' => 1, 'unit_price' => 3000, 'tax_rate' => 11, 'department_id' => $fleet],
        ]);
        $this->postDoc('bills', $bill['id']);
        $this->pay($bill, 444);
        $this->pay($bill, 3996);

        $this->assertSections(['operating' => -1110.0, 'investing' => -3330.0]);
        $byDepartment = $this->report('cash-flow-department')['summary']['by_department'];
        $this->assertEqualsWithDelta(1110, $byDepartment[$shop]['cash_out'], 0.01);
        $this->assertEqualsWithDelta(3330, $byDepartment[$fleet]['cash_out'], 0.01);
    }

    public function test_asset_sale_is_entirely_investing_whether_gain_or_loss(): void
    {
        foreach ([1200, 700] as $proceeds) {
            $asset = $this->postJson('/api/fixed-assets', $this->card(), $this->ctx['headers'])->assertCreated()->json('data');
            $this->postJson('/api/fixed-assets/'.$asset['id'].'/capitalize', [], $this->ctx['headers'])->assertOk();
            $this->postJson('/api/fixed-assets/'.$asset['id'].'/dispose', ['disposal_date' => '2026-05-25', 'disposal_type' => 'sale', 'disposed_quantity' => 1, 'proceeds_amount' => $proceeds, 'cash_bank_account_id' => $this->accounts['cash']], $this->ctx['headers'])->assertOk();
        }

        $this->assertSections(['investing' => 1900.0]);
    }

    /** @param  array<string,float>  $expected */
    private function assertSections(array $expected): void
    {
        $total = array_sum($expected);
        foreach (['cash-flow-direct', 'cash-flow-department'] as $name) {
            $report = $this->report($name);
            $actual = array_column($report['sections'], 'subtotal_net', 'key');
            ksort($actual);
            ksort($expected);
            $this->assertEqualsWithDelta($expected, $actual, 0.01, $name);
            $this->assertEqualsWithDelta($total, $report['summary']['net_cash_flow'], 0.01);
        }
        foreach ($this->report('cash-flow')['sections'] as $key => $section) {
            $this->assertEqualsWithDelta($expected[$key] ?? 0.0, $section['net'], 0.01, 'cash-flow '.$key);
        }
    }

    private function report(string $name): array
    {
        return $this->getJson('/api/reports/'.$name.'?start_date=2026-05-01&end_date=2026-05-31', $this->ctx['headers'])->assertOk()->json('data');
    }

    private function pending(?int $billId = null): array
    {
        return $this->getJson('/api/fixed-assets/pending-purchases'.($billId ? '?vendor_bill_id='.$billId : ''), $this->ctx['headers'])->assertOk()->json('data');
    }

    private function card(array $overrides = []): array
    {
        return ['name' => 'Pikap', 'fixed_asset_category_id' => $this->category, 'acquisition_date' => '2026-05-20', 'acquisition_cost' => 1000, 'quantity' => 1, ...$overrides];
    }

    private function assetBill(float $price): array
    {
        return $this->bill([['line_classification' => 'fixed_asset', 'fixed_asset_category_id' => $this->category, 'description' => 'Pikap', 'quantity' => 1, 'unit_price' => $price]]);
    }

    private function bill(array $lines): array
    {
        $payload = $this->vendorBillPayload(['bill_date' => '2026-05-20']);
        $payload['lines'] = $lines;

        return $this->postJson('/api/purchase/bills', $payload, $this->ctx['headers'])->assertCreated()->json('data');
    }

    private function pay(array $bill, float $amount): void
    {
        $payment = $this->postJson('/api/purchase/payments', ['vendor_id' => $bill['vendor_id'], 'vendor_bill_id' => $bill['id'], 'payment_date' => '2026-05-22', 'cash_bank_account_id' => $this->accounts['cash'], 'amount' => $amount], $this->ctx['headers'])->assertCreated()->json('data');
        $this->postDoc('payments', $payment['id']);
    }

    private function postDoc(string $resource, int $id): void
    {
        $this->patchJson("/api/purchase/{$resource}/{$id}/post", [], $this->ctx['headers'])->assertOk();
    }

    private function balance(int $accountId): float
    {
        return (float) DB::connection('tenant')->table('journal_entry_lines')->where('account_id', $accountId)->selectRaw('SUM(debit - credit) as b')->value('b');
    }
}
