<?php

namespace Tests\Feature\Reports;

use App\Modules\MasterData\Models\Product;
use App\Modules\Purchase\Models\VendorBill;
use App\Modules\Reports\Services\Tax\EfakturPurchaseExportService;
use App\Modules\Settings\Models\Tax;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Purchase\PurchaseTestCase;

/**
 * Retur mengurangi PPN Masukan pada bulan barang dikembalikan, dan tagihannya tetap tampil utuh di bulannya.
 */
class InputVatReturnTest extends PurchaseTestCase
{
    private array $ctx;

    private int $taxAccount;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ctx = $this->setUpTenant();
        $this->taxAccount = $this->seedPurchaseMappings()['tax'];
    }

    public function test_return_in_a_later_month_reduces_the_tax_of_that_month_only(): void
    {
        $bill = $this->bill([$this->defaultStockProductId], ['vendor_invoice_number' => 'FP-001']);
        $return = $this->returnLines($bill, [10], '2026-06-10');
        $this->assertSame('returned', $bill->refresh()->status);

        $may = $this->report('2026-05-01', '2026-05-31');
        $this->assertEquals([['bill', 1000, 110, 1110]], $this->numbers($may));

        $june = $this->report('2026-06-01', '2026-06-30');
        $this->assertEquals([['return', -1000, -110, -1110]], $this->numbers($june));
        $this->assertSame([$return['return_number'], $bill->bill_number, 'FP-001'], [$june['rows'][0]['bill_number'], $june['rows'][0]['source_bill_number'], $june['rows'][0]['vendor_invoice_number']]);
        $this->assertEquals([0, 1, -110], [$june['totals']['bill_count'], $june['totals']['return_count'], $june['totals']['ppn']]);

        $both = $this->report('2026-05-01', '2026-06-30')['totals'];
        $this->assertEquals([0, 0, 0], [$both['dpp'], $both['ppn'], $both['total']]);
        $this->assertEquals([110, -110], [$both['bills']['ppn'], $both['returns']['ppn']]);

        // Faktur pajak pemasok tetap ada walau barangnya kemudian dikembalikan semua.
        $this->assertCount(1, app(EfakturPurchaseExportService::class)->export(['start_date' => '2026-05-01', 'end_date' => '2026-06-30'])['rows']);

        $this->patchJson('/api/purchase/returns/'.$return['id'].'/void', ['reason' => 'Salah input retur'], $this->ctx['headers'])->assertOk();
        $this->assertSame([], $this->report('2026-06-01', '2026-06-30')['rows']);
    }

    public function test_only_creditable_tax_is_reduced_and_it_matches_the_ledger(): void
    {
        Product::query()->whereKey($this->defaultStockProductId)->update(['tax_id' => Tax::query()->where('method', Tax::METHOD_MARGIN)->value('id')]);
        $other = Product::factory()->create(['product_code' => 'LPG12', 'product_type' => 'goods', 'unit_id' => $this->defaultUnitId, 'is_stock_item' => true, 'is_active' => true])->id;

        // LPG 3 kg (PPN masuk harga pokok) dan 12 kg dalam satu tagihan.
        $mixed = $this->bill([$this->defaultStockProductId, $other]);
        $this->returnLines($mixed, [4, 3], '2026-05-25');
        $this->returnLines($mixed, [2, 0], '2026-05-26'); // hanya LPG 3 kg: tidak ada PPN Masukan yang berkurang
        $untaxed = $this->bill([$other], ['is_taxable' => false]);
        $this->returnLines($untaxed, [1], '2026-05-27');

        $report = $this->report('2026-05-01', '2026-05-31');
        $this->assertEquals([['bill', 1000, 110, 1110], ['return', -300, -33, -333]], $this->numbers($report));

        $ledger = DB::connection('tenant')->table('journal_entry_lines')->where('account_id', $this->taxAccount)->selectRaw('SUM(debit) - SUM(credit) as net')->value('net');
        $this->assertEquals(round((float) $ledger, 2), $report['totals']['ppn']);
    }

    private function report(string $start, string $end): array
    {
        return $this->getJson("/api/reports/tax/input-vat?start_date={$start}&end_date={$end}", $this->ctx['headers'])->assertOk()->json('data');
    }

    /** @return list<array{0:string,1:float,2:float,3:float}> */
    private function numbers(array $report): array
    {
        return array_map(fn (array $row): array => [$row['type'], $row['dpp'], $row['ppn'], $row['total']], $report['rows']);
    }

    /** @param  list<int>  $productIds  tiap baris 10 x Rp100 */
    private function bill(array $productIds, array $overrides = []): VendorBill
    {
        $taxId = ($overrides['is_taxable'] ?? true) ? Tax::query()->where('is_default', true)->value('id') : null;
        $id = $this->postJson('/api/purchase/bills', $this->vendorBillPayload([...$overrides, 'lines' => array_map(
            fn (int $productId): array => ['product_id' => $productId, 'description' => 'Tabung', 'quantity' => 10, 'unit_price' => 100, 'unit_id' => $this->defaultUnitId, 'warehouse_id' => $this->defaultWarehouseId, 'tax_id' => $taxId],
            $productIds,
        )]), $this->ctx['headers'])->assertCreated()->json('data.id');
        $this->patchJson('/api/purchase/bills/'.$id.'/post', [], $this->ctx['headers'])->assertOk();

        return VendorBill::query()->with('lines')->findOrFail($id);
    }

    /** @param  list<float>  $quantities  jumlah retur per baris tagihan; 0 = baris itu tidak diretur */
    private function returnLines(VendorBill $bill, array $quantities, string $date): array
    {
        $lines = [];
        foreach ($quantities as $i => $quantity) {
            if ($quantity > 0) {
                $lines[] = ['vendor_bill_line_id' => $bill->lines[$i]->id, 'quantity' => $quantity];
            }
        }
        $return = $this->postJson('/api/purchase/returns/from-bill/'.$bill->id, ['return_date' => $date, 'lines' => $lines], $this->ctx['headers'])->assertCreated()->json('data');
        if ($return['status'] !== 'posted') {
            $this->patchJson('/api/purchase/returns/'.$return['id'].'/post', [], $this->ctx['headers'])->assertOk();
        }

        return $return;
    }
}
