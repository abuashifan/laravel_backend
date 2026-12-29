<?php

namespace Tests\Feature\Sales;

use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\Sales\Models\CustomerDeposit;
use App\Modules\Sales\Models\SalesInvoice;

/**
 * Refund sisa uang muka, pembatalan refund, dan pembatalan satu pemakaian uang muka.
 */
class CustomerDepositRefundAndCancelTest extends SalesTestCase
{
    private array $ctx;

    private int $cash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ctx = $this->setUpTenant();
        $this->cash = $this->account('1000', 'Kas', 'asset', 'debit', true);
        $accounts = [
            'sales.accounts_receivable' => $this->account('1100', 'Piutang', 'asset', 'debit'),
            'sales.revenue' => $this->account('4100', 'Pendapatan', 'revenue', 'credit'),
            'sales.customer_deposit' => $this->account('2200', 'Uang Muka', 'liability', 'credit'),
            'sales.return' => $this->account('4200', 'Retur', 'revenue', 'debit'),
        ];
        foreach ($accounts as $key => $id) {
            AccountMapping::query()->create(['mapping_key' => $key, 'module' => 'sales', 'account_id' => $id, 'is_required' => true, 'is_active' => true]);
        }
    }

    public function test_refund_uses_its_own_date_and_cash_account_and_can_be_cancelled(): void
    {
        $bank = $this->account('1010', 'Bank', 'asset', 'debit', true);
        $id = $this->deposit($this->createCustomer(), 100, '2026-05-20');

        $this->refund($id, ['amount' => 40])->assertStatus(422)->assertJsonValidationErrors(['refund_date']);
        $this->refund($id, ['amount' => 40, 'refund_date' => '2026-05-19'])->assertStatus(422)->assertJsonPath('code', 'REFUND_DATE_BEFORE_DEPOSIT');
        $this->refund($id, ['amount' => 101, 'refund_date' => '2026-06-10'])->assertStatus(422)->assertJsonPath('code', 'REFUND_EXCEEDS_REMAINING_DEPOSIT');

        $first = $this->refund($id, ['amount' => 40, 'refund_date' => '2026-06-10', 'cash_bank_account_id' => $bank])->assertOk()
            ->assertJsonPath('data.status', 'partially_allocated')
            ->assertJsonPath('data.refunds.0.date', '2026-06-10')
            ->json('data');
        $this->assertEquals(60.0, $first['remaining_amount']);
        $journal = JournalEntry::query()->findOrFail($first['refunds'][0]['id']);
        $this->assertSame('2026-06-10', $journal->journal_date->toDateString());
        $this->assertEquals(40.0, (float) $journal->lines()->where('account_id', $bank)->value('credit'));

        $this->refund($id, ['amount' => 60, 'refund_date' => '2026-06-11'])->assertOk()->assertJsonPath('data.status', 'refunded')->assertJsonCount(2, 'data.refunds');
        $this->refund($id, ['amount' => 1, 'refund_date' => '2026-06-11'])->assertStatus(422)->assertJsonPath('code', 'CUSTOMER_DEPOSIT_NOT_AVAILABLE');

        // Refund pertama dibatalkan: hanya jurnal itu yang batal.
        $url = '/api/sales/customer-deposits/'.$id.'/refunds/'.$journal->id.'/void';
        $this->patchJson($url, [], $this->ctx['headers'])->assertStatus(422);
        $after = $this->patchJson($url, ['reason' => 'Salah jumlah'], $this->ctx['headers'])->assertOk()->assertJsonCount(1, 'data.refunds')->json('data');
        $this->assertEquals(40.0, $after['remaining_amount']);
        $this->assertSame('partially_allocated', $after['status']);
        $this->assertSame('void', $journal->refresh()->status);
        $this->patchJson($url, ['reason' => 'Lagi'], $this->ctx['headers'])->assertStatus(422)->assertJsonPath('code', 'DEPOSIT_REFUND_NOT_ACTIVE');

        $all = $this->patchJson('/api/sales/customer-deposits/'.$id.'/refunds/'.$after['refunds'][0]['id'].'/void', ['reason' => 'Batal'], $this->ctx['headers'])->assertOk()->json('data');
        $this->assertSame('posted', $all['status']);
        $this->assertEquals(100.0, $all['remaining_amount']);

        // Jurnal penerimaan uang mukanya sendiri tidak bisa dibatalkan lewat jalur refund.
        $posting = CustomerDeposit::query()->findOrFail($id)->journal_entry_id;
        $this->patchJson('/api/sales/customer-deposits/'.$id.'/refunds/'.$posting.'/void', ['reason' => 'x'], $this->ctx['headers'])->assertStatus(422);
    }

    public function test_draft_and_void_deposits_cannot_be_refunded(): void
    {
        $draft = $this->postJson('/api/sales/customer-deposits', ['deposit_date' => '2026-05-20', 'customer_id' => $this->createCustomer(), 'cash_bank_account_id' => $this->cash, 'amount' => 100], $this->ctx['headers'])->assertStatus(201)->json('data.id');
        $this->refund($draft, ['amount' => 10, 'refund_date' => '2026-05-21'])->assertStatus(422)->assertJsonPath('code', 'CUSTOMER_DEPOSIT_NOT_AVAILABLE');

        $void = $this->deposit($this->createCustomer(), 100, '2026-05-20');
        $this->patchJson('/api/sales/customer-deposits/'.$void.'/void', ['reason' => 'Salah'], $this->ctx['headers'])->assertOk();
        $this->refund($void, ['amount' => 10, 'refund_date' => '2026-05-21'])->assertStatus(422)->assertJsonPath('code', 'CUSTOMER_DEPOSIT_NOT_AVAILABLE');
    }

    public function test_deposit_cannot_be_used_before_the_invoice_or_the_deposit_date(): void
    {
        $customer = $this->createCustomer();
        $invoice = $this->invoice($customer, 100, '2026-05-20');
        $early = $this->deposit($customer, 50, '2026-05-10');
        $late = $this->deposit($customer, 50, '2026-05-25');

        $this->allocate($early, $invoice, 30, '2026-05-19')->assertStatus(422)->assertJsonPath('code', 'ALLOCATION_DATE_BEFORE_DOCUMENT');
        $this->allocate($late, $invoice, 30, '2026-05-24')->assertStatus(422)->assertJsonPath('code', 'ALLOCATION_DATE_BEFORE_DEPOSIT');
        $this->assertEquals(100.0, (float) SalesInvoice::query()->findOrFail($invoice)->balance_due);

        $this->allocate($early, $invoice, 30, '2026-05-20')->assertOk();
        // Tanpa tanggal: tanggal paling awal yang sah.
        $this->allocate($late, $invoice, 30)->assertOk();
        $this->assertSame('2026-05-25', $this->show($late)['allocations'][0]['date']);
    }

    public function test_cancelling_one_use_restores_only_that_invoice(): void
    {
        $customer = $this->createCustomer();
        $a = $this->invoice($customer, 100, '2026-05-20');
        $b = $this->invoice($customer, 100, '2026-05-20');
        $id = $this->deposit($customer, 150, '2026-05-20');
        $this->allocate($id, $a, 100)->assertOk();
        $this->allocate($id, $b, 50)->assertOk();

        $uses = $this->show($id)['allocations'];
        $this->assertSame([$a, $b], array_column($uses, 'document_id'));
        $url = '/api/sales/customer-deposits/'.$id.'/allocations/'.$uses[0]['id'].'/void';
        $data = $this->patchJson($url, ['reason' => 'Salah faktur'], $this->ctx['headers'])->assertOk()->assertJsonCount(1, 'data.allocations')->json('data');
        $this->assertSame('partially_allocated', $data['status']);
        $this->assertEquals([50.0, 100.0], [$data['allocated_amount'], $data['remaining_amount']]);
        $this->assertInvoice($a, 'posted', 0, 100);
        $this->assertInvoice($b, 'partially_paid', 50, 50);
        $this->patchJson($url, ['reason' => 'Lagi'], $this->ctx['headers'])->assertStatus(422)->assertJsonPath('code', 'CUSTOMER_DEPOSIT_ALLOCATION_ALREADY_VOID');
        $this->reconciled();

        // Pemakaian milik uang muka lain tidak bisa dibatalkan dari sini.
        $other = $this->deposit($customer, 10, '2026-05-20');
        $this->patchJson('/api/sales/customer-deposits/'.$other.'/allocations/'.$uses[1]['id'].'/void', ['reason' => 'x'], $this->ctx['headers'])->assertNotFound();
    }

    public function test_cancelling_one_order_deposit_keeps_the_other_deposit_in_the_shared_journal(): void
    {
        $customer = $this->createCustomer();
        $order = $this->postJson('/api/sales/orders', ['customer_id' => $customer, 'order_date' => '2026-05-10', 'lines' => [['description' => 'Jasa', 'quantity' => 1, 'unit_price' => 100]]], $this->ctx['headers'])->assertStatus(201)->json('data.id');
        $first = $this->deposit($customer, 30, '2026-05-10', $order);
        $second = $this->deposit($customer, 40, '2026-05-25', $order);
        $this->patchJson('/api/sales/orders/'.$order.'/approve', [], $this->ctx['headers']);
        $invoice = $this->postJson('/api/sales/invoices/from-sales-order/'.$order, ['invoice_date' => '2026-05-20'], $this->ctx['headers'])->assertStatus(201)->json('data.id');
        $this->patchJson('/api/sales/invoices/'.$invoice.'/post', [], $this->ctx['headers'])->assertOk();
        $this->assertInvoice($invoice, 'partially_paid', 70, 30);
        // Uang muka kedua baru diterima 25 Mei, jadi baru dipakai pada tanggal itu.
        $this->assertSame('2026-05-25', $this->show($second)['allocations'][0]['date']);

        $this->patchJson('/api/sales/customer-deposits/'.$first.'/allocations/'.$this->show($first)['allocations'][0]['id'].'/void', ['reason' => 'Batal pakai'], $this->ctx['headers'])->assertOk()->assertJsonPath('data.status', 'posted');
        $this->assertInvoice($invoice, 'partially_paid', 40, 60);
        $this->assertSame('fully_allocated', $this->show($second)['status']);
        $this->assertEquals(40.0, (float) SalesInvoice::query()->findOrFail($invoice)->applied_down_payment_amount);
        $this->assertEquals(40.0, (float) JournalEntry::query()->where('status', 'posted')->where('description', 'like', 'Apply customer deposit%')->get()->sum(fn ($j) => $j->lines()->sum('debit')));
        $this->reconciled();

        $this->patchJson('/api/sales/invoices/'.$invoice.'/void', ['reason' => 'Batal'], $this->ctx['headers'])->assertOk();
        $this->assertSame(0, JournalEntry::query()->where('status', 'posted')->where('description', 'like', 'Apply customer deposit%')->count());
        $this->assertSame('posted', $this->show($second)['status']);
    }

    public function test_use_cannot_be_cancelled_while_its_return_refund_would_be_uncovered(): void
    {
        $customer = $this->createCustomer();
        $invoice = $this->invoice($customer, 100, '2026-05-20');
        $id = $this->deposit($customer, 100, '2026-05-20');
        $this->allocate($id, $invoice, 100)->assertOk();
        $return = $this->postJson('/api/sales/returns/from-invoice/'.$invoice, [], $this->ctx['headers'])->assertStatus(201)->json('data.id');
        $this->patchJson('/api/sales/returns/'.$return.'/post', [], $this->ctx['headers'])->assertOk();
        $refund = $this->postJson('/api/sales/returns/'.$return.'/refunds', ['refund_date' => '2026-05-21', 'amount' => 100, 'cash_bank_account_id' => $this->cash], $this->ctx['headers'])->assertStatus(201)->json('data.refunds.0.id');

        $url = '/api/sales/customer-deposits/'.$id.'/allocations/'.$this->show($id)['allocations'][0]['id'].'/void';
        $this->patchJson($url, ['reason' => 'Batal'], $this->ctx['headers'])->assertStatus(422)->assertJsonPath('code', 'TRANSACTION_HAS_DEPENDENCY');

        $this->patchJson('/api/sales/returns/'.$return.'/refunds/'.$refund.'/void', ['reason' => 'Batal'], $this->ctx['headers'])->assertOk();
        $this->patchJson($url, ['reason' => 'Batal'], $this->ctx['headers'])->assertOk();
        // Seluruh nilainya sudah diretur, jadi tidak ada tagihan yang muncul lagi.
        $this->assertInvoice($invoice, 'returned', 0, 0);
        $this->reconciled();
    }

    private function deposit(int $customer, float $amount, string $date, ?int $order = null): int
    {
        $id = $this->postJson('/api/sales/customer-deposits', ['deposit_date' => $date, 'customer_id' => $customer, 'cash_bank_account_id' => $this->cash, 'amount' => $amount, 'sales_order_id' => $order], $this->ctx['headers'])->assertStatus(201)->json('data.id');
        $this->patchJson('/api/sales/customer-deposits/'.$id.'/post', [], $this->ctx['headers'])->assertOk();

        return $id;
    }

    private function invoice(int $customer, float $amount, string $date): int
    {
        $id = $this->postJson('/api/sales/invoices', ['customer_id' => $customer, 'invoice_date' => $date, 'lines' => [['description' => 'Jasa', 'quantity' => 1, 'unit_price' => $amount]]], $this->ctx['headers'])->assertStatus(201)->json('data.id');
        $this->patchJson('/api/sales/invoices/'.$id.'/post', [], $this->ctx['headers'])->assertOk();

        return $id;
    }

    private function allocate(int $deposit, int $invoice, float $amount, ?string $date = null)
    {
        return $this->postJson('/api/sales/customer-deposits/'.$deposit.'/allocate-to-invoice/'.$invoice, array_filter(['amount' => $amount, 'allocation_date' => $date]), $this->ctx['headers']);
    }

    private function refund(int $deposit, array $data)
    {
        return $this->patchJson('/api/sales/customer-deposits/'.$deposit.'/refund', $data, $this->ctx['headers']);
    }

    private function show(int $deposit): array
    {
        return $this->getJson('/api/sales/customer-deposits/'.$deposit, $this->ctx['headers'])->assertOk()->json('data');
    }

    private function assertInvoice(int $id, string $status, float $paid, float $due): void
    {
        $invoice = SalesInvoice::query()->findOrFail($id);
        $this->assertSame([$status, $paid, $due], [$invoice->status, (float) $invoice->paid_amount, (float) $invoice->balance_due]);
    }

    private function reconciled(): void
    {
        $this->getJson('/api/sales/ar/reconciliation', $this->ctx['headers'])->assertOk()->assertJsonPath('data.is_reconciled', true);
    }

    private function account(string $code, string $name, string $type, string $normal, bool $cash = false): int
    {
        return (int) ChartOfAccount::query()->create(['account_code' => $code, 'account_name' => $name, 'account_type' => $type, 'normal_balance' => $normal, 'is_cash_bank' => $cash, 'is_active' => true])->id;
    }
}
