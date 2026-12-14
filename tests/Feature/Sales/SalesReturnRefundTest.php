<?php

namespace Tests\Feature\Sales;

use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\Sales\Models\SalesInvoice;

/**
 * Retur dari faktur yang sudah dibayar: nilai retur melebihi sisa tagihan, jadi pelanggan punya saldo kredit.
 * Uang yang dikembalikan dicatat sebagai pengembalian dana (kas/bank keluar) yang menutup saldo itu.
 */
class SalesReturnRefundTest extends SalesTestCase
{
    public function test_return_on_a_fully_paid_invoice_leaves_a_refundable_credit_and_refund_clears_the_customer_balance(): void
    {
        $ctx = $this->setUpTenant();
        $cash = $this->seedMappings();
        $invoice = $this->paidInvoice($ctx, $cash, 200);
        $return = $this->postedReturn($ctx, $invoice, 1);

        // Faktur lunas 200 lalu diretur penuh: pelanggan berhak menerima 200 kembali.
        $show = $this->getJson('/api/sales/returns/'.$return['id'], $ctx['headers'])->assertOk();
        $this->assertEquals(200.0, (float) $show->json('data.grand_total'));
        $this->assertEquals(200.0, (float) $show->json('data.refundable_amount'));
        $this->assertEquals(0.0, (float) $show->json('data.refunded_amount'));
        $this->assertEquals(-200.0, $this->customerBalance($ctx, $invoice['customer_id']));

        // Tidak boleh melebihi sisa yang bisa dikembalikan.
        $this->postJson('/api/sales/returns/'.$return['id'].'/refunds', ['refund_date' => '2026-05-21', 'amount' => 250, 'cash_bank_account_id' => $cash], $ctx['headers'])
            ->assertStatus(422)->assertJsonPath('code', 'RETURN_REFUND_EXCEEDS_REFUNDABLE');

        $this->postJson('/api/sales/returns/'.$return['id'].'/refunds', ['refund_date' => '2026-05-21', 'amount' => 80, 'cash_bank_account_id' => $cash, 'notes' => 'Transfer awal'], $ctx['headers'])
            ->assertStatus(201)
            ->assertJsonPath('data.refunded_amount', 80)
            ->assertJsonPath('data.refundable_amount', 120);
        $this->assertEquals(-120.0, $this->customerBalance($ctx, $invoice['customer_id']));

        $this->postJson('/api/sales/returns/'.$return['id'].'/refunds', ['refund_date' => '2026-05-22', 'amount' => 120, 'cash_bank_account_id' => $cash], $ctx['headers'])->assertStatus(201);
        $this->assertEquals(0.0, $this->customerBalance($ctx, $invoice['customer_id']));
        $this->assertEquals(0.0, (float) $this->getJson('/api/sales/returns/'.$return['id'], $ctx['headers'])->json('data.refundable_amount'));

        // Jurnal pengembalian dana: Piutang di debit, Kas/Bank di kredit, seimbang.
        $journal = JournalEntry::query()->where('source_type', 'sales_return_refund')->firstOrFail();
        $this->assertEquals((float) $journal->lines()->sum('debit'), (float) $journal->lines()->sum('credit'));
        $this->assertTrue($journal->lines()->where('account_id', $cash)->where('credit', '>', 0)->exists());
        $this->getJson('/api/sales/ar/reconciliation', $ctx['headers'])->assertOk()->assertJsonPath('data.is_reconciled', true);
    }

    public function test_partial_payment_only_refunds_the_part_that_was_actually_overpaid(): void
    {
        $ctx = $this->setUpTenant();
        $cash = $this->seedMappings();
        $invoice = $this->postedInvoice($ctx, 200);
        $this->receipt($ctx, $cash, $invoice, 150);
        $return = $this->postedReturn($ctx, $invoice, 1);

        // Total 200, dibayar 150, retur 200 -> kelebihan bayar 150.
        $this->assertEquals(150.0, (float) $this->getJson('/api/sales/returns/'.$return['id'], $ctx['headers'])->json('data.refundable_amount'));
    }

