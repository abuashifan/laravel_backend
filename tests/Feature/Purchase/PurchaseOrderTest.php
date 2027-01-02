<?php

namespace Tests\Feature\Purchase;

use App\Modules\Inventory\Models\StockMovement;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\PaymentTerm;
use App\Modules\Purchase\Models\PurchaseOrder;
use App\Modules\Purchase\Models\PurchaseRequest;
use App\Modules\Purchase\Models\VendorDeposit;
use App\Shared\Models\CompanyAccountingSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PurchaseOrderTest extends PurchaseTestCase
{
    public function test_can_create_purchase_order_directly(): void
    {
        $ctx = $this->setUpTenant();
        $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(), $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.grand_total', 222);

        $this->assertDatabaseCount('purchase_orders', 1, 'tenant');
        $this->assertDatabaseCount('purchase_order_lines', 1, 'tenant');
    }

    public function test_can_create_purchase_order_with_payment_term(): void
    {
        $ctx = $this->setUpTenant();
        $term = PaymentTerm::query()->create([
            'code' => 'NET30',
            'name' => 'Net 30',
            'days' => 30,
            'is_custom' => true,
            'is_active' => true,
        ]);

        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload([
            'payment_term_id' => $term->id,
        ]), $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.payment_term_id', $term->id)
            ->assertJsonPath('data.payment_term.name', 'Net 30')
            ->json('data');

        $this->getJson('/api/purchase/orders/'.$order['id'], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.payment_term_id', $term->id)
            ->assertJsonPath('data.payment_term.name', 'Net 30');
    }

    public function test_create_purchase_order_rejects_inactive_payment_term(): void
    {
        $ctx = $this->setUpTenant();
        $term = PaymentTerm::query()->create([
            'code' => 'OLD30',
            'name' => 'Old Net 30',
            'days' => 30,
            'is_custom' => true,
            'is_active' => false,
        ]);

        $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload([
            'payment_term_id' => $term->id,
        ]), $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'PAYMENT_TERM_NOT_VALID');
    }

    public function test_can_create_purchase_order_from_purchase_request(): void
    {
        $ctx = $this->setUpTenant();
        $request = $this->postJson('/api/purchase/requests', $this->purchaseRequestPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/requests/'.$request['id'].'/submit', [], $ctx['headers'])->assertStatus(200);
        $this->patchJson('/api/purchase/requests/'.$request['id'].'/approve', [], $ctx['headers'])->assertStatus(200);

        $order = $this->postJson('/api/purchase/orders/from-request/'.$request['id'], ['vendor_id' => $this->createVendor()], $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.purchase_request_id', $request['id'])
            ->json('data');

        $this->assertSame('converted', PurchaseRequest::query()->find($request['id'])->status);
        $this->assertNotNull($order['lines'][0]['purchase_request_line_id']);
    }

    public function test_source_document_picker_lists_open_purchase_requests_until_converted(): void
    {
        $ctx = $this->setUpTenant();
        $request = $this->postJson('/api/purchase/requests', $this->purchaseRequestPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/requests/'.$request['id'].'/submit', [], $ctx['headers'])->assertStatus(200);
        $this->patchJson('/api/purchase/requests/'.$request['id'].'/approve', [], $ctx['headers'])->assertStatus(200);

        // Bentuk yang dibaca panel "Ambil dari Dokumen Sebelumnya" di frontend: data.data[] (paginator).
        $query = '/api/purchase/source-documents?target_type=purchase.orders&source_type=purchase_request';
        $listed = $this->getJson($query, $ctx['headers'])->assertOk()->json('data.data');
        $this->assertCount(1, $listed);
        $this->assertSame($request['id'], $listed[0]['id']);
        $this->assertNotEmpty($listed[0]['document_number']);
        $this->assertNotEmpty($listed[0]['lines']);
        // Pencarian nomor tidak peka huruf besar/kecil.
        $this->assertCount(1, $this->getJson($query.'&search='.urlencode(mb_strtolower($listed[0]['document_number'])), $ctx['headers'])->assertOk()->json('data.data'));

        // Tanpa vendor ditolak; dengan vendor PO terbentuk dan Permintaan hilang dari daftar.
        $this->postJson('/api/purchase/orders/from-request/'.$request['id'], [], $ctx['headers'])->assertStatus(422)->assertJsonPath('code', 'VENDOR_REQUIRED');
        $this->postJson('/api/purchase/orders/from-request/'.$request['id'], ['vendor_id' => $this->createVendor()], $ctx['headers'])->assertStatus(201);
        $this->assertCount(0, $this->getJson($query, $ctx['headers'])->assertOk()->json('data.data'));
    }

    public function test_purchase_request_id_nullable_and_down_payment_false_works(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload([
            'purchase_request_id' => null,
            'has_down_payment' => false,
        ]), $ctx['headers'])->assertStatus(201)->json('data');

        $this->assertNull($order['purchase_request_id']);
        $this->assertFalse((bool) $order['has_down_payment']);
    }

    public function test_has_down_payment_true_without_deposit_payload_works(): void
    {
        $ctx = $this->setUpTenant();

        $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload([
            'has_down_payment' => true,
        ]), $ctx['headers'])->assertStatus(201)->assertJsonPath('data.has_down_payment', true);

        $this->assertDatabaseCount('vendor_deposits', 0, 'tenant');
    }

    public function test_has_down_payment_true_with_deposit_payload_creates_vendor_deposit(): void
    {
        $ctx = $this->setUpTenant();
        $cash = $this->cashBankAccount();

        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload([
            'has_down_payment' => true,
            'vendor_deposit' => [
                'deposit_date' => '2026-05-20',
                'cash_bank_account_id' => $cash,
                'amount' => 50,
                'notes' => 'DP vendor',
            ],
        ]), $ctx['headers'])->assertStatus(201)->json('data');

        $this->assertDatabaseHas('vendor_deposits', [
            'purchase_order_id' => $order['id'],
            'vendor_id' => $order['vendor_id'],
            'status' => 'draft',
        ], 'tenant');
    }

    public function test_vendor_deposit_does_not_live_as_direct_purchase_order_payment_field(): void
    {
        $ctx = $this->setUpTenant();
        $cash = $this->cashBankAccount();
        $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload([
            'has_down_payment' => true,
            'vendor_deposit' => [
                'deposit_date' => '2026-05-20',
                'cash_bank_account_id' => $cash,
                'amount' => 50,
            ],
        ]), $ctx['headers'])->assertStatus(201);

        $this->assertTrue(Schema::connection('tenant')->hasTable('vendor_deposits'));
        $this->assertFalse(Schema::connection('tenant')->hasColumn('purchase_orders', 'down_payment_amount'));
    }

    private function cashBankAccount(): int
    {
        return (int) ChartOfAccount::query()->create([
            'account_code' => 'CASH-'.uniqid(),
            'account_name' => 'Cash',
            'account_type' => 'asset',
            'normal_balance' => 'debit',
            'is_cash_bank' => true,
            'is_active' => true,
        ])->id;
    }

    public function test_purchase_order_does_not_create_ap_journal_or_stock_movement(): void
    {
        $ctx = $this->setUpTenant();
        $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(), $ctx['headers'])->assertStatus(201);

        $this->assertSame(0, DB::connection('tenant')->table('journal_entries')->count());
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_discount_percent_and_fixed_work(): void
    {
        $ctx = $this->setUpTenant();

        $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload([
            'is_taxable' => false,
            'header_discount_type' => 'percent',
            'header_discount_value' => 10,
        ]), $ctx['headers'])->assertStatus(201)->assertJsonPath('data.header_discount_amount', 20);

        $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload([
            'is_taxable' => false,
            'lines' => [['description' => 'Line', 'quantity' => 2, 'unit_price' => 100, 'discount_type' => 'fixed_amount', 'discount_value' => 25]],
        ]), $ctx['headers'])->assertStatus(201)->assertJsonPath('data.line_discount_total', 25);
    }

    public function test_confirm_and_cancel_purchase_order(): void
    {
        $ctx = $this->setUpTenant();

        $confirmed = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/orders/'.$confirmed['id'].'/confirm', [], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'confirmed');

        $cancelled = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/orders/'.$cancelled['id'].'/cancel', ['reason' => 'Vendor cancelled'], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled');
    }

    public function test_simple_auto_post_without_approval_creates_purchase_order_already_confirmed(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings(interim: true);
        CompanyAccountingSetting::query()->where('company_id', $ctx['company']->id)->update([
            'transaction_workflow_mode' => 'simple_auto_post',
            'auto_post_transactions' => true,
            'approval_enabled' => false,
        ]);

        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(), $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'confirmed')
            ->json('data');
        $this->assertNotNull($order['approved_by']);
        $this->assertNotNull($order['confirmed_by']);
        $this->assertNotNull($order['confirmed_at']);

        // Masih bisa diedit karena belum ada dokumen turunan, lalu langsung bisa diterima.
        $this->getJson('/api/purchase/orders/'.$order['id'], $ctx['headers'])->assertJsonPath('data.is_editable', true);
        $this->patchJson('/api/purchase/orders/'.$order['id'], $this->purchaseOrderPayload([
            'vendor_id' => $order['vendor_id'],
            'lines' => [['description' => 'Corrected', 'quantity' => 1, 'unit_price' => 10]],
        ]), $ctx['headers'])->assertStatus(200)->assertJsonPath('data.status', 'confirmed');
        $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201);
    }

    public function test_purchase_order_stays_draft_when_approval_is_enabled_even_in_simple_mode(): void
    {
        $ctx = $this->setUpTenant();
        CompanyAccountingSetting::query()->where('company_id', $ctx['company']->id)->update([
            'transaction_workflow_mode' => 'simple_auto_post',
            'auto_post_transactions' => true,
            'approval_enabled' => true,
        ]);

        $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(), $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.confirmed_by', null);
    }

    public function test_confirmed_purchase_order_can_be_edited_until_it_has_downstream_documents(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/orders/'.$order['id'].'/confirm', [], $ctx['headers'])->assertStatus(200);

        $this->getJson('/api/purchase/orders/'.$order['id'], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.is_editable', true);

        $this->patchJson('/api/purchase/orders/'.$order['id'], $this->purchaseOrderPayload([
            'vendor_id' => $order['vendor_id'],
            'lines' => [['description' => 'Corrected', 'quantity' => 3, 'unit_price' => 50]],
        ]), $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.revision_no', 2)
            ->assertJsonPath('data.lines.0.description', 'Corrected')
            ->assertJsonPath('data.is_editable', true);

        // Setelah ada penerimaan barang bertaut, baris pesanan dirujuk dokumen lain sehingga tidak boleh dibuat ulang.
        $this->postJson('/api/purchase/goods-receipts/from-purchase-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201);

        $this->getJson('/api/purchase/orders/'.$order['id'], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.is_editable', false);
        $this->patchJson('/api/purchase/orders/'.$order['id'], $this->purchaseOrderPayload([
            'vendor_id' => $order['vendor_id'],
        ]), $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'PURCHASE_ORDER_HAS_DOWNSTREAM_DOCUMENTS');
    }

    public function test_cancelled_purchase_order_is_still_not_editable(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/orders/'.$order['id'].'/cancel', ['reason' => 'Vendor cancelled'], $ctx['headers'])->assertStatus(200);

        $this->patchJson('/api/purchase/orders/'.$order['id'], $this->purchaseOrderPayload(['vendor_id' => $order['vendor_id']]), $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'PURCHASE_ORDER_NOT_EDITABLE');
    }

    public function test_tenant_isolation(): void
    {
        $ctxA = $this->setUpTenant();
        $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(), $ctxA['headers'])->assertStatus(201);

        $ctxB = $this->setUpTenant();
        $this->assertSame(0, PurchaseOrder::query()->count());
        $this->assertSame(0, VendorDeposit::query()->count());

        $this->getJson('/api/purchase/orders', $ctxB['headers'])
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    public function test_permission_denied_for_viewer(): void
    {
        $ctx = $this->setUpTenant('viewer');

        $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(), $ctx['headers'])->assertStatus(403);
    }
}
