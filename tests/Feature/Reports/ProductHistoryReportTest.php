<?php

namespace Tests\Feature\Reports;

use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockMovementLine;
use App\Modules\MasterData\Models\Contact;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Models\Unit;
use App\Modules\MasterData\Models\Warehouse;
use App\Modules\Purchase\Models\PurchaseReturn;
use App\Modules\Purchase\Models\PurchaseReturnLine;
use App\Modules\Purchase\Models\VendorBill;
use App\Modules\Purchase\Models\VendorBillLine;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesInvoiceLine;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Sales\Models\SalesReturnLine;
use Tests\Feature\Purchase\PurchaseTestCase;

class ProductHistoryReportTest extends PurchaseTestCase
{
    private const URI = '/api/reports/product-history';

    public function test_unauthenticated_cannot_access(): void
    {
        $this->getJson(self::URI)->assertStatus(401);
    }

    public function test_user_without_permission_rejected(): void
    {
        $ctx = $this->setUpTenant(role: 'noaccess');
        $this->getJson(self::URI, $ctx['headers'])->assertStatus(403);
    }

    public function test_product_id_is_required(): void
    {
        $ctx = $this->setUpTenant();

        $this->getJson(self::URI, $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['product_id']);
    }

    public function test_combines_sales_and_purchase_lines_in_date_order(): void
    {
        $ctx = $this->setUpTenant();
        $vendor = $this->makeContact('PT Sumber Baja', 'supplier');
        $customer = $this->makeContact('Toko Makmur', 'customer');
        $product = $this->makeProduct('PRD-A', 'Semen 50kg');

        // Sengaja dibuat tidak urut supaya pengurutannya benar-benar diuji.
        $this->makeSalesInvoiceLine($customer, '2026-06-09', 'posted', $product, 20, 75000, 1500000);
        $this->makeVendorBillLine($vendor, '2026-06-05', 'posted', $product, 100, 52000, 5200000);
        $this->makePurchaseReturnLine($vendor, '2026-06-20', 'posted', $product, 10, 52000, 520000);

        $rows = $this->getJson(self::URI."?product_id={$product}", $ctx['headers'])
            ->assertStatus(200)
            ->json('data.rows');

        $this->assertSame(['2026-06-05', '2026-06-09', '2026-06-20'], array_column($rows, 'date'));
        $this->assertSame(
            ['vendor_bill', 'sales_invoice', 'purchase_return'],
            array_column($rows, 'document_type'),
        );

        // Kuantitas bertanda mengikuti arah persediaan.
        $this->assertEquals(100.0, $rows[0]['quantity']);
        $this->assertEquals(-20.0, $rows[1]['quantity']);
        $this->assertEquals(-10.0, $rows[2]['quantity']);

        $this->assertSame('PT Sumber Baja', $rows[0]['contact_name']);
        $this->assertSame('Toko Makmur', $rows[1]['contact_name']);
    }

    public function test_returns_reduce_their_own_side_of_totals(): void
    {
        $ctx = $this->setUpTenant();
        $vendor = $this->makeContact('Vendor', 'supplier');
        $customer = $this->makeContact('Customer', 'customer');
        $product = $this->makeProduct('PRD-A', 'Alpha');

        $this->makeVendorBillLine($vendor, '2026-06-01', 'posted', $product, 100, 1000, 100000);
        $this->makePurchaseReturnLine($vendor, '2026-06-02', 'posted', $product, 10, 1000, 10000);
        $this->makeSalesInvoiceLine($customer, '2026-06-03', 'posted', $product, 50, 2000, 100000);
        $this->makeSalesReturnLine($customer, '2026-06-04', 'posted', $product, 5, 2000, 10000);

        $totals = $this->getJson(self::URI."?product_id={$product}", $ctx['headers'])
            ->assertStatus(200)
            ->json('data.totals');

        // Retur pembelian mengurangi total dibeli, bukan menambahnya.
        $this->assertEquals(90.0, $totals['purchased_qty']);
        $this->assertEquals(90000.0, $totals['purchased_value']);
        $this->assertEquals(45.0, $totals['sold_qty']);
        $this->assertEquals(90000.0, $totals['sold_value']);
    }

