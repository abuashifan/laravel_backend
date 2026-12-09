<?php

namespace Tests\Feature\Sales;

use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesQuotation;

/**
 * Penawaran, Pesanan Penjualan, dan Faktur Sementara tidak punya efek pembukuan:
 * boleh dihapus permanen selama tidak ada dokumen turunan yang masih berlaku.
 */
class DeleteUnusedSalesDocumentsTest extends SalesTestCase
{
    public function test_draft_and_cancelled_quotation_can_be_deleted_permanently(): void
    {
        $ctx = $this->setUpTenant();
        $draft = $this->postJson('/api/sales/quotations', $this->quotationPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $cancelled = $this->postJson('/api/sales/quotations', $this->quotationPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/quotations/'.$cancelled['id'].'/cancel', ['reason' => 'salah'], $ctx['headers'])->assertOk();

        $this->deleteJson('/api/sales/quotations/'.$draft['id'], [], $ctx['headers'])->assertOk();
        $this->deleteJson('/api/sales/quotations/'.$cancelled['id'], [], $ctx['headers'])->assertOk();

        $this->assertSame(0, SalesQuotation::query()->count());
        $this->assertDatabaseCount('sales_quotation_lines', 0, 'tenant');
    }

    public function test_quotation_turned_into_order_cannot_be_deleted_until_order_is_gone(): void
    {
        $ctx = $this->setUpTenant();
        $quotation = $this->postJson('/api/sales/quotations', $this->quotationPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $order = $this->postJson('/api/sales/orders/from-quotation/'.$quotation['id'], [], $ctx['headers'])->assertStatus(201)->json('data');

        $this->deleteJson('/api/sales/quotations/'.$quotation['id'], [], $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'TRANSACTION_LOCKED');

        $this->patchJson('/api/settings/company/accounting', ['transaction_edit_mode' => 'open'], $ctx['headers'])->assertOk();
        $this->deleteJson('/api/sales/quotations/'.$quotation['id'], [], $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'TRANSACTION_HAS_DEPENDENCY');

        $this->deleteJson('/api/sales/orders/'.$order['id'], [], $ctx['headers'])->assertOk();
        $this->deleteJson('/api/sales/quotations/'.$quotation['id'], [], $ctx['headers'])->assertOk();
        $this->assertSame(0, SalesOrder::query()->count());
    }

    public function test_deleting_the_order_makes_the_quotation_convertible_again(): void
    {
        $ctx = $this->setUpTenant();
        $quotation = $this->postJson('/api/sales/quotations', $this->quotationPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $order = $this->postJson('/api/sales/orders/from-quotation/'.$quotation['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->assertSame('converted', SalesQuotation::query()->find($quotation['id'])->status);

        $this->patchJson('/api/settings/company/accounting', ['transaction_edit_mode' => 'open'], $ctx['headers'])->assertOk();
        $this->deleteJson('/api/sales/orders/'.$order['id'], [], $ctx['headers'])->assertOk();

        $this->assertSame('approved', SalesQuotation::query()->find($quotation['id'])->status);
        $this->postJson('/api/sales/orders/from-quotation/'.$quotation['id'], [], $ctx['headers'])->assertStatus(201);
    }

    public function test_order_with_delivery_cannot_be_deleted_in_open_mode(): void
    {
        $ctx = $this->setUpTenant();
        $this->patchJson('/api/settings/company/accounting', ['transaction_edit_mode' => 'open'], $ctx['headers'])->assertOk();
        $quotation = $this->postJson('/api/sales/quotations', $this->quotationPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $order = $this->postJson('/api/sales/orders/from-quotation/'.$quotation['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order['id'], [], $ctx['headers'])->assertStatus(201);

        $this->deleteJson('/api/sales/orders/'.$order['id'], [], $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'TRANSACTION_HAS_DEPENDENCY');
        $this->assertSame(1, SalesOrder::query()->count());
    }

    public function test_draft_proforma_can_be_deleted(): void
    {
        $ctx = $this->setUpTenant();
        $proforma = $this->postJson('/api/sales/proformas', [
            'customer_id' => $this->createCustomer(),
            'proforma_date' => '2026-05-20',
            'lines' => [['description' => 'Service', 'quantity' => 2, 'unit_price' => 100, 'tax_rate' => 11]],
        ], $ctx['headers'])->assertStatus(201)->json('data');

        $this->deleteJson('/api/sales/proformas/'.$proforma['id'], [], $ctx['headers'])->assertOk();
        $this->assertDatabaseCount('proforma_invoices', 0, 'tenant');
    }
}
