<?php

namespace Tests\Feature\Sales;

use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Sales\Models\SalesReturnLine;
use App\Shared\Models\FiscalYear;

class SalesReturnTest extends SalesTestCase
{
    public function test_create_return_from_invoice(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedMappings();
        $invoice = $this->postedInvoice($ctx);

        $this->postJson('/api/sales/returns/from-invoice/'.$invoice['id'], [], $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.sales_invoice_id', $invoice['id'])
            ->assertJsonPath('data.grand_total', 100);
    }

    public function test_create_return_from_delivery_order_if_allowed(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->postJson('/api/sales/orders', ['customer_id' => $this->createCustomer(), 'order_date' => '2026-05-20', 'lines' => [['description' => 'Goods', 'quantity' => 1, 'unit_price' => 100]]], $ctx['headers'])->assertStatus(201)->json('data');
        $delivery = $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201)->json('data');

        // Pengiriman yang belum dikirim belum bisa diretur.
        $this->postJson('/api/sales/returns/from-delivery-order/'.$delivery['id'], [], $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'RETURN_SOURCE_NOT_POSTED');

        $this->patchJson('/api/sales/delivery-orders/'.$delivery['id'].'/deliver', [], $ctx['headers'])->assertOk();
        $this->postJson('/api/sales/returns/from-delivery-order/'.$delivery['id'], [], $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.delivery_order_id', $delivery['id']);
    }

    public function test_cannot_return_more_than_invoiced_quantity(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedMappings();
        $invoice = $this->postedInvoice($ctx);

        $this->postJson('/api/sales/returns', [
            'return_date' => '2026-05-20',
            'customer_id' => $invoice['customer_id'],
            'sales_invoice_id' => $invoice['id'],
            'lines' => [[
                'sales_invoice_line_id' => $invoice['lines'][0]['id'],
                'description' => 'Service',
                'quantity' => 2,
                'unit_price' => 100,
            ]],
        ], $ctx['headers'])->assertStatus(422);
    }

    /**
     * `product_id` dkk. dulu tidak ada di StoreSalesReturnRequest, jadi
     * `validated()` membuangnya dan retur yang dibuat langsung lewat API
     * tersimpan tanpa produk -- barisnya ada, product_id NULL. Retur yang
     * dibuat dari faktur tidak terkena karena melewati FormRequest.
     */
    public function test_return_lines_take_product_unit_and_price_from_the_invoice_not_the_client(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedMappings();
        $invoice = $this->postedInvoice($ctx, 4);
        $source = $invoice['lines'][0];

        // Klien mencoba mengirim harga dan deskripsi lain: semuanya diabaikan.
        $return = $this->postJson('/api/sales/returns', [
            'return_date' => '2026-05-20',
            'sales_invoice_id' => $invoice['id'],
            'lines' => [[
                'sales_invoice_line_id' => $source['id'],
                'description' => 'Barang lain',
                'quantity' => 1,
                'unit_price' => 1,
                'discount_amount' => 0,
                'tax_amount' => 0,
                'line_total' => 1,
            ]],
        ], $ctx['headers'])->assertStatus(201)->json('data');

        $line = SalesReturnLine::query()->where('sales_return_id', $return['id'])->firstOrFail();
        $this->assertEquals((float) $source['unit_price'], (float) $line->unit_price);
        $this->assertSame($source['description'], $line->description);
        $this->assertSame((int) $invoice['customer_id'], (int) $return['customer_id']);
        $this->assertSame((int) $invoice['id'], (int) $return['sales_invoice_id']);
        // Satu dari empat barang: nilai retur seperempat dari nilai baris faktur.
        $this->assertEqualsWithDelta((float) $source['line_total'] / (float) $source['quantity'], (float) $return['grand_total'], 0.01);
    }

    public function test_return_without_a_source_document_is_rejected(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedMappings();

        $this->postJson('/api/sales/returns', [
            'return_date' => '2026-05-20',
            'customer_id' => $this->createCustomer(),
            'lines' => [['description' => 'Retur manual', 'quantity' => 1, 'unit_price' => 20000]],
        ], $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'RETURN_SOURCE_REQUIRED');
        $this->assertDatabaseCount('sales_returns', 0, 'tenant');
    }

    public function test_return_from_draft_invoice_is_rejected_and_remaining_quantity_is_offered(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedMappings();
        $draft = $this->postJson('/api/sales/invoices', ['customer_id' => $this->createCustomer(), 'invoice_date' => '2026-05-20', 'lines' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => 100]]], $ctx['headers'])->assertStatus(201)->json('data');
        $this->assertSame('draft', $draft['status']);
        $this->postJson('/api/sales/returns/from-invoice/'.$draft['id'], [], $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'RETURN_SOURCE_NOT_POSTED');

