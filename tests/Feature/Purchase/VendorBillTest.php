<?php

namespace Tests\Feature\Purchase;

use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Models\Unit;
use App\Modules\MasterData\Models\Warehouse;
use App\Modules\Purchase\Models\GoodsReceipt;
use App\Modules\Purchase\Models\GoodsReceiptLine;
use App\Modules\Purchase\Models\PurchaseOrder;
use App\Modules\Purchase\Models\PurchaseOrderLine;
use App\Shared\Models\CompanyAccountingSetting;
use App\Shared\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

class VendorBillTest extends PurchaseTestCase
{
    public function test_same_vendor_invoice_number_is_recorded_once(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings();
        $payload = $this->vendorBillPayload(['is_taxable' => false, 'vendor_invoice_number' => 'INV-77']);
        $first = $this->postJson('/api/purchase/bills', $payload, $ctx['headers'])->assertStatus(201)->json('data');

        // Huruf besar-kecil dan spasi tidak membuatnya menjadi faktur lain.
        $this->postJson('/api/purchase/bills', ['vendor_invoice_number' => ' inv-77 '] + $payload, $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VENDOR_INVOICE_NUMBER_DUPLICATE')
            ->assertJsonStructure(['errors' => ['vendor_invoice_number']]);

        // Tagihan itu sendiri tetap bisa diedit, dan tanpa nomor tetap boleh berulang.
        $this->patchJson('/api/purchase/bills/'.$first['id'], ['notes' => 'ok'], $ctx['headers'])->assertOk()->assertJsonPath('data.vendor_invoice_number', 'INV-77');
        $blank = $this->postJson('/api/purchase/bills', ['vendor_invoice_number' => ''] + $payload, $ctx['headers'])->assertStatus(201)->json('data');
        $this->postJson('/api/purchase/bills', ['vendor_invoice_number' => null] + $payload, $ctx['headers'])->assertStatus(201);
        $this->patchJson('/api/purchase/bills/'.$blank['id'], ['vendor_invoice_number' => 'INV-77'], $ctx['headers'])->assertStatus(422);

        // Pemasok lain boleh memakai nomor yang sama; yang sudah di-void tidak dihitung.
        $this->postJson('/api/purchase/bills', $this->vendorBillPayload(['is_taxable' => false, 'vendor_invoice_number' => 'INV-77']), $ctx['headers'])->assertStatus(201);
        $this->patchJson('/api/purchase/bills/'.$first['id'].'/post', [], $ctx['headers'])->assertOk();
        $this->patchJson('/api/purchase/bills/'.$first['id'].'/void', ['reason' => 'Salah input'], $ctx['headers'])->assertOk();
        $this->postJson('/api/purchase/bills', $payload, $ctx['headers'])->assertStatus(201);
    }

    public function test_create_bill_draft_without_payable_mapping(): void
    {
        $ctx = $this->setUpTenant();

        $this->postJson('/api/purchase/bills', $this->vendorBillPayload(['is_taxable' => false]), $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'draft');
    }

    public function test_inactive_vendor_is_rejected(): void
    {
        $ctx = $this->setUpTenant();
        $vendorId = $this->createVendor(['is_active' => false]);

        $this->postJson('/api/purchase/bills', $this->vendorBillPayload(['vendor_id' => $vendorId]), $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VENDOR_NOT_VALID');
    }

    public function test_simple_auto_post_without_approval_posts_bill_on_create(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings();
        CompanyAccountingSetting::query()->where('company_id', $ctx['company']->id)->update([
            'transaction_workflow_mode' => 'simple_auto_post',
            'auto_post_transactions' => true,
            'approval_enabled' => false,
        ]);

        $bill = $this->postJson('/api/purchase/bills', $this->vendorBillPayload(), $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.grand_total', 222)
            ->json('data');

        $this->assertSame(1, DB::connection('tenant')->table('journal_entries')->where('source_type', 'vendor_bill')->where('source_id', $bill['id'])->count());
        $this->assertNotNull(DB::connection('tenant')->table('vendor_bills')->where('id', $bill['id'])->value('posted_at'));
    }

    public function test_create_bill_directly_and_post_creates_ap_journal(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings();

        $bill = $this->postJson('/api/purchase/bills', $this->vendorBillPayload(), $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.grand_total', 222)
            ->json('data');

        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'posted');

        $this->assertSame(1, DB::connection('tenant')->table('journal_entries')->where('source_type', 'vendor_bill')->count());
        $this->assertSame(3, DB::connection('tenant')->table('journal_entry_lines')->count());
        // Bill stok langsung membuat satu pergerakan purchase_in (config direct stock receipt aktif).
        $this->assertSame(1, StockMovement::query()->count());

        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/void', ['reason' => 'Incorrect vendor bill'], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'void');
        $this->assertSame('void', DB::connection('tenant')->table('journal_entries')->where('source_type', 'vendor_bill')->value('status'));
    }

    public function test_direct_stock_bill_without_warehouse_is_rejected(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings();
        $unit = Unit::query()->create(['code' => 'PCS', 'name' => 'Pieces', 'precision' => 0, 'is_active' => true]);
        $productId = Product::query()->create([
            'product_code' => 'STK-BILL',
            'product_name' => 'Stock Bill',
            'product_type' => 'goods',
            'unit_id' => $unit->id,
            'is_stock_item' => true,
            'is_active' => true,
        ])->id;

        // Produk stok tanpa gudang bukan baris stok yang sah (tidak "menerima stok"); bill ditolak
        // saat create, sesuai aturan hanya-stok/aset-tetap.
        $this->postJson('/api/purchase/bills', $this->vendorBillPayload([
            'is_taxable' => false,
            'lines' => [['product_id' => $productId, 'description' => 'Stock Bill', 'quantity' => 1, 'unit_price' => 100]],
        ]), $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'PURCHASE_BILL_LINE_CLASSIFICATION_REQUIRED');
    }

    public function test_post_bill_fails_with_actionable_message_when_payable_account_is_missing(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings(payable: false, legacyPayable: false);
        $bill = $this->postJson('/api/purchase/bills', $this->vendorBillPayload(['is_taxable' => false]), $ctx['headers'])->assertStatus(201)->json('data');

        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ACCOUNT_MAPPING_MISSING')
            ->assertJsonPath('message', 'Akun Hutang Usaha belum diatur. Buka Pengaturan > Pemetaan Akun > Purchase > Hutang Usaha.');
    }

    public function test_post_bill_uses_transaction_payable_account_snapshot(): void
    {
        $ctx = $this->setUpTenant();
        $selectedAp = $this->createAccount('liability', 'APT-'.uniqid());
        $this->seedPurchaseMappings(payable: false, legacyPayable: false);

        $bill = $this->postJson('/api/purchase/bills', $this->vendorBillPayload([
            'ap_account_id' => $selectedAp,
            'is_taxable' => false,
        ]), $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.ap_account_id', $selectedAp)
            ->json('data');

        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.ap_account_id', $selectedAp);

        $this->assertSame($selectedAp, (int) DB::connection('tenant')
            ->table('journal_entry_lines')
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->where('journal_entries.source_type', 'vendor_bill')
            ->where('journal_entries.source_id', $bill['id'])
            ->where('journal_entry_lines.credit', '>', 0)
            ->value('journal_entry_lines.account_id'));
    }

    public function test_create_bill_rejects_non_liability_payable_account(): void
    {
        $ctx = $this->setUpTenant();
        $assetAccount = $this->createAccount('asset', 'NOTAP-'.uniqid());

        $this->postJson('/api/purchase/bills', $this->vendorBillPayload([
            'ap_account_id' => $assetAccount,
        ]), $ctx['headers'])->assertStatus(422);
    }

    public function test_post_bill_ignores_deprecated_vendor_payable_account(): void
    {
        $ctx = $this->setUpTenant();
        $vendorAp = $this->createAccount('liability', 'APV-'.uniqid());
        $defaultIds = $this->seedPurchaseMappings();
        $vendorId = $this->createVendor(['payable_account_id' => $vendorAp]);
        $bill = $this->postJson('/api/purchase/bills', $this->vendorBillPayload(['vendor_id' => $vendorId, 'is_taxable' => false]), $ctx['headers'])->assertStatus(201)->json('data');

        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.ap_account_id', $defaultIds['ap']);

        $this->assertSame($defaultIds['ap'], (int) DB::connection('tenant')->table('vendor_bills')->where('id', $bill['id'])->value('ap_account_id'));
        $this->assertSame($defaultIds['ap'], (int) DB::connection('tenant')
            ->table('journal_entry_lines')
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->where('journal_entries.source_type', 'vendor_bill')
            ->where('journal_entries.source_id', $bill['id'])
            ->where('journal_entry_lines.credit', '>', 0)
            ->value('journal_entry_lines.account_id'));
    }

    public function test_post_bill_uses_default_and_legacy_payable_mapping_fallbacks(): void
    {
        $ctx = $this->setUpTenant();
        $defaultIds = $this->seedPurchaseMappings();
        $defaultBill = $this->postJson('/api/purchase/bills', $this->vendorBillPayload(['is_taxable' => false]), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/bills/'.$defaultBill['id'].'/post', [], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.ap_account_id', $defaultIds['ap']);

        $ctx = $this->setUpTenant();
        $legacyIds = $this->seedPurchaseMappings(payable: false, legacyPayable: true);
        $legacyBill = $this->postJson('/api/purchase/bills', $this->vendorBillPayload(['is_taxable' => false]), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/bills/'.$legacyBill['id'].'/post', [], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.ap_account_id', $legacyIds['ap']);
    }

    public function test_backfill_vendor_bill_account_snapshots_supports_dry_run_and_execute(): void
    {
        $ctx = $this->setUpTenant();
        $ids = $this->seedPurchaseMappings();
        $bill = $this->postJson('/api/purchase/bills', $this->vendorBillPayload(['is_taxable' => false]), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])->assertStatus(200);

        // Bill stok: snapshot akun ada di AP (bill) dan inventory_account_id (baris stock movement).
        // Baris expense tidak berlaku untuk bill stok (backfill melewati baris stok).
        DB::connection('tenant')->table('vendor_bills')->where('id', $bill['id'])->update(['ap_account_id' => null]);
        DB::connection('tenant')->table('stock_movement_lines')->update(['inventory_account_id' => null]);

        Artisan::call('tenant:backfill-vendor-bill-account-snapshots', ['--company-id' => $ctx['company']->id]);
        app(TenantConnectionManager::class)->connect($ctx['tenant_path']);
        $this->assertNull(DB::connection('tenant')->table('vendor_bills')->where('id', $bill['id'])->value('ap_account_id'));
        $this->assertNull(DB::connection('tenant')->table('stock_movement_lines')->value('inventory_account_id'));

        Artisan::call('tenant:backfill-vendor-bill-account-snapshots', ['--company-id' => $ctx['company']->id, '--execute' => true]);
        app(TenantConnectionManager::class)->connect($ctx['tenant_path']);
        $this->assertSame($ids['ap'], (int) DB::connection('tenant')->table('vendor_bills')->where('id', $bill['id'])->value('ap_account_id'));
        $this->assertSame($ids['inventory'], (int) DB::connection('tenant')->table('stock_movement_lines')->value('inventory_account_id'));
    }

    public function test_create_bill_from_purchase_order_copies_discount(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload([
            'is_taxable' => false,
            'header_discount_type' => 'percent',
            'header_discount_value' => 10,
        ]), $ctx['headers'])->assertStatus(201)->json('data');

        $this->postJson('/api/purchase/bills/from-purchase-order/'.$order['id'], [], $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.purchase_order_id', $order['id'])
            ->assertJsonPath('data.header_discount_amount', 20);
    }

    public function test_create_bill_from_goods_receipt(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings(interim: true);
        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(['is_taxable' => false]), $ctx['headers'])->assertStatus(201)->json('data');
        $receipt = $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/receive', [], $ctx['headers'])->assertStatus(200);

        $this->postJson('/api/purchase/bills/from-goods-receipt/'.$receipt['id'], [], $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.goods_receipt_id', $receipt['id'])
            ->assertJsonPath('data.lines.0.source_line_type', 'goods_receipt_line')
            ->assertJsonPath('data.lines.0.unit_price', 100);
    }

    public function test_bill_from_purchase_order_uses_remaining_quantity_and_updates_status_when_posted(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings();
        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload([
            'is_taxable' => false,
            'lines' => [['description' => 'Stock', 'quantity' => 5, 'unit_price' => 100]],
        ]), $ctx['headers'])->assertStatus(201)->json('data');
        $first = $this->postJson('/api/purchase/bills/from-purchase-order/'.$order['id'], [
            'lines' => [['purchase_order_line_id' => $order['lines'][0]['id'], 'quantity' => 2]],
        ], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/bills/'.$first['id'].'/post', [], $ctx['headers'])->assertStatus(200);

        $this->assertSame(2.0, (float) PurchaseOrderLine::query()->findOrFail($order['lines'][0]['id'])->billed_quantity);
        $this->assertSame('partially_billed', PurchaseOrder::query()->findOrFail($order['id'])->status);
        $this->postJson('/api/purchase/bills/from-purchase-order/'.$order['id'], [], $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.lines.0.quantity', 3);
        $this->postJson('/api/purchase/bills/from-purchase-order/'.$order['id'], [
            'lines' => [['purchase_order_line_id' => $order['lines'][0]['id'], 'quantity' => 4]],
        ], $ctx['headers'])->assertStatus(422);
    }

    public function test_bill_from_goods_receipt_uses_received_remaining_and_tracks_receipt_progress(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings(interim: true);
        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload([
            'is_taxable' => false,
            'lines' => [['product_id' => $this->defaultStockProductId, 'description' => 'Stock', 'quantity' => 4, 'unit_id' => $this->defaultUnitId, 'unit_price' => 80, 'warehouse_id' => $this->defaultWarehouseId]],
        ]), $ctx['headers'])->assertStatus(201)->json('data');
        $receipt = $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/receive', [], $ctx['headers'])->assertStatus(200);
        $first = $this->postJson('/api/purchase/bills/from-goods-receipt/'.$receipt['id'], [
            'lines' => [['goods_receipt_line_id' => $receipt['lines'][0]['id'], 'quantity' => 1]],
        ], $ctx['headers'])->assertStatus(201)->assertJsonPath('data.lines.0.unit_price', 80)->json('data');
        $this->patchJson('/api/purchase/bills/'.$first['id'].'/post', [], $ctx['headers'])->assertStatus(200);

        $this->assertSame(1.0, (float) GoodsReceiptLine::query()->findOrFail($receipt['lines'][0]['id'])->billed_quantity);
        $this->postJson('/api/purchase/bills/from-goods-receipt/'.$receipt['id'], [], $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.lines.0.quantity', 3);
    }

    public function test_bill_applies_posted_vendor_deposit(): void
    {
        $ctx = $this->setUpTenant();
        $accounts = $this->seedPurchaseMappings();
        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload([
            'is_taxable' => false,
            'has_down_payment' => true,
            'vendor_deposit' => ['deposit_date' => '2026-05-20', 'cash_bank_account_id' => $accounts['cash'], 'amount' => 50],
        ]), $ctx['headers'])->assertStatus(201)->json('data');
        $depositId = DB::connection('tenant')->table('vendor_deposits')->where('purchase_order_id', $order['id'])->value('id');
        $this->patchJson('/api/purchase/vendor-deposits/'.$depositId.'/post', [], $ctx['headers'])->assertStatus(200);
        $bill = $this->postJson('/api/purchase/bills/from-purchase-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201)->json('data');

        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'partially_paid')
            ->assertJsonPath('data.paid_amount', 50);

        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/void', ['reason' => 'Remove bill allocation'], $ctx['headers'])->assertStatus(200);
        $this->assertSame('void', DB::connection('tenant')->table('vendor_deposit_allocations')->value('status'));
        $this->assertSame(50.0, (float) DB::connection('tenant')->table('vendor_deposits')->where('id', $depositId)->value('remaining_amount'));
    }

    public function test_list_filters_by_multiple_statuses_server_side(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings();
        $unit = Unit::query()->create(['code' => 'PCS', 'name' => 'Pieces', 'precision' => 0, 'is_active' => true]);
        $productId = Product::query()->create([
            'product_code' => 'STK-LIST',
            'product_name' => 'Stock List',
            'product_type' => 'goods',
            'unit_id' => $unit->id,
            'is_stock_item' => true,
            'is_active' => true,
        ])->id;
        $warehouseId = Warehouse::factory()->create(['code' => 'WHL', 'name' => 'List WH', 'is_default' => true])->id;
        $lines = [['product_id' => $productId, 'line_classification' => 'inventory', 'warehouse_id' => $warehouseId, 'description' => 'Stock', 'quantity' => 1, 'unit_price' => 100]];

        $draft = $this->postJson('/api/purchase/bills', $this->vendorBillPayload(['is_taxable' => false, 'lines' => $lines]), $ctx['headers'])->assertStatus(201)->json('data');
        $posted = $this->postJson('/api/purchase/bills', $this->vendorBillPayload(['is_taxable' => false, 'lines' => $lines]), $ctx['headers'])->assertStatus(201)->json('data');
        // Set status langsung agar test fokus ke filter list, lepas dari aturan posting/warehouse.
        DB::connection('tenant')->table('vendor_bills')->where('id', $posted['id'])->update(['status' => 'posted']);

        // Satu status difilter server-side sebelum pagination.
        $this->getJson('/api/purchase/bills?page=1&per_page=25&status=draft', $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $draft['id']);

        // Multi status comma-separated mengembalikan union keduanya.
        $ids = collect($this->getJson('/api/purchase/bills?page=1&per_page=25&status=draft,posted', $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.total', 2)
            ->json('data.data'))->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$draft['id'], $posted['id']])->sort()->values()->all(), $ids);
    }

    public function test_permission_denied_for_viewer(): void
    {
        $ctx = $this->setUpTenant('viewer');
        $this->postJson('/api/purchase/bills', $this->vendorBillPayload(), $ctx['headers'])->assertStatus(403);
    }

    public function test_deleting_posted_bill_returns_receipt_and_order_to_received(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings(interim: true);
        $this->patchJson('/api/settings/company/accounting', ['transaction_edit_mode' => 'open'], $ctx['headers'])->assertOk();
        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(['is_taxable' => false]), $ctx['headers'])->assertStatus(201)->json('data');
        $receipt = $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/receive', [], $ctx['headers'])->assertOk();
        $bill = $this->postJson('/api/purchase/bills/from-goods-receipt/'.$receipt['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])->assertOk();
        $this->assertSame('billed', PurchaseOrder::query()->find($order['id'])->status);

        $this->deleteJson('/api/purchase/bills/'.$bill['id'], ['reason' => 'salah'], $ctx['headers'])->assertOk();

        $this->assertSame('received', PurchaseOrder::query()->find($order['id'])->status);
        $this->assertSame('received', GoodsReceipt::query()->find($receipt['id'])->status);

        $this->deleteJson('/api/purchase/goods-receipts/'.$receipt['id'], ['reason' => 'salah'], $ctx['headers'])->assertOk();
        $this->assertSame('confirmed', PurchaseOrder::query()->find($order['id'])->status);
    }

    public function test_voiding_draft_bill_does_not_touch_progress_of_another_posted_bill(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings(interim: true);
        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload([
            'is_taxable' => false,
            'lines' => [['product_id' => $this->defaultStockProductId, 'description' => 'Stock', 'quantity' => 4, 'unit_id' => $this->defaultUnitId, 'unit_price' => 80, 'warehouse_id' => $this->defaultWarehouseId]],
        ]), $ctx['headers'])->assertStatus(201)->json('data');
        $receipt = $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/receive', [], $ctx['headers'])->assertOk();
        $lineId = $receipt['lines'][0]['id'];
        $posted = $this->postJson('/api/purchase/bills/from-goods-receipt/'.$receipt['id'], ['lines' => [['goods_receipt_line_id' => $lineId, 'quantity' => 2]]], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/bills/'.$posted['id'].'/post', [], $ctx['headers'])->assertOk();
        $draft = $this->postJson('/api/purchase/bills/from-goods-receipt/'.$receipt['id'], ['lines' => [['goods_receipt_line_id' => $lineId, 'quantity' => 1]]], $ctx['headers'])->assertStatus(201)->json('data');

        $this->patchJson('/api/purchase/bills/'.$draft['id'].'/void', ['reason' => 'batal'], $ctx['headers'])->assertOk();

        $this->assertSame(2.0, (float) GoodsReceiptLine::query()->findOrFail($lineId)->billed_quantity);
    }

    public function test_bill_from_receipt_without_purchase_order_is_draft_with_manual_price(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings(interim: true);
        CompanyAccountingSetting::query()->where('company_id', $ctx['company']->id)->update([
            'transaction_workflow_mode' => 'simple_auto_post',
            'auto_post_transactions' => true,
            'approval_enabled' => false,
        ]);
        // Penerimaan tanpa PO dinilai dengan rata-rata persediaan yang sudah ada.
        StockBalance::query()->create([
            'product_id' => $this->defaultStockProductId,
            'warehouse_id' => $this->defaultWarehouseId,
            'quantity_on_hand' => 10,
            'quantity_available' => 10,
            'average_cost' => 120,
            'total_value' => 1200,
        ]);
        $receipt = $this->postJson('/api/purchase/goods-receipts', $this->goodsReceiptPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        if ($receipt['status'] !== 'received') {
            $this->patchJson('/api/purchase/goods-receipts/'.$receipt['id'].'/receive', [], $ctx['headers'])->assertOk();
        }

        // Tanpa Pesanan Pembelian tidak ada sumber harga: tagihan tetap draft dan harga 0 sampai diisi.
        $bill = $this->postJson('/api/purchase/bills/from-goods-receipt/'.$receipt['id'], [], $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.goods_receipt_id', $receipt['id'])
            ->assertJsonPath('data.lines.0.quantity', 2)
            ->assertJsonPath('data.lines.0.unit_price', 0)
            ->json('data');

        $this->patchJson('/api/purchase/bills/'.$bill['id'], [
            'lines' => [['goods_receipt_line_id' => $bill['lines'][0]['goods_receipt_line_id'], 'product_id' => $bill['lines'][0]['product_id'], 'description' => 'Office chair', 'quantity' => 2, 'unit_id' => $bill['lines'][0]['unit_id'], 'warehouse_id' => $bill['lines'][0]['warehouse_id'], 'unit_price' => 150]],
        ], $ctx['headers'])->assertOk();
        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])
            ->assertOk()
            ->assertJsonPath('data.grand_total', 300);
    }
}