    /**
     * Rata-rata TERTIMBANG, bukan AVG(unit_price). Dengan 1 @ 100.000 dan
     * 99 @ 50.000, rata-rata polos memberi 75.000 -- angka yang tidak pernah
     * cocok dengan nilai dibagi kuantitas.
     */
    public function test_average_prices_are_weighted(): void
    {
        $ctx = $this->setUpTenant();
        $customer = $this->makeContact('Customer', 'customer');
        $product = $this->makeProduct('PRD-A', 'Alpha');

        $this->makeSalesInvoiceLine($customer, '2026-06-01', 'posted', $product, 1, 100000, 100000);
        $this->makeSalesInvoiceLine($customer, '2026-06-02', 'posted', $product, 99, 50000, 4950000);

        $totals = $this->getJson(self::URI."?product_id={$product}", $ctx['headers'])
            ->assertStatus(200)
            ->json('data.totals');

        $this->assertEquals(100.0, $totals['sold_qty']);
        $this->assertEquals(5050000.0, $totals['sold_value']);
        $this->assertEquals(50500.0, $totals['avg_sell_price']);
        $this->assertNotEquals(75000.0, $totals['avg_sell_price']);
    }

    public function test_excludes_draft_documents(): void
    {
        $ctx = $this->setUpTenant();
        $customer = $this->makeContact('Customer', 'customer');
        $product = $this->makeProduct('PRD-A', 'Alpha');

        $this->makeSalesInvoiceLine($customer, '2026-06-01', 'posted', $product, 5, 1000, 5000);
        $this->makeSalesInvoiceLine($customer, '2026-06-02', 'draft', $product, 999, 1, 999);

        $res = $this->getJson(self::URI."?product_id={$product}", $ctx['headers'])->assertStatus(200);

        $this->assertCount(1, $res->json('data.rows'));
        $this->assertEquals(5.0, $res->json('data.totals.sold_qty'));
    }

    /**
     * Status faktur berubah setelah dibayar atau diretur, tetapi barangnya tetap
     * pernah dijual/dibeli. Kalau hanya "posted" yang dibaca, total jadi minus
     * karena returnya terhitung sedangkan fakturnya tidak.
     */
    public function test_includes_paid_and_returned_invoices_next_to_their_returns(): void
    {
        $ctx = $this->setUpTenant();
        $customer = $this->makeContact('Customer', 'customer');
        $vendor = $this->makeContact('Vendor', 'supplier');
        $product = $this->makeProduct('PRD-A', 'Alpha');

        foreach (['partially_paid', 'paid', 'returned'] as $status) {
            $this->makeSalesInvoiceLine($customer, '2026-06-01', $status, $product, 10, 1000, 10000);
            $this->makeVendorBillLine($vendor, '2026-06-01', $status, $product, 20, 500, 10000);
        }
        $this->makeSalesInvoiceLine($customer, '2026-06-01', 'void', $product, 99, 1000, 99000);
        $this->makeVendorBillLine($vendor, '2026-06-01', 'void', $product, 99, 500, 49500);
        $this->makeSalesReturnLine($customer, '2026-06-02', 'posted', $product, 12, 1000, 12000);
        $this->makePurchaseReturnLine($vendor, '2026-06-02', 'posted', $product, 25, 500, 12500);

        $res = $this->getJson(self::URI."?product_id={$product}", $ctx['headers'])->assertStatus(200);

        $this->assertCount(8, $res->json('data.rows'));
        $this->assertEquals(18.0, $res->json('data.totals.sold_qty'));
        $this->assertEquals(18000.0, $res->json('data.totals.sold_value'));
        $this->assertEquals(35.0, $res->json('data.totals.purchased_qty'));
        $this->assertEquals(17500.0, $res->json('data.totals.purchased_value'));
    }

    public function test_excludes_voided_movement_together_with_its_reversal(): void
    {
        $ctx = $this->setUpTenant();
        $product = $this->makeProduct('PRD-A', 'Alpha');

        $original = $this->makeStockMovementLine('adjustment', 'ADJ-0001', '2026-07-15', $product, 'out', 3, 1000);
        StockMovement::query()->whereKey($original)->update(['status' => 'void']);
        $reversal = $this->makeStockMovementLine('stock_movement', 'MV-0001', '2026-07-15', $product, 'in', 3, 1000);
        StockMovement::query()->whereKey($reversal)->update(['reversal_of_id' => $original]);

        $res = $this->getJson(self::URI."?product_id={$product}", $ctx['headers'])->assertStatus(200);

        $this->assertSame([], $res->json('data.rows'));
        $this->assertEquals(0.0, $res->json('data.totals.adjusted_qty'));
    }

