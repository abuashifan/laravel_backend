<?php

namespace Tests\Feature\Sales;

use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\Sales\Models\DeliveryOrder;
use App\Modules\Sales\Models\DeliveryOrderLine;
use App\Modules\Sales\Models\SalesInvoiceLine;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesOrderLine;

/** Dokumen hasil "Ambil dari Dokumen" disimpan lagi dari formulir, yang hanya mengirim isian yang terlihat. */
class SalesSourceLineLinkTest extends SalesTestCase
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

    public function test_saving_delivery_and_invoice_keeps_them_linked_so_an_order_is_invoiced_once(): void
    {
        $quotation = $this->postJson('/api/sales/quotations', $this->quotationPayload(), $this->headers)->assertStatus(201)->json('data');
        $order = $this->postJson('/api/sales/orders/from-quotation/'.$quotation['id'], [], $this->headers)->assertStatus(201)->json('data');
        $order = $this->save('orders', $order);
        $this->assertSame($quotation['lines'][0]['id'], SalesOrderLine::query()->findOrFail($order['lines'][0]['id'])->quotation_line_id);
        $this->patchJson('/api/sales/orders/'.$order['id'].'/confirm', [], $this->headers);

        $delivery = $this->save('delivery-orders', $this->postJson('/api/sales/delivery-orders/from-sales-order/'.$order['id'], [], $this->headers)->assertStatus(201)->json('data'));
        $this->patchJson('/api/sales/delivery-orders/'.$delivery['id'].'/deliver', [], $this->headers)->assertOk();
        $this->assertSame(2.0, (float) SalesOrderLine::query()->firstOrFail()->delivered_quantity);

        $invoice = $this->save('invoices', $this->postJson('/api/sales/invoices/from-delivery-order/'.$delivery['id'], [], $this->headers)->assertStatus(201)->json('data'));
        $this->patchJson('/api/sales/invoices/'.$invoice['id'].'/post', [], $this->headers)->assertOk();

        $this->assertSame('invoiced', DeliveryOrder::query()->firstOrFail()->status);
        $this->assertSame('invoiced', SalesOrder::query()->firstOrFail()->status);
        $line = SalesInvoiceLine::query()->firstOrFail();
        $this->assertSame([$order['lines'][0]['id'], $delivery['lines'][0]['id']], [$line->sales_order_line_id, $line->delivery_order_line_id]);
        $this->assertSame(2.0, (float) DeliveryOrderLine::query()->firstOrFail()->invoiced_quantity);
        $this->postJson('/api/sales/invoices/from-delivery-order/'.$delivery['id'], [], $this->headers)->assertStatus(422);
    }

    /**
     * Keterangan ikut diubah: baris jasa tanpa produk tetap dikenali lewat `id`.
     *
     * @param  array<string,mixed>  $document
     * @return array<string,mixed>
     */
    private function save(string $path, array $document): array
    {
        return $this->patchJson("/api/sales/{$path}/{$document['id']}", [
            'lines' => [['id' => $document['lines'][0]['id'], 'product_id' => null, 'description' => "Jasa {$path}", 'quantity' => 2, 'unit_price' => 100]],
        ], $this->headers)->assertOk()->json('data');
    }
}