    public function test_return_that_fits_inside_the_unpaid_balance_has_nothing_to_refund(): void
    {
        $ctx = $this->setUpTenant();
        $cash = $this->seedMappings();
        $invoice = $this->postedInvoice($ctx, 200, 4);
        $this->receipt($ctx, $cash, $invoice, 100);
        $return = $this->postedReturn($ctx, $invoice, 1);

        $this->assertEquals(0.0, (float) $this->getJson('/api/sales/returns/'.$return['id'], $ctx['headers'])->json('data.refundable_amount'));
        $this->postJson('/api/sales/returns/'.$return['id'].'/refunds', ['refund_date' => '2026-05-21', 'amount' => 10, 'cash_bank_account_id' => $cash], $ctx['headers'])
            ->assertStatus(422)->assertJsonPath('code', 'RETURN_REFUND_EXCEEDS_REFUNDABLE');
    }

    public function test_voiding_a_refund_restores_the_credit_and_a_return_with_active_refund_cannot_be_voided(): void
    {
        $ctx = $this->setUpTenant();
        $cash = $this->seedMappings();
        $invoice = $this->paidInvoice($ctx, $cash, 200);
        $return = $this->postedReturn($ctx, $invoice, 1);
        $refunded = $this->postJson('/api/sales/returns/'.$return['id'].'/refunds', ['refund_date' => '2026-05-21', 'amount' => 200, 'cash_bank_account_id' => $cash], $ctx['headers'])->assertStatus(201)->json('data');

        $this->patchJson('/api/sales/returns/'.$return['id'].'/void', ['reason' => 'salah'], $ctx['headers'])
            ->assertStatus(422)->assertJsonPath('code', 'TRANSACTION_HAS_DEPENDENCY');

        $this->patchJson('/api/sales/returns/'.$return['id'].'/refunds/'.$refunded['refunds'][0]['id'].'/void', ['reason' => 'salah catat'], $ctx['headers'])
            ->assertOk()->assertJsonPath('data.refundable_amount', 200)->assertJsonPath('data.refunded_amount', 0);
        $this->assertEquals(-200.0, $this->customerBalance($ctx, $invoice['customer_id']));

        // Setelah refund dibatalkan, retur boleh dibatalkan.
        $this->patchJson('/api/sales/returns/'.$return['id'].'/void', ['reason' => 'salah'], $ctx['headers'])->assertOk();
    }