    /**
     * Filternya di tabel baris, bukan header -- baris produk lain di dokumen
     * yang sama paling mudah ikut bocor.
     */
    public function test_excludes_other_products_in_the_same_document(): void
    {
        $ctx = $this->setUpTenant();
        $customer = $this->makeContact('Customer', 'customer');
        $productA = $this->makeProduct('PRD-A', 'Alpha');
        $productB = $this->makeProduct('PRD-B', 'Beta');

        $invoiceId = $this->makeSalesInvoice($customer, '2026-06-01', 'posted');
        $this->addSalesInvoiceLine($invoiceId, $productA, 5, 1000, 5000);
        $this->addSalesInvoiceLine($invoiceId, $productB, 7, 2000, 14000);

        $res = $this->getJson(self::URI."?product_id={$productA}", $ctx['headers'])->assertStatus(200);

        $this->assertCount(1, $res->json('data.rows'));
        $this->assertEquals(-5.0, $res->json('data.rows.0.quantity'));
        $this->assertEquals(5000.0, $res->json('data.totals.sold_value'));
    }

    public function test_date_filter_uses_document_date(): void
    {
        $ctx = $this->setUpTenant();
        $customer = $this->makeContact('Customer', 'customer');
        $product = $this->makeProduct('PRD-A', 'Alpha');

        $this->makeSalesInvoiceLine($customer, '2026-05-31', 'posted', $product, 1, 1000, 1000);
        $this->makeSalesInvoiceLine($customer, '2026-06-15', 'posted', $product, 2, 1000, 2000);
        $this->makeSalesInvoiceLine($customer, '2026-07-01', 'posted', $product, 4, 1000, 4000);

        $res = $this->getJson(
            self::URI."?product_id={$product}&start_date=2026-06-01&end_date=2026-06-30",
            $ctx['headers'],
        )->assertStatus(200);

        $this->assertCount(1, $res->json('data.rows'));
        $this->assertSame('2026-06-15', $res->json('data.rows.0.date'));
    }

    public function test_includes_stock_adjustments_without_touching_buy_sell_averages(): void
    {
        $ctx = $this->setUpTenant();
        $customer = $this->makeContact('Customer', 'customer');
        $product = $this->makeProduct('PRD-A', 'Alpha');

        $this->makeSalesInvoiceLine($customer, '2026-07-10', 'posted', $product, 10, 2000, 20000);
        // Penyesuaian keluar 3 unit dengan HPP 1.000.
        $this->makeStockMovementLine('adjustment', 'ADJ-0001', '2026-07-15', $product, 'out', 3, 1000);

        $res = $this->getJson(self::URI."?product_id={$product}", $ctx['headers'])->assertStatus(200);

        $rows = $res->json('data.rows');
        $this->assertCount(2, $rows);
        $this->assertSame('stock_adjustment', $rows[1]['document_type']);
        $this->assertSame('ADJ-0001', $rows[1]['document_number']);
        $this->assertEquals(-3.0, $rows[1]['quantity']);

        $totals = $res->json('data.totals');
        $this->assertEquals(-3.0, $totals['adjusted_qty']);
        // Penyesuaian tidak boleh menarik rata-rata jual ke HPP.
        $this->assertEquals(10.0, $totals['sold_qty']);
        $this->assertEquals(2000.0, $totals['avg_sell_price']);
    }

    /**
     * Satu penjualan lewat Surat Jalan lalu Faktur tidak boleh muncul dua kali.
     * Ini yang paling mudah terlewat: pergerakan stoknya nyata, tapi barangnya
     * sudah diwakili baris faktur.
     */
    public function test_does_not_duplicate_movements_already_covered_by_documents(): void
    {
        $ctx = $this->setUpTenant();
        $customer = $this->makeContact('Customer', 'customer');
        $product = $this->makeProduct('PRD-A', 'Alpha');

        $this->makeSalesInvoiceLine($customer, '2026-07-10', 'posted', $product, 10, 2000, 20000);
        $this->makeStockMovementLine('delivery_order', 'SJ-0001', '2026-07-10', $product, 'out', 10, 1000);

        $rows = $this->getJson(self::URI."?product_id={$product}", $ctx['headers'])
            ->assertStatus(200)
            ->json('data.rows');

        $this->assertCount(1, $rows);
        $this->assertSame('sales_invoice', $rows[0]['document_type']);
    }