        $invoice = $this->postedInvoice($ctx, 4);
        $first = $this->postJson('/api/sales/returns/from-invoice/'.$invoice['id'], ['lines' => [['sales_invoice_line_id' => $invoice['lines'][0]['id'], 'quantity' => 1]]], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/returns/'.$first['id'].'/post', [], $ctx['headers'])->assertOk();

        // Retur berikutnya otomatis hanya membawa sisa, bukan seluruh jumlah faktur.
        $second = $this->postJson('/api/sales/returns/from-invoice/'.$invoice['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->assertEquals((float) $invoice['lines'][0]['quantity'] - 1, (float) $second['lines'][0]['quantity']);
    }

    public function test_post_return_creates_contra_revenue_ar_journal_and_updates_invoice(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedMappings();
        $invoice = $this->postedInvoice($ctx);
        $return = $this->postJson('/api/sales/returns/from-invoice/'.$invoice['id'], [], $ctx['headers'])->assertStatus(201)->json('data');

        $this->patchJson('/api/sales/returns/'.$return['id'].'/post', [], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'posted');

        $this->assertSame(2, JournalEntry::query()->count());
        $updated = SalesInvoice::query()->find($invoice['id']);
        $this->assertSame(100.0, (float) $updated->returned_amount);
        $this->assertSame(0.0, (float) $updated->balance_due);
    }

    public function test_sales_return_does_not_create_stock_movement_or_update_stock_balance(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedMappings();
        $invoice = $this->postedInvoice($ctx);
        $return = $this->postJson('/api/sales/returns/from-invoice/'.$invoice['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/returns/'.$return['id'].'/post', [], $ctx['headers'])->assertStatus(200);

        $this->assertSame(0, StockMovement::query()->count());
        $this->assertSame(0, StockBalance::query()->count());
    }

    public function test_void_period_lock_permission_and_tenant_isolation(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedMappings();
        $invoice = $this->postedInvoice($ctx);
        $return = $this->postJson('/api/sales/returns/from-invoice/'.$invoice['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/returns/'.$return['id'].'/void', ['reason' => 'Wrong'], $ctx['headers'])->assertStatus(200)->assertJsonPath('data.status', 'void');

        FiscalYear::query()->updateOrCreate(
            ['company_id' => $ctx['company']->id, 'year' => 2026],
            ['start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'closed', 'is_active' => true]
        );
        $locked = $this->postJson('/api/sales/returns/from-invoice/'.$invoice['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/returns/'.$locked['id'].'/post', [], $ctx['headers'])->assertStatus(422);

        $viewer = $this->setUpTenant('viewer');
        $this->postJson('/api/sales/returns', ['return_date' => '2026-05-20', 'customer_id' => 1, 'lines' => [['description' => 'X', 'quantity' => 1, 'unit_price' => 1]]], $viewer['headers'])->assertStatus(403);

        $ctxB = $this->setUpTenant();
        $this->assertSame(0, SalesReturn::query()->count());
    }

    private function postedInvoice(array $ctx, float $quantity = 1): array
    {
        $invoice = $this->postJson('/api/sales/invoices', ['customer_id' => $this->createCustomer(), 'invoice_date' => '2026-05-20', 'lines' => [['description' => 'Service', 'quantity' => $quantity, 'unit_price' => 100]]], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/invoices/'.$invoice['id'].'/post', [], $ctx['headers'])->assertStatus(200);

        return SalesInvoice::query()->with('lines')->find($invoice['id'])->toArray();
    }

    public function test_partial_return_from_invoice_posts_balanced_journal_crediting_receivable(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedMappings();
        $invoice = $this->postedInvoice($ctx);

        $return = $this->postJson('/api/sales/returns/from-invoice/'.$invoice['id'], ['lines' => [['sales_invoice_line_id' => $invoice['lines'][0]['id'], 'quantity' => 1]]], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/returns/'.$return['id'].'/post', [], $ctx['headers'])->assertOk();

        $journal = JournalEntry::query()->where('source_type', 'sales_return')->where('source_id', $return['id'])->firstOrFail();
        $this->assertEquals((float) $journal->lines()->sum('debit'), (float) $journal->lines()->sum('credit'));
        $this->assertEquals((float) $return['grand_total'], (float) $journal->lines()->where('credit', '>', 0)->where('account_id', AccountMapping::query()->where('mapping_key', 'sales.accounts_receivable')->value('account_id'))->sum('credit'));
    }

    private function seedMappings(): void
    {
        $ar = $this->account('1100', 'AR', 'asset', 'debit');
        $revenue = $this->account('4100', 'Revenue', 'revenue', 'credit');
        $salesReturn = $this->account('4200', 'Sales Return', 'revenue', 'debit');
        foreach (['sales.accounts_receivable' => $ar, 'sales.revenue' => $revenue, 'sales.return' => $salesReturn] as $key => $id) {
            AccountMapping::query()->create(['mapping_key' => $key, 'module' => 'sales', 'account_id' => $id, 'is_required' => true, 'is_active' => true]);
        }
    }

    private function account(string $code, string $name, string $type, string $normal): int
    {
        return (int) ChartOfAccount::query()->create(['account_code' => $code, 'account_name' => $name, 'account_type' => $type, 'normal_balance' => $normal, 'is_active' => true])->id;
    }
}
