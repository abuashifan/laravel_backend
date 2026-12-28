<?php

namespace Tests\Feature\Purchase;

use App\Modules\Journal\Models\JournalEntry;
use App\Modules\Purchase\Models\VendorBill;
use App\Modules\Purchase\Models\VendorPayment;

/**
 * Retur dari tagihan yang sudah dibayar: nilai retur melebihi sisa hutang, jadi pemasok punya saldo debit.
 * Uang yang diterima kembali dari pemasok dicatat sebagai pengembalian dana (kas/bank masuk) yang menutup saldo itu.
 */
class PurchaseReturnRefundTest extends PurchaseTestCase
{
    public function test_return_on_a_fully_paid_bill_is_allowed_and_refund_clears_the_vendor_balance(): void
    {
        $ctx = $this->setUpTenant();
        $accounts = $this->seedPurchaseMappings();
        $bill = $this->paidBill($ctx, $accounts['cash']);
        $quantity = (float) $bill['lines'][0]['quantity'];

        // Dulu diblokir (PAID_BILL_RETURN_BLOCKED); sekarang sama seperti penjualan.
        $return = $this->postJson('/api/purchase/returns/from-bill/'.$bill['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->assertEquals($quantity, (float) $return['lines'][0]['quantity']);
        $this->patchJson('/api/purchase/returns/'.$return['id'].'/post', [], $ctx['headers'])->assertOk();

        $show = $this->getJson('/api/purchase/returns/'.$return['id'], $ctx['headers'])->assertOk();
        $grand = (float) $show->json('data.grand_total');
        $this->assertEquals($grand, (float) $show->json('data.refundable_amount'));
        $this->assertEquals('paid', VendorBill::query()->find($bill['id'])->status);
        // Hutang sudah lunas lalu diretur: pemasok berutang kembali ke kita, saldo hutang negatif.
        $this->assertEquals(-$grand, $this->vendorBalance($ctx, $bill['vendor_id']));

        $this->postJson('/api/purchase/returns/'.$return['id'].'/refunds', ['refund_date' => '2026-05-21', 'amount' => $grand + 1, 'cash_bank_account_id' => $accounts['cash']], $ctx['headers'])
            ->assertStatus(422)->assertJsonPath('code', 'RETURN_REFUND_EXCEEDS_REFUNDABLE');

        $this->postJson('/api/purchase/returns/'.$return['id'].'/refunds', ['refund_date' => '2026-05-21', 'amount' => $grand, 'cash_bank_account_id' => $accounts['cash']], $ctx['headers'])
            ->assertStatus(201)->assertJsonPath('data.refundable_amount', 0);
        $this->assertEquals(0.0, $this->vendorBalance($ctx, $bill['vendor_id']));

        // Jurnal: Kas/Bank di debit, Hutang di kredit, seimbang.
        $journal = JournalEntry::query()->where('source_type', 'purchase_return_refund')->firstOrFail();
        $this->assertEquals((float) $journal->lines()->sum('debit'), (float) $journal->lines()->sum('credit'));
        $this->assertTrue($journal->lines()->where('account_id', $accounts['cash'])->where('debit', '>', 0)->exists());
        $this->getJson('/api/purchase/ap/reconciliation', $ctx['headers'])->assertOk()->assertJsonPath('data.is_reconciled', true);
    }

    public function test_voiding_a_refund_restores_the_debit_and_blocks_voiding_the_return_meanwhile(): void
    {
        $ctx = $this->setUpTenant();
        $accounts = $this->seedPurchaseMappings();
        $bill = $this->paidBill($ctx, $accounts['cash']);
        $return = $this->postJson('/api/purchase/returns/from-bill/'.$bill['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/returns/'.$return['id'].'/post', [], $ctx['headers'])->assertOk();
        $grand = (float) $this->getJson('/api/purchase/returns/'.$return['id'], $ctx['headers'])->json('data.grand_total');
        $refunded = $this->postJson('/api/purchase/returns/'.$return['id'].'/refunds', ['refund_date' => '2026-05-21', 'amount' => $grand, 'cash_bank_account_id' => $accounts['cash']], $ctx['headers'])->assertStatus(201)->json('data');

        $this->patchJson('/api/purchase/returns/'.$return['id'].'/void', ['reason' => 'salah'], $ctx['headers'])
            ->assertStatus(422)->assertJsonPath('code', 'TRANSACTION_HAS_DEPENDENCY');

        $this->patchJson('/api/purchase/returns/'.$return['id'].'/refunds/'.$refunded['refunds'][0]['id'].'/void', ['reason' => 'salah catat'], $ctx['headers'])
            ->assertOk()->assertJsonPath('data.refunded_amount', 0);
        $this->assertEquals($grand, (float) $this->getJson('/api/purchase/returns/'.$return['id'], $ctx['headers'])->json('data.refundable_amount'));
        $this->patchJson('/api/purchase/returns/'.$return['id'].'/void', ['reason' => 'salah'], $ctx['headers'])->assertOk();
    }

    public function test_payment_or_other_return_cannot_be_voided_while_it_would_leave_the_refund_uncovered(): void
    {
        $ctx = $this->setUpTenant();
        $accounts = $this->seedPurchaseMappings();
        $bill = $this->postedBill($ctx);
        $line = $bill['lines'][0];
        $half = (float) $line['quantity'] / 2;
        $grand = (float) $bill['grand_total'];

        $payment = $this->postJson('/api/purchase/payments', ['vendor_id' => $bill['vendor_id'], 'vendor_bill_id' => $bill['id'], 'payment_date' => '2026-05-20', 'cash_bank_account_id' => $accounts['cash'], 'amount' => $grand / 2], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/payments/'.$payment['id'].'/post', [], $ctx['headers'])->assertOk();
        $returns = [];
        foreach ([1, 2] as $ignored) {
            $return = $this->postJson('/api/purchase/returns/from-bill/'.$bill['id'], ['lines' => [['vendor_bill_line_id' => $line['id'], 'quantity' => $half]]], $ctx['headers'])->assertStatus(201)->json('data');
            $this->patchJson('/api/purchase/returns/'.$return['id'].'/post', [], $ctx['headers'])->assertOk();
            $returns[] = $return;
        }

        // Dibayar separuh, diretur seluruhnya: kelebihan bayar = separuh total, dikembalikan seluruhnya.
        $second = $this->getJson('/api/purchase/returns/'.$returns[1]['id'], $ctx['headers'])->json('data');
        $this->assertEquals($grand / 2, (float) $second['refundable_amount']);
        $refund = $this->postJson('/api/purchase/returns/'.$returns[1]['id'].'/refunds', ['refund_date' => '2026-05-21', 'amount' => $grand / 2, 'cash_bank_account_id' => $accounts['cash']], $ctx['headers'])->assertStatus(201)->json('data');

        $this->patchJson('/api/purchase/payments/'.$payment['id'].'/void', ['reason' => 'salah catat'], $ctx['headers'])
            ->assertStatus(422)->assertJsonPath('code', 'TRANSACTION_HAS_DEPENDENCY');
        $this->patchJson('/api/purchase/returns/'.$returns[0]['id'].'/void', ['reason' => 'salah catat'], $ctx['headers'])
            ->assertStatus(422)->assertJsonPath('code', 'TRANSACTION_HAS_DEPENDENCY');
        $this->assertEquals(0.0, $this->vendorBalance($ctx, $bill['vendor_id']));

        $this->patchJson('/api/purchase/returns/'.$returns[1]['id'].'/refunds/'.$refund['refunds'][0]['id'].'/void', ['reason' => 'salah catat'], $ctx['headers'])->assertOk();
        $this->patchJson('/api/purchase/returns/'.$returns[0]['id'].'/void', ['reason' => 'salah catat'], $ctx['headers'])->assertOk();
        $this->patchJson('/api/purchase/payments/'.$payment['id'].'/void', ['reason' => 'salah catat'], $ctx['headers'])->assertOk();
    }

    public function test_unpaid_bill_fully_returned_becomes_returned_not_paid_and_has_nothing_to_refund(): void
    {
        $ctx = $this->setUpTenant();
        $accounts = $this->seedPurchaseMappings();
        $bill = $this->postedBill($ctx);
        $return = $this->postJson('/api/purchase/returns/from-bill/'.$bill['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/returns/'.$return['id'].'/post', [], $ctx['headers'])->assertOk();

        // Konsisten dengan faktur penjualan: habis oleh retur saja = "returned", bukan "paid".
        $this->assertSame('returned', VendorBill::query()->find($bill['id'])->status);
        $this->assertEquals(0.0, (float) $this->getJson('/api/purchase/returns/'.$return['id'], $ctx['headers'])->json('data.refundable_amount'));
        $this->postJson('/api/purchase/returns/'.$return['id'].'/refunds', ['refund_date' => '2026-05-21', 'amount' => 1, 'cash_bank_account_id' => $accounts['cash']], $ctx['headers'])
            ->assertStatus(422)->assertJsonPath('code', 'RETURN_REFUND_EXCEEDS_REFUNDABLE');

        // Batalkan retur: tagihan kembali terbuka.
        $this->patchJson('/api/purchase/returns/'.$return['id'].'/void', ['reason' => 'salah'], $ctx['headers'])->assertOk();
        $this->assertSame('posted', VendorBill::query()->find($bill['id'])->status);
    }

    public function test_bill_covered_only_by_returns_after_its_payment_is_voided_is_returned_not_paid(): void
    {
        $ctx = $this->setUpTenant();
        $accounts = $this->seedPurchaseMappings();
        $bill = $this->paidBill($ctx, $accounts['cash']);
        $return = $this->postJson('/api/purchase/returns/from-bill/'.$bill['id'], [], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/returns/'.$return['id'].'/post', [], $ctx['headers'])->assertOk();

        $payment = VendorPayment::query()->where('vendor_id', $bill['vendor_id'])->firstOrFail();
        $this->patchJson('/api/purchase/payments/'.$payment->id.'/void', ['reason' => 'salah catat'], $ctx['headers'])->assertOk();

        $fresh = VendorBill::query()->find($bill['id']);
        $this->assertSame('returned', $fresh->status);
        $this->assertEquals(0.0, (float) $fresh->balance_due);
        $this->assertEquals(0.0, $this->vendorBalance($ctx, $bill['vendor_id']));
    }

    private function vendorBalance(array $ctx, int $vendorId): float
    {
        $rows = $this->getJson('/api/purchase/ap/vendors/'.$vendorId.'/ledger', $ctx['headers'])->assertOk()->json('data.movements');

        return (float) end($rows)['balance'];
    }

    private function postedBill(array $ctx): array
    {
        $bill = $this->postJson('/api/purchase/bills', $this->vendorBillPayload(), $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/bills/'.$bill['id'].'/post', [], $ctx['headers'])->assertOk();

        return $this->getJson('/api/purchase/bills/'.$bill['id'], $ctx['headers'])->assertOk()->json('data');
    }

    /** Tagihan terposting yang sudah dibayar lunas lewat pembayaran. */
    private function paidBill(array $ctx, int $cash): array
    {
        $bill = $this->postedBill($ctx);
        $payment = $this->postJson('/api/purchase/payments', ['vendor_id' => $bill['vendor_id'], 'vendor_bill_id' => $bill['id'], 'payment_date' => '2026-05-20', 'cash_bank_account_id' => $cash, 'amount' => $bill['grand_total']], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/purchase/payments/'.$payment['id'].'/post', [], $ctx['headers'])->assertOk();

        return $this->getJson('/api/purchase/bills/'.$bill['id'], $ctx['headers'])->assertOk()->json('data');
    }
}
