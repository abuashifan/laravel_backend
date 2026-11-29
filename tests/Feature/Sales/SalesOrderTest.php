<?php

namespace Tests\Feature\Sales;

use App\Modules\Inventory\Models\StockMovement;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\PaymentTerm;
use App\Modules\Sales\Models\CustomerDeposit;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesQuotation;
use App\Shared\Models\CompanyAccountingSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SalesOrderTest extends SalesTestCase
{
    public function test_can_create_sales_order_directly(): void
    {
        $ctx = $this->setUpTenant();

        $this->postJson('/api/sales/orders', $this->orderPayload(), $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.grand_total', 222);

        $this->assertDatabaseCount('sales_orders', 1, 'tenant');
        $this->assertDatabaseCount('sales_order_lines', 1, 'tenant');
    }

    public function test_can_create_sales_order_with_payment_term(): void
    {
        $ctx = $this->setUpTenant();
        $term = PaymentTerm::query()->create([
            'code' => 'NET30',
            'name' => 'Net 30',
            'days' => 30,
            'is_custom' => true,
            'is_active' => true,
        ]);

        $order = $this->postJson('/api/sales/orders', $this->orderPayload([
            'payment_term_id' => $term->id,
        ]), $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.payment_term_id', $term->id)
            ->assertJsonPath('data.payment_term.name', 'Net 30')
            ->json('data');

        $this->getJson('/api/sales/orders/'.$order['id'], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.payment_term_id', $term->id)
            ->assertJsonPath('data.payment_term.name', 'Net 30');
    }

    public function test_create_sales_order_rejects_inactive_payment_term(): void
    {
        $ctx = $this->setUpTenant();
        $term = PaymentTerm::query()->create([
            'code' => 'OLD30',
            'name' => 'Old Net 30',
            'days' => 30,
            'is_custom' => true,
            'is_active' => false,
        ]);

        $this->postJson('/api/sales/orders', $this->orderPayload([
            'payment_term_id' => $term->id,
        ]), $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'PAYMENT_TERM_NOT_VALID');
    }

    public function test_can_create_sales_order_from_quotation(): void
    {
        $ctx = $this->setUpTenant();
        $quotation = $this->postJson('/api/sales/quotations', $this->quotationPayload([
            'header_discount_type' => 'percent',
            'header_discount_value' => 10,
        ]), $ctx['headers'])->assertStatus(201)->json('data');

        $this->postJson('/api/sales/orders/from-quotation/'.$quotation['id'], [], $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.quotation_id', $quotation['id'])
            ->assertJsonPath('data.header_discount_type', 'percent')
            ->assertJsonPath('data.header_discount_amount', 20);

        $this->assertSame('converted', SalesQuotation::query()->find($quotation['id'])->status);
    }

    public function test_copies_quotation_lines_and_discounts(): void
    {
        $ctx = $this->setUpTenant();
        $quotation = $this->postJson('/api/sales/quotations', $this->quotationPayload([
            'lines' => [[
                'description' => 'Discounted line',
                'quantity' => 2,
                'unit_price' => 100,
                'discount_type' => 'fixed_amount',
                'discount_value' => 30,
            ]],
        ]), $ctx['headers'])->assertStatus(201)->json('data');

        $order = $this->postJson('/api/sales/orders/from-quotation/'.$quotation['id'], [], $ctx['headers'])
            ->assertStatus(201)
            ->json('data');

        $this->assertSame(30, (int) $order['lines'][0]['discount_amount']);
        $this->assertNotNull($order['lines'][0]['quotation_line_id']);
    }

    public function test_source_document_picker_lists_sent_quotations_until_converted(): void
    {
        $ctx = $this->setUpTenant();
        $quotation = $this->postJson('/api/sales/quotations', $this->quotationPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $query = '/api/sales/source-documents?target_type=sales.orders&source_type=sales_quotation';

        // Draft belum bisa diambil; setelah dikirim muncul di daftar (bentuk data.data[]).
        $this->assertCount(0, $this->getJson($query, $ctx['headers'])->assertOk()->json('data.data'));
        $this->patchJson('/api/sales/quotations/'.$quotation['id'].'/send', [], $ctx['headers'])->assertStatus(200);
        $listed = $this->getJson($query, $ctx['headers'])->assertOk()->json('data.data');
        $this->assertCount(1, $listed);
        $this->assertNotEmpty($listed[0]['lines']);

        $this->postJson('/api/sales/orders/from-quotation/'.$quotation['id'], [], $ctx['headers'])->assertStatus(201);
        $this->assertCount(0, $this->getJson($query, $ctx['headers'])->assertOk()->json('data.data'));
    }

    public function test_quotation_id_nullable_and_down_payment_false_works(): void
    {
        $ctx = $this->setUpTenant();

        $order = $this->postJson('/api/sales/orders', $this->orderPayload([
            'quotation_id' => null,
            'has_down_payment' => false,
        ]), $ctx['headers'])->assertStatus(201)->json('data');

        $this->assertNull($order['quotation_id']);
        $this->assertFalse((bool) $order['has_down_payment']);
    }

    public function test_has_down_payment_true_without_deposit_payload_works(): void
    {
        $ctx = $this->setUpTenant();

        $this->postJson('/api/sales/orders', $this->orderPayload([
            'has_down_payment' => true,
        ]), $ctx['headers'])->assertStatus(201)->assertJsonPath('data.has_down_payment', true);

        $this->assertDatabaseCount('customer_deposits', 0, 'tenant');
    }

    public function test_has_down_payment_true_with_deposit_payload_creates_customer_deposit(): void
    {
        $ctx = $this->setUpTenant();
        $cash = $this->cashBankAccount();

        $order = $this->postJson('/api/sales/orders', $this->orderPayload([
            'has_down_payment' => true,
            'down_payment' => [
                'deposit_date' => '2026-05-20',
                'cash_bank_account_id' => $cash,
                'amount' => 50,
                'notes' => 'DP awal',
            ],
        ]), $ctx['headers'])->assertStatus(201)->json('data');

        $this->assertDatabaseHas('customer_deposits', [
            'sales_order_id' => $order['id'],
            'customer_id' => $order['customer_id'],
            'status' => 'draft',
        ], 'tenant');
    }

    public function test_customer_deposit_does_not_live_as_direct_sales_order_payment_field(): void
    {
        $ctx = $this->setUpTenant();
        $cash = $this->cashBankAccount();
        $this->postJson('/api/sales/orders', $this->orderPayload([
            'has_down_payment' => true,
            'down_payment' => [
                'deposit_date' => '2026-05-20',
                'cash_bank_account_id' => $cash,
                'amount' => 50,
            ],
        ]), $ctx['headers'])->assertStatus(201);

        $this->assertTrue(Schema::connection('tenant')->hasTable('customer_deposits'));
        $this->assertFalse(Schema::connection('tenant')->hasColumn('sales_orders', 'down_payment_amount'));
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

    public function test_sales_order_does_not_create_ar_journal_or_stock_movement(): void
    {
        $ctx = $this->setUpTenant();
        $this->postJson('/api/sales/orders', $this->orderPayload(), $ctx['headers'])->assertStatus(201);

        $this->assertSame(0, DB::connection('tenant')->table('journal_entries')->count());
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_confirm_and_cancel_sales_order(): void
    {
        $ctx = $this->setUpTenant();

        $confirmed = $this->postJson('/api/sales/orders', $this->orderPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/orders/'.$confirmed['id'].'/confirm', [], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'confirmed');

        $cancelled = $this->postJson('/api/sales/orders', $this->orderPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/orders/'.$cancelled['id'].'/cancel', ['reason' => 'Customer cancelled'], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled');
    }

    public function test_simple_auto_post_without_approval_creates_sales_order_already_confirmed(): void
    {
        $ctx = $this->setUpTenant();
        CompanyAccountingSetting::query()->where('company_id', $ctx['company']->id)->update([
            'transaction_workflow_mode' => 'simple_auto_post',
            'auto_post_transactions' => true,
            'approval_enabled' => false,
        ]);

        $order = $this->postJson('/api/sales/orders', $this->orderPayload(), $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'confirmed')
            ->json('data');
        $this->assertNotNull($order['approved_by']);
        $this->assertNotNull($order['confirmed_by']);
        $this->assertNotNull($order['confirmed_at']);

        // Masih bisa diedit karena belum ada dokumen turunan, lalu langsung bisa dikirim.
        $this->getJson('/api/sales/orders/'.$order['id'], $ctx['headers'])->assertJsonPath('data.is_editable', true);
        $this->patchJson('/api/sales/orders/'.$order['id'], $this->orderPayload([
            'customer_id' => $order['customer_id'],
            'lines' => [['description' => 'Corrected', 'quantity' => 1, 'unit_price' => 10]],
        ]), $ctx['headers'])->assertStatus(200)->assertJsonPath('data.status', 'confirmed');
        $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201);
    }

    public function test_sales_order_from_quotation_is_confirmed_in_simple_mode(): void
    {
        $ctx = $this->setUpTenant();
        CompanyAccountingSetting::query()->where('company_id', $ctx['company']->id)->update([
            'transaction_workflow_mode' => 'simple_auto_post',
            'auto_post_transactions' => true,
            'approval_enabled' => false,
        ]);
        $quotation = $this->postJson('/api/sales/quotations', [
            'customer_id' => $this->createCustomer(),
            'quotation_date' => '2026-05-20',
            'lines' => [['description' => 'Item', 'quantity' => 1, 'unit_price' => 100]],
        ], $ctx['headers'])->assertStatus(201)->assertJsonPath('data.status', 'approved')->json('data');

        $this->postJson('/api/sales/orders/from-quotation/'.$quotation['id'], [], $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'confirmed');
    }

    public function test_sales_order_stays_draft_when_approval_is_enabled_even_in_simple_mode(): void
    {
        $ctx = $this->setUpTenant();
        CompanyAccountingSetting::query()->where('company_id', $ctx['company']->id)->update([
            'transaction_workflow_mode' => 'simple_auto_post',
            'auto_post_transactions' => true,
            'approval_enabled' => true,
        ]);

        $this->postJson('/api/sales/orders', $this->orderPayload(), $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.confirmed_by', null);
    }

    public function test_confirmed_sales_order_can_be_edited_until_it_has_downstream_documents(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->postJson('/api/sales/orders', $this->orderPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/orders/'.$order['id'].'/confirm', [], $ctx['headers'])->assertStatus(200);

        $this->getJson('/api/sales/orders/'.$order['id'], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.is_editable', true);

        $this->patchJson('/api/sales/orders/'.$order['id'], $this->orderPayload([
            'customer_id' => $order['customer_id'],
            'lines' => [['description' => 'Corrected', 'quantity' => 3, 'unit_price' => 50]],
        ]), $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.revision_no', 2)
            ->assertJsonPath('data.lines.0.description', 'Corrected')
            ->assertJsonPath('data.is_editable', true);

        // Setelah ada pengiriman bertaut, baris pesanan dirujuk dokumen lain sehingga tidak boleh dibuat ulang.
        $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201);

        $this->getJson('/api/sales/orders/'.$order['id'], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.is_editable', false);
        $this->patchJson('/api/sales/orders/'.$order['id'], $this->orderPayload([
            'customer_id' => $order['customer_id'],
        ]), $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'SALES_ORDER_HAS_DOWNSTREAM_DOCUMENTS');
    }

    public function test_confirmed_sales_order_with_proforma_is_not_editable(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->postJson('/api/sales/orders', $this->orderPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/orders/'.$order['id'].'/confirm', [], $ctx['headers'])->assertStatus(200);
        $this->postJson('/api/sales/proformas/from-sales-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201);

        $this->patchJson('/api/sales/orders/'.$order['id'], $this->orderPayload(['customer_id' => $order['customer_id']]), $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'SALES_ORDER_HAS_DOWNSTREAM_DOCUMENTS');
    }

    public function test_cancelled_sales_order_is_still_not_editable(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->postJson('/api/sales/orders', $this->orderPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/orders/'.$order['id'].'/cancel', ['reason' => 'Customer cancelled'], $ctx['headers'])->assertStatus(200);

        $this->patchJson('/api/sales/orders/'.$order['id'], $this->orderPayload(['customer_id' => $order['customer_id']]), $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'SALES_ORDER_NOT_EDITABLE');
    }

    public function test_tenant_isolation(): void
    {
        $ctxA = $this->setUpTenant();
        $this->postJson('/api/sales/orders', $this->orderPayload(), $ctxA['headers'])->assertStatus(201);

        $ctxB = $this->setUpTenant();
        $this->assertSame(0, SalesOrder::query()->count());
        $this->assertSame(0, CustomerDeposit::query()->count());

        $this->getJson('/api/sales/orders', $ctxB['headers'])
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    public function test_permission_denied_for_viewer(): void
    {
        $ctx = $this->setUpTenant('viewer');

        $this->postJson('/api/sales/orders', $this->orderPayload(), $ctx['headers'])
            ->assertStatus(403);
    }

    private function orderPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'customer_id' => $this->createCustomer(),
            'order_date' => '2026-05-20',
            'has_down_payment' => false,
            'is_taxable' => true,
            'tax_included' => false,
            'lines' => [
                [
                    'description' => 'Implementation service',
                    'quantity' => 2,
                    'unit_price' => 100,
                    'tax_rate' => 11,
                ],
            ],
        ], $overrides);
    }
}
