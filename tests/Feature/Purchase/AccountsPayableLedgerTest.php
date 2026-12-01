<?php

namespace Tests\Feature\Purchase;

use Illuminate\Support\Facades\DB;

class AccountsPayableLedgerTest extends PurchaseTestCase
{
    public function test_vendor_bill_payment_deposit_and_return_create_ap_movements_and_reconcile(): void
    {
        $ctx = $this->setUpTenant();
        $accounts = $this->seedPurchaseMappings();
        $vendorId = $this->createVendor();

        $bill = $this->postJson('/api/purchase/bills', $this->vendorBillPayload([
            'vendor_id' => $vendorId,
            'is_taxable' => false,
        ]), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])->assertStatus(200);

        $deposit = $this->postJson('/api/purchase/vendor-deposits', [
            'vendor_id' => $vendorId,
            'deposit_date' => '2026-05-20',
            'cash_bank_account_id' => $accounts['cash'],
            'amount' => 50,
        ], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/vendor-deposits/'.$deposit['id'].'/post', [], $ctx['headers'])->assertStatus(200);
        $this->postJson('/api/purchase/vendor-deposits/'.$deposit['id'].'/allocate-to-bill/'.$bill['id'], ['amount' => 50], $ctx['headers'])->assertStatus(200);

        $payment = $this->postJson('/api/purchase/payments', [
            'vendor_id' => $vendorId,
            'vendor_bill_id' => $bill['id'],
            'payment_date' => '2026-05-20',
            'cash_bank_account_id' => $accounts['cash'],
            'amount' => 50,
        ], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/payments/'.$payment['id'].'/post', [], $ctx['headers'])->assertStatus(200);

        $return = $this->postJson('/api/purchase/returns/from-bill/'.$bill['id'], [
            'lines' => [[
                'vendor_bill_line_id' => $bill['lines'][0]['id'],
                'description' => $bill['lines'][0]['description'],
                'quantity' => 1,
                'unit_price' => 100,
                'tax_amount' => 22,
                'line_total' => 122,
            ]],
        ], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/returns/'.$return['id'].'/post', [], $ctx['headers'])->assertStatus(200);

        $ledger = $this->getJson('/api/purchase/ap/vendors/'.$vendorId.'/ledger', $ctx['headers'])
            ->assertStatus(200)
            ->json('data.movements');

        $this->assertSame(['vendor_bill', 'vendor_deposit_allocation', 'vendor_payment', 'purchase_return'], array_column($ledger, 'document_type'));
        $this->assertSame(0.0, (float) end($ledger)['balance']);

        $this->getJson('/api/purchase/ap/reconciliation', $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.is_reconciled', true)
            ->assertJsonPath('data.subsidiary_balance', 0);
    }

    public function test_open_bills_and_vendor_summary(): void
    {
        $ctx = $this->setUpTenant();
        $this->seedPurchaseMappings();
        $vendorId = $this->createVendor();
        $bill = $this->postJson('/api/purchase/bills', $this->vendorBillPayload(['vendor_id' => $vendorId, 'is_taxable' => false]), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])->assertStatus(200);

        $this->getJson('/api/purchase/ap/open-bills', $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.0.bill_id', $bill['id']);

        $this->getJson('/api/purchase/ap/vendor-summary', $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.0.vendor_id', $vendorId)
            ->assertJsonPath('data.0.balance', 222);
    }

    public function test_unapplied_vendor_deposit_is_exposure_only_until_allocated(): void
    {
        $ctx = $this->setUpTenant();
        $accounts = $this->seedPurchaseMappings();
        $vendorId = $this->createVendor();
        $bill = $this->postJson('/api/purchase/bills', $this->vendorBillPayload(['vendor_id' => $vendorId, 'is_taxable' => false]), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])->assertStatus(200);
        $deposit = $this->postJson('/api/purchase/vendor-deposits', [
            'vendor_id' => $vendorId,
            'deposit_date' => '2026-05-20',
            'cash_bank_account_id' => $accounts['cash'],
            'amount' => 30,
        ], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/vendor-deposits/'.$deposit['id'].'/post', [], $ctx['headers'])->assertStatus(200);

        $this->getJson('/api/purchase/ap/vendor-summary', $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.0.official_ap_balance', 222)
            ->assertJsonPath('data.0.unapplied_deposit_total', 30)
            ->assertJsonPath('data.0.net_vendor_exposure', 192);

        $this->getJson('/api/purchase/ap/aging', $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.total', 222);

        $this->postJson('/api/purchase/vendor-deposits/'.$deposit['id'].'/allocate-to-bill/'.$bill['id'], [
            'allocated_amount' => 30,
            'allocation_date' => '2026-05-20',
        ], $ctx['headers'])->assertStatus(200);

        $this->getJson('/api/purchase/ap/vendor-summary', $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.0.official_ap_balance', 192)
            ->assertJsonPath('data.0.unapplied_deposit_total', 0)
            ->assertJsonPath('data.0.net_vendor_exposure', 192);

        $this->getJson('/api/purchase/ap/aging', $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.total', 192);
    }

    public function test_vendor_bill_history_groups_payments_per_bill_and_carries_opening_balance(): void
    {
        $ctx = $this->setUpTenant();
        $accounts = $this->seedPurchaseMappings();
        $vendorId = $this->createVendor();

        $makeBill = function (string $date) use ($ctx, $vendorId): array {
            $bill = $this->postJson('/api/purchase/bills', $this->vendorBillPayload([
                'vendor_id' => $vendorId,
                'bill_date' => $date,
                'is_taxable' => false,
            ]), $ctx['headers'])->assertStatus(201)->json('data');
            $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])->assertStatus(200);

            return $bill;
        };
        $pay = function (array $bill, float $amount, string $date) use ($ctx, $vendorId, $accounts): void {
            $payment = $this->postJson('/api/purchase/payments', [
                'vendor_id' => $vendorId,
                'vendor_bill_id' => $bill['id'],
                'payment_date' => $date,
                'cash_bank_account_id' => $accounts['cash'],
                'amount' => $amount,
            ], $ctx['headers'])->assertStatus(201)->json('data');
            $this->patchJson('/api/purchase/payments/'.$payment['id'].'/post', [], $ctx['headers'])->assertStatus(200);
        };

        $billA = $makeBill('2026-05-20'); // 222 (baris bawaan sudah kena pajak 11%)
        $billB = $makeBill('2026-05-21'); // 222
        $pay($billA, 60, '2026-05-20');
        $pay($billB, 222, '2026-05-25');
        $pay($billA, 40, '2026-06-10');

        $all = $this->getJson('/api/purchase/ap/vendors/'.$vendorId.'/bill-history', $ctx['headers'])
            ->assertOk()
            ->json('data');
        $this->assertSame(2, $all['totals']['bill_count']);
        $rowA = collect($all['bills'])->firstWhere('bill_id', $billA['id']);
        $this->assertSame(2, $rowA['payment_count']);
        $this->assertSame(100.0, (float) $rowA['paid_amount']);
        $this->assertSame(122.0, (float) $rowA['closing_balance']);
        $this->assertSame(0.0, (float) collect($all['bills'])->firstWhere('bill_id', $billB['id'])['closing_balance']);

        // Periode Juni: faktur B sudah lunas di Mei dan tidak bergerak, jadi tidak tampil.
        $june = $this->getJson('/api/purchase/ap/vendors/'.$vendorId.'/bill-history?start_date=2026-06-01', $ctx['headers'])
            ->assertOk()
            ->json('data');
        $this->assertCount(1, $june['bills']);
        $this->assertSame($billA['id'], $june['bills'][0]['bill_id']);
        $this->assertSame(162.0, (float) $june['bills'][0]['opening_balance']);
        $this->assertSame(1, $june['bills'][0]['payment_count']);
        $this->assertSame(122.0, (float) $june['bills'][0]['closing_balance']);
        $this->assertSame(122.0, (float) $june['totals']['closing_balance']);

        // Tanggal akhir ikut dihitung: pembayaran 10 Juni tetap muncul bila periode berakhir 10 Juni.
        $untilPayment = $this->getJson('/api/purchase/ap/vendors/'.$vendorId.'/bill-history?start_date=2026-06-01&end_date=2026-06-10', $ctx['headers'])
            ->assertOk()
            ->json('data');
        $this->assertSame(1, $untilPayment['bills'][0]['payment_count']);

        $vendorLedger = $this->getJson('/api/purchase/ap/vendors/'.$vendorId.'/ledger?start_date=2026-06-01', $ctx['headers'])
            ->assertOk()
            ->json('data');
        $this->assertSame(162.0, (float) $vendorLedger['opening_balance']);
        $this->assertSame(122.0, (float) collect($vendorLedger['movements'])->last()['balance']);

        $billLedger = $this->getJson('/api/purchase/ap/bills/'.$billA['id'].'/ledger?start_date=2026-06-01', $ctx['headers'])
            ->assertOk()
            ->json('data');
        // Nomor faktur ikut dikembalikan walau baris fakturnya di luar periode filter.
        $this->assertSame($billA['bill_number'], $billLedger['bill_number']);
        $this->assertNotEmpty($billLedger['vendor_name']);
        $this->assertSame(162.0, (float) $billLedger['opening_balance']);
        $this->assertCount(1, $billLedger['movements']);
        $this->assertSame(122.0, (float) $billLedger['movements'][0]['balance']);
    }

    public function test_bill_ledger_names_the_vendor_deposit_that_paid_the_bill(): void
    {
        $ctx = $this->setUpTenant();
        $accounts = $this->seedPurchaseMappings();
        $vendorId = $this->createVendor();

        $bill = $this->postJson('/api/purchase/bills', $this->vendorBillPayload([
            'vendor_id' => $vendorId,
            'is_taxable' => false,
        ]), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])->assertStatus(200);

        $deposit = $this->postJson('/api/purchase/vendor-deposits', [
            'vendor_id' => $vendorId,
            'deposit_date' => '2026-05-20',
            'cash_bank_account_id' => $accounts['cash'],
            'amount' => 50,
        ], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/vendor-deposits/'.$deposit['id'].'/post', [], $ctx['headers'])->assertStatus(200);
        $this->postJson('/api/purchase/vendor-deposits/'.$deposit['id'].'/allocate-to-bill/'.$bill['id'], ['amount' => 50], $ctx['headers'])->assertStatus(200);

        $movements = collect($this->getJson('/api/purchase/ap/bills/'.$bill['id'].'/ledger', $ctx['headers'])
            ->assertOk()
            ->json('data.movements'));

        $allocation = $movements->firstWhere('document_type', 'vendor_deposit_allocation');
        $this->assertNotNull($allocation);
        $this->assertNotSame($bill['bill_number'], $allocation['document_number']);
        $this->assertSame($deposit['deposit_number'], $allocation['document_number']);
        $this->assertStringContainsString((string) $allocation['document_number'], (string) $allocation['description']);
        $this->assertSame(172.0, (float) $movements->last()['balance']);
    }

    public function test_reconciliation_uses_vendor_bill_payable_snapshots_across_multiple_ap_accounts(): void
    {
        $ctx = $this->setUpTenant();
        $accounts = $this->seedPurchaseMappings();
        $apA = $this->createAccount('liability', 'APA-'.uniqid());
        $apB = $this->createAccount('liability', 'APB-'.uniqid());
        $vendorA = $this->createVendor(['name' => 'Vendor AP A']);
        $vendorB = $this->createVendor(['name' => 'Vendor AP B']);

        $billA = $this->postJson('/api/purchase/bills', $this->vendorBillPayload([
            'vendor_id' => $vendorA,
            'is_taxable' => false,
            'lines' => [['product_id' => $this->defaultStockProductId, 'description' => 'Stock A', 'quantity' => 1, 'unit_id' => $this->defaultUnitId, 'unit_price' => 100, 'warehouse_id' => $this->defaultWarehouseId, 'tax_rate' => 0]],
        ]), $ctx['headers'])->assertStatus(201)->json('data');
        DB::connection('tenant')->table('vendor_bills')->where('id', $billA['id'])->update(['ap_account_id' => $apA]);
        $this->patchJson('/api/purchase/bills/'.$billA['id'].'/post', [], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.ap_account_id', $apA);

        $billB = $this->postJson('/api/purchase/bills', $this->vendorBillPayload([
            'vendor_id' => $vendorB,
            'is_taxable' => false,
            'lines' => [['product_id' => $this->defaultStockProductId, 'description' => 'Stock B', 'quantity' => 1, 'unit_id' => $this->defaultUnitId, 'unit_price' => 200, 'warehouse_id' => $this->defaultWarehouseId, 'tax_rate' => 0]],
        ]), $ctx['headers'])->assertStatus(201)->json('data');
        DB::connection('tenant')->table('vendor_bills')->where('id', $billB['id'])->update(['ap_account_id' => $apB]);
        $this->patchJson('/api/purchase/bills/'.$billB['id'].'/post', [], $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.ap_account_id', $apB);

        $payment = $this->postJson('/api/purchase/payments', [
            'vendor_id' => $vendorA,
            'vendor_bill_id' => $billA['id'],
            'payment_date' => '2026-05-20',
            'cash_bank_account_id' => $accounts['cash'],
            'amount' => 40,
        ], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/payments/'.$payment['id'].'/post', [], $ctx['headers'])->assertStatus(200);

        $this->getJson('/api/purchase/ap/reconciliation', $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.is_reconciled', true)
            ->assertJsonPath('data.subsidiary_balance', 260)
            ->assertJsonPath('data.gl_ap_balance', 260);

        $this->getJson('/api/purchase/ap/open-bills', $ctx['headers'])
            ->assertStatus(200)
            ->assertJsonPath('data.0.ap_account_id', $apA)
            ->assertJsonPath('data.1.ap_account_id', $apB);
    }
}