    /**
     * Produk ikut dikirim supaya judul laporan dan filter bisa menampilkan
     * namanya. Tanpa ini klien hanya punya `product_id` dan menampilkan "ID 1".
     */
    public function test_response_carries_the_product_identity(): void
    {
        $ctx = $this->setUpTenant();
        $product = $this->makeProduct('PRD-A', 'Beras Premium 5kg');

        $this->getJson(self::URI."?product_id={$product}", $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.product.id', $product)
            ->assertJsonPath('data.product.product_code', 'PRD-A')
            ->assertJsonPath('data.product.product_name', 'Beras Premium 5kg');
    }

    public function test_rows_carry_document_id_for_linking(): void
    {
        $ctx = $this->setUpTenant();
        $customer = $this->makeContact('Customer', 'customer');
        $product = $this->makeProduct('PRD-A', 'Alpha');

        $invoiceId = $this->makeSalesInvoice($customer, '2026-07-01', 'posted');
        $this->addSalesInvoiceLine($invoiceId, $product, 1, 1000, 1000);

        $rows = $this->getJson(self::URI."?product_id={$product}", $ctx['headers'])
            ->assertStatus(200)
            ->json('data.rows');

        $this->assertSame($invoiceId, $rows[0]['document_id']);
    }

    /**
     * Baris penyesuaian harus membawa id **penyesuaiannya**, bukan id
     * pergerakan stok. Pergerakan stok tidak punya halaman sendiri, jadi
     * mengirim idnya membuat barisnya membuka dokumen yang salah — atau tidak
     * bisa dibuka sama sekali.
     */
    public function test_inventory_rows_link_to_their_source_document_not_the_movement(): void
    {
        $ctx = $this->setUpTenant();
        $product = $this->makeProduct('PRD-A', 'Alpha');

        $movementId = $this->makeStockMovementLine(
            'stock_adjustment', 'SA-0007', '2026-07-15', $product, 'out', 3, 1000, sourceId: 42,
        );

        $row = $this->getJson(self::URI."?product_id={$product}", $ctx['headers'])
            ->assertStatus(200)
            ->json('data.rows.0');

        $this->assertSame('stock_adjustment', $row['document_type']);
        $this->assertSame(42, $row['document_id']);
        $this->assertNotSame($movementId, $row['document_id']);
    }

    /**
     * Saldo awal wajib ikut tampil -- pemilik produk: "semua yang terkait
     * dengan pergerakan stock harus muncul di riwayat produk". Ia tidak punya
     * dokumen sumber, jadi memakai id pergerakannya sendiri dan tidak
     * ditautkan, tapi jenisnya tetap dikenali supaya labelnya jelas.
     */
    public function test_opening_balance_appears_with_its_own_type(): void
    {
        $ctx = $this->setUpTenant();
        $product = $this->makeProduct('PRD-A', 'Alpha');

        $movementId = $this->makeStockMovementLine(
            'opening', 'SM-OS-PRD-A', '2026-07-01', $product, 'in', 320, 60000, sourceId: null,
        );

        $row = $this->getJson(self::URI."?product_id={$product}", $ctx['headers'])
            ->assertStatus(200)
            ->json('data.rows.0');

        $this->assertSame('opening_balance', $row['document_type']);
        $this->assertSame('SM-OS-PRD-A', $row['document_number']);
        $this->assertSame($movementId, $row['document_id']);
        $this->assertEquals(320.0, $row['quantity']);
    }

    /** Jenis sumber yang tidak dikenali tetap tampil sebagai pergerakan biasa. */
    public function test_unknown_movement_source_still_appears(): void
    {
        $ctx = $this->setUpTenant();
        $product = $this->makeProduct('PRD-A', 'Alpha');

        $movementId = $this->makeStockMovementLine(
            'sesuatu_yang_baru', 'XX-0001', '2026-07-02', $product, 'in', 5, 1000, sourceId: null,
        );

        $row = $this->getJson(self::URI."?product_id={$product}", $ctx['headers'])
            ->assertStatus(200)
            ->json('data.rows.0');

        $this->assertSame('stock_movement', $row['document_type']);
        $this->assertSame($movementId, $row['document_id']);
    }

    // ── Helper ────────────────────────────────────────────────────────────────

    private function makeStockMovementLine(string $sourceType, string $sourceNumber, string $date, int $productId, string $direction, float $qty, float $unitCost, ?int $sourceId = 1): int
    {
        $warehouse = Warehouse::query()->firstOrCreate(
            ['code' => 'WH-A'],
            ['name' => 'Gudang A', 'is_active' => true],
        );

        $movementId = (int) StockMovement::query()->create([
            'movement_number' => 'MV-'.uniqid(),
            'movement_date' => $date,
            'movement_type' => $sourceType,
            'direction' => $direction,
            'status' => 'posted',
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'source_number' => $sourceNumber,
            'warehouse_id' => $warehouse->id,
        ])->id;

        StockMovementLine::query()->create([
            'stock_movement_id' => $movementId,
            'movement_type' => $sourceType,
            'direction' => $direction,
            'product_id' => $productId,
            'warehouse_id' => $warehouse->id,
            'quantity' => $qty,
            'unit_cost' => $unitCost,
            'total_cost' => $qty * $unitCost,
        ]);

        return $movementId;
    }

    private function makeContact(string $name, string $type): int
    {
        return (int) Contact::query()->create([
            'name' => $name,
            'contact_type' => $type,
            'is_supplier' => $type === 'supplier',
            'is_customer' => $type === 'customer',
            'is_active' => true,
        ])->id;
    }

    private function makeProduct(string $code, string $name): int
    {
        $unit = Unit::query()->firstOrCreate(
            ['code' => 'PCS'],
            ['name' => 'Pieces', 'precision' => 0, 'is_active' => true],
        );

        return (int) Product::query()->create([
            'product_code' => $code,
            'product_name' => $name,
            'product_type' => 'service',
            'unit_id' => $unit->id,
            'is_stock_item' => false,
            'is_active' => true,
        ])->id;
    }

    private function makeSalesInvoice(int $customerId, string $date, string $status): int
    {
        return (int) SalesInvoice::query()->create([
            'invoice_number' => 'FJ-'.uniqid(),
            'invoice_date' => $date,
            'customer_id' => $customerId,
            'status' => $status,
        ])->id;
    }

    private function addSalesInvoiceLine(int $invoiceId, int $productId, float $qty, float $price, float $total): void
    {
        SalesInvoiceLine::query()->create([
            'sales_invoice_id' => $invoiceId,
            'product_id' => $productId,
            'description' => 'line',
            'quantity' => $qty,
            'unit_price' => $price,
            'subtotal_after_discount' => $total,
            'line_total' => $total,
        ]);
    }

    private function makeSalesInvoiceLine(int $customerId, string $date, string $status, int $productId, float $qty, float $price, float $total): void
    {
        $this->addSalesInvoiceLine($this->makeSalesInvoice($customerId, $date, $status), $productId, $qty, $price, $total);
    }

    private function makeSalesReturnLine(int $customerId, string $date, string $status, int $productId, float $qty, float $price, float $total): void
    {
        $returnId = (int) SalesReturn::query()->create([
            'return_number' => 'RTJ-'.uniqid(),
            'return_date' => $date,
            'customer_id' => $customerId,
            'status' => $status,
        ])->id;

        SalesReturnLine::query()->create([
            'sales_return_id' => $returnId,
            'product_id' => $productId,
            'description' => 'line',
            'quantity' => $qty,
            'unit_price' => $price,
            'line_total' => $total,
        ]);
    }

    private function makeVendorBillLine(int $vendorId, string $date, string $status, int $productId, float $qty, float $price, float $total): void
    {
        $billId = (int) VendorBill::query()->create([
            'bill_number' => 'TB-'.uniqid(),
            'bill_date' => $date,
            'vendor_id' => $vendorId,
            'status' => $status,
        ])->id;

        VendorBillLine::query()->create([
            'vendor_bill_id' => $billId,
            'product_id' => $productId,
            'description' => 'line',
            'quantity' => $qty,
            'unit_price' => $price,
            'subtotal_after_discount' => $total,
            'line_total' => $total,
        ]);
    }

    private function makePurchaseReturnLine(int $vendorId, string $date, string $status, int $productId, float $qty, float $price, float $total): void
    {
        $returnId = (int) PurchaseReturn::query()->create([
            'return_number' => 'RTB-'.uniqid(),
            'return_date' => $date,
            'vendor_id' => $vendorId,
            'status' => $status,
        ])->id;

        PurchaseReturnLine::query()->create([
            'purchase_return_id' => $returnId,
            'product_id' => $productId,
            'description' => 'line',
            'quantity' => $qty,
            'unit_price' => $price,
            'line_total' => $total,
        ]);
    }
}
