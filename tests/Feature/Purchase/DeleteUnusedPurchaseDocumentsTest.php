<?php

namespace Tests\Feature\Purchase;

use App\Modules\Purchase\Models\PurchaseOrder;
use App\Modules\Purchase\Models\PurchaseRequest;

/**
 * Permintaan dan Pesanan Pembelian tidak punya efek pembukuan: boleh dihapus permanen
 * selama tidak ada dokumen turunan yang masih berlaku.
 */
class DeleteUnusedPurchaseDocumentsTest extends PurchaseTestCase
{
    public function test_draft_purchase_request_can_be_deleted(): void
    {
        $ctx = $this->setUpTenant();
        $request = $this->postJson('/api/purchase/requests', $this->purchaseRequestPayload(), $ctx['headers'])->assertStatus(201)->json('data');

        $this->deleteJson('/api/purchase/requests/'.$request['id'], [], $ctx['headers'])->assertOk();
        $this->assertSame(0, PurchaseRequest::query()->count());
    }

    public function test_request_with_order_cannot_be_deleted_until_order_is_deleted(): void
    {
        $ctx = $this->setUpTenant();
        $this->patchJson('/api/settings/company/accounting', ['transaction_edit_mode' => 'open'], $ctx['headers'])->assertOk();
        $request = $this->postJson('/api/purchase/requests', $this->purchaseRequestPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/requests/'.$request['id'].'/submit', [], $ctx['headers'])->assertOk();
        $this->patchJson('/api/purchase/requests/'.$request['id'].'/approve', [], $ctx['headers'])->assertOk();
        $order = $this->postJson('/api/purchase/orders/from-request/'.$request['id'], ['vendor_id' => $this->createVendor()], $ctx['headers'])->assertStatus(201)->json('data');

        $this->deleteJson('/api/purchase/requests/'.$request['id'], [], $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'TRANSACTION_HAS_DEPENDENCY');

        $this->deleteJson('/api/purchase/orders/'.$order['id'], [], $ctx['headers'])->assertOk();
        $this->deleteJson('/api/purchase/requests/'.$request['id'], [], $ctx['headers'])->assertOk();
        $this->assertSame(0, PurchaseOrder::query()->count());
    }

    public function test_deleting_the_order_makes_the_request_convertible_again(): void
    {
        $ctx = $this->setUpTenant();
        $request = $this->postJson('/api/purchase/requests', $this->purchaseRequestPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/requests/'.$request['id'].'/submit', [], $ctx['headers'])->assertOk();
        $this->patchJson('/api/purchase/requests/'.$request['id'].'/approve', [], $ctx['headers'])->assertOk();
        $vendor = $this->createVendor();
        $order = $this->postJson('/api/purchase/orders/from-request/'.$request['id'], ['vendor_id' => $vendor], $ctx['headers'])->assertStatus(201)->json('data');
        $this->assertSame('converted', PurchaseRequest::query()->find($request['id'])->status);

        $this->deleteJson('/api/purchase/orders/'.$order['id'], [], $ctx['headers'])->assertOk();

        $this->assertSame('approved', PurchaseRequest::query()->find($request['id'])->status);
        $this->postJson('/api/purchase/orders/from-request/'.$request['id'], ['vendor_id' => $vendor], $ctx['headers'])->assertStatus(201);
    }

    public function test_confirmed_order_is_locked_in_lock_mode(): void
    {
        $ctx = $this->setUpTenant();
        $order = $this->postJson('/api/purchase/orders', $this->purchaseOrderPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/orders/'.$order['id'].'/approve', [], $ctx['headers'])->assertOk();
        $this->patchJson('/api/purchase/orders/'.$order['id'].'/confirm', [], $ctx['headers'])->assertOk();

        $this->deleteJson('/api/purchase/orders/'.$order['id'], [], $ctx['headers'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'TRANSACTION_LOCKED');

        $this->patchJson('/api/purchase/orders/'.$order['id'].'/cancel', ['reason' => 'batal'], $ctx['headers'])->assertOk();
        $this->deleteJson('/api/purchase/orders/'.$order['id'], [], $ctx['headers'])->assertOk();
    }
}
