<?php

namespace Tests\Feature\Sales;

use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\Sales\Models\SalesOrder;
use Illuminate\Testing\TestResponse;

/** Barang satu pesanan hanya boleh keluar sekali: lewat pengiriman, atau lewat faktur langsung. */
class SalesOrderMovementGuardTest extends SalesTestCase
{
    /** @var array<string,string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->headers = $this->setUpTenant()['headers'];
        foreach (['sales.accounts_receivable' => 'asset', 'sales.revenue' => 'revenue', 'sales.tax_output' => 'liability'] as $key => $type) {
            $account = ChartOfAccount::query()->create(['account_code' => $key, 'account_name' => $key, 'account_type' => $type, 'normal_balance' => $type === 'asset' ? 'debit' : 'credit', 'is_active' => true]);
            AccountMapping::query()->updateOrCreate(['mapping_key' => $key], ['module' => 'sales', 'account_id' => $account->id, 'is_required' => true, 'is_active' => true]);
        }
    }

    public function test_order_with_a_delivery_can_only_be_invoiced_from_the_delivery(): void
    {
        $order = $this->order();
        $proforma = $this->send('proformas/from-sales-order/'.$order['id'])->assertStatus(201)->json('data');
        $this->assertSame([2.0], $this->offered('sales.invoices', 'sales_order'));
        $delivery = $this->send('delivery-orders/from-sales-order/'.$order['id'])->assertStatus(201)->json('data');

        foreach (['from-sales-order/'.$order['id'], 'from-proforma/'.$proforma['id']] as $path) {
            $this->send('invoices/'.$path)->assertStatus(422)->assertJsonPath('code', 'ORDER_ALREADY_HAS_MOVEMENT')
                ->assertJsonFragment(['message' => "Pesanan ini sudah punya Pengiriman Barang ({$delivery['delivery_number']}). Buat fakturnya dari Pengiriman Barang setelah barangnya dikonfirmasi terima, supaya stok tidak tercatat dua kali."]);
        }
        $this->assertSame([], $this->offered('sales.invoices', 'sales_order'));
        $this->getJson('/api/sales/orders/'.$order['id'], $this->headers)->assertJsonPath('data.can_invoice_directly', false)->assertJsonPath('data.can_deliver', false);
        $this->assertSame([], $this->offered('sales.delivery-orders', 'sales_order'));

        $this->act("delivery-orders/{$delivery['id']}/deliver")->assertOk();
        $invoice = $this->send('invoices/from-delivery-order/'.$delivery['id'])->assertStatus(201)->json('data');
        $this->act("invoices/{$invoice['id']}/post")->assertOk();
        $this->assertSame('invoiced', SalesOrder::query()->findOrFail($order['id'])->status);
    }

    public function test_goods_invoiced_directly_cannot_be_delivered_again(): void
    {
        $order = $this->order();
        $early = $this->send('delivery-orders/from-sales-order/'.$order['id'])->json('data');
        $this->act("delivery-orders/{$early['id']}/cancel", ['reason' => 'batal'])->assertOk();
        $invoice = $this->send('invoices/from-sales-order/'.$order['id'])->assertStatus(201)->json('data');
        $late = $this->send('delivery-orders/from-sales-order/'.$order['id'])->assertStatus(201)->json('data');

        $this->act("invoices/{$invoice['id']}/post")->assertStatus(422)->assertJsonPath('code', 'ORDER_ALREADY_HAS_MOVEMENT');
        $this->act("delivery-orders/{$late['id']}/cancel", ['reason' => 'batal'])->assertOk();
        $this->act("invoices/{$invoice['id']}/post")->assertOk();

        $this->send('delivery-orders/from-sales-order/'.$order['id'])->assertStatus(422)->assertJsonPath('code', 'ORDER_ALREADY_BILLED_DIRECTLY');
        $this->assertSame([], $this->offered('sales.delivery-orders', 'sales_order'));
        $this->getJson('/api/sales/orders/'.$order['id'], $this->headers)->assertJsonPath('data.can_deliver', false);
    }

    /** Dulu faktur dari Faktur Sementara tidak tercatat di pesanannya, sehingga pesanan bisa difaktur sekali lagi. */
    public function test_order_invoiced_through_a_proforma_is_invoiced_once(): void
    {
        $order = $this->order();
        $proforma = $this->send('proformas/from-sales-order/'.$order['id'])->json('data');
        $invoice = $this->send('invoices/from-proforma/'.$proforma['id'])->assertStatus(201)->assertJsonPath('data.sales_order_id', $order['id'])->json('data');
        $this->act("invoices/{$invoice['id']}/post")->assertOk();

        $this->assertSame('invoiced', SalesOrder::query()->findOrFail($order['id'])->status);
        $this->send('invoices/from-sales-order/'.$order['id'])->assertStatus(422);
        $this->send('delivery-orders/from-sales-order/'.$order['id'])->assertStatus(422)->assertJsonPath('code', 'ORDER_ALREADY_BILLED_DIRECTLY');
    }

    /** @return array<string,mixed> */
    private function order(): array
    {
        $order = $this->send('orders', ['customer_id' => $this->createCustomer(), 'order_date' => '2026-05-20', 'lines' => [['description' => 'Barang', 'quantity' => 2, 'unit_price' => 100]]])->assertStatus(201)->json('data');
        $this->act("orders/{$order['id']}/approve");
        $this->act("orders/{$order['id']}/confirm");

        return $order;
    }

    /** @return array<int,float> jumlah yang ditawarkan di "Ambil dari Dokumen" */
    private function offered(string $target, string $source): array
    {
        $documents = $this->getJson("/api/sales/source-documents?target_type={$target}&source_type={$source}", $this->headers)->assertOk()->json('data.data');

        return collect($documents)->pluck('lines')->flatten(1)->map(fn (array $line): float => (float) $line['quantity'])->all();
    }

    private function send(string $path, array $data = []): TestResponse
    {
        return $this->postJson('/api/sales/'.$path, $data, $this->headers);
    }

    private function act(string $path, array $data = []): TestResponse
    {
        return $this->patchJson('/api/sales/'.$path, $data, $this->headers);
    }
}