    public function test_payment_or_other_return_cannot_be_voided_while_it_would_leave_the_refund_uncovered(): void
    {
        $ctx = $this->setUpTenant();
        $cash = $this->seedMappings();
        $invoice = $this->postedInvoice($ctx, 100, 4);
        $receipt = $this->postJson('/api/sales/receipts', ['receipt_date' => '2026-05-20', 'customer_id' => $invoice['customer_id'], 'sales_invoice_id' => $invoice['id'], 'cash_bank_account_id' => $cash, 'amount' => 200], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/receipts/'.$receipt['id'].'/post', [], $ctx['headers'])->assertOk();
        $first = $this->postedReturn($ctx, $invoice, 2);
        $second = $this->postedReturn($ctx, $invoice, 2);

        // Total 400, dibayar 200, diretur 400: kelebihan bayar 200, dikembalikan seluruhnya.
        $refund = $this->postJson('/api/sales/returns/'.$second['id'].'/refunds', ['refund_date' => '2026-05-21', 'amount' => 200, 'cash_bank_account_id' => $cash], $ctx['headers'])->assertStatus(201)->json('data');

        // Membatalkan pembayaran atau retur pertama akan membuat uang yang sudah dikembalikan melebihi kelebihan bayar.
        $this->patchJson('/api/sales/receipts/'.$receipt['id'].'/void', ['reason' => 'salah catat'], $ctx['headers'])
            ->assertStatus(422)->assertJsonPath('code', 'TRANSACTION_HAS_DEPENDENCY');
        $this->patchJson('/api/sales/returns/'.$first['id'].'/void', ['reason' => 'salah catat'], $ctx['headers'])
            ->assertStatus(422)->assertJsonPath('code', 'TRANSACTION_HAS_DEPENDENCY');
        $this->assertEquals(0.0, $this->customerBalance($ctx, $invoice['customer_id']));

        // Setelah pengembalian dana dibatalkan, keduanya boleh dibatalkan.
        $this->patchJson('/api/sales/returns/'.$second['id'].'/refunds/'.$refund['refunds'][0]['id'].'/void', ['reason' => 'salah catat'], $ctx['headers'])->assertOk();
        $this->patchJson('/api/sales/returns/'.$first['id'].'/void', ['reason' => 'salah catat'], $ctx['headers'])->assertOk();
        $this->patchJson('/api/sales/receipts/'.$receipt['id'].'/void', ['reason' => 'salah catat'], $ctx['headers'])->assertOk();
    }

    public function test_refund_requires_a_posted_return_and_a_cash_account(): void
    {
        $ctx = $this->setUpTenant();
        $cash = $this->seedMappings();
        $invoice = $this->paidInvoice($ctx, $cash, 200);
        $draft = $this->postJson('/api/sales/returns/from-invoice/'.$invoice['id'], [], $ctx['headers'])->assertStatus(201)->json('data');

        $this->postJson('/api/sales/returns/'.$draft['id'].'/refunds', ['refund_date' => '2026-05-21', 'amount' => 10, 'cash_bank_account_id' => $cash], $ctx['headers'])
            ->assertStatus(422)->assertJsonPath('code', 'RETURN_NOT_POSTED');

        $this->patchJson('/api/sales/returns/'.$draft['id'].'/post', [], $ctx['headers'])->assertOk();
        $notCash = $this->account('5100', 'Beban', 'expense', 'debit');
        $this->postJson('/api/sales/returns/'.$draft['id'].'/refunds', ['refund_date' => '2026-05-21', 'amount' => 10, 'cash_bank_account_id' => $notCash], $ctx['headers'])
            ->assertStatus(422);
    }

    private function customerBalance(array $ctx, int $customerId): float
    {
        $rows = $this->getJson('/api/sales/ar/customers/'.$customerId.'/ledger', $ctx['headers'])->assertOk()->json('data.movements');

        return (float) end($rows)['balance'];
    }

    private function postedReturn(array $ctx, array $invoice, float $quantity): array
    {
        $return = $this->postJson('/api/sales/returns/from-invoice/'.$invoice['id'], ['lines' => [['sales_invoice_line_id' => $invoice['lines'][0]['id'], 'quantity' => $quantity]]], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/returns/'.$return['id'].'/post', [], $ctx['headers'])->assertOk();

        return $return;
    }

    private function paidInvoice(array $ctx, int $cash, float $price): array
    {
        $invoice = $this->postedInvoice($ctx, $price);
        $this->receipt($ctx, $cash, $invoice, $price);

        return $invoice;
    }

    private function receipt(array $ctx, int $cash, array $invoice, float $amount): void
    {
        $receipt = $this->postJson('/api/sales/receipts', ['receipt_date' => '2026-05-20', 'customer_id' => $invoice['customer_id'], 'sales_invoice_id' => $invoice['id'], 'cash_bank_account_id' => $cash, 'amount' => $amount], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/receipts/'.$receipt['id'].'/post', [], $ctx['headers'])->assertOk();
    }

    /** Faktur terposting: `$unitPrice` x `$quantity`. */
    private function postedInvoice(array $ctx, float $unitPrice, float $quantity = 1): array
    {
        $invoice = $this->postJson('/api/sales/invoices', ['customer_id' => $this->createCustomer(), 'invoice_date' => '2026-05-20', 'lines' => [['description' => 'Service', 'quantity' => $quantity, 'unit_price' => $unitPrice]]], $ctx['headers'])->assertStatus(201)->json('data');
        $this->patchJson('/api/sales/invoices/'.$invoice['id'].'/post', [], $ctx['headers'])->assertOk();

        return SalesInvoice::query()->with('lines')->find($invoice['id'])->toArray();
    }

    private function seedMappings(): int
    {
        $cash = $this->account('1000', 'Cash', 'asset', 'debit', true);
        $ar = $this->account('1100', 'AR', 'asset', 'debit');
        $revenue = $this->account('4100', 'Revenue', 'revenue', 'credit');
        $deposit = $this->account('2200', 'Customer Deposit', 'liability', 'credit');
        $salesReturn = $this->account('4200', 'Sales Return', 'revenue', 'debit');
        foreach (['sales.accounts_receivable' => $ar, 'sales.revenue' => $revenue, 'sales.customer_deposit' => $deposit, 'sales.return' => $salesReturn] as $key => $id) {
            AccountMapping::query()->create(['mapping_key' => $key, 'module' => 'sales', 'account_id' => $id, 'is_required' => true, 'is_active' => true]);
        }

        return $cash;
    }

    private function account(string $code, string $name, string $type, string $normal, bool $cash = false): int
    {
        return (int) ChartOfAccount::query()->create(['account_code' => $code, 'account_name' => $name, 'account_type' => $type, 'normal_balance' => $normal, 'is_cash_bank' => $cash, 'is_active' => true])->id;
    }
}
