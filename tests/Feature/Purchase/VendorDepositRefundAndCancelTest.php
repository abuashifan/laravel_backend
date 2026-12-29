<?php

namespace Tests\Feature\Purchase;

use App\Modules\Journal\Models\JournalEntry;
use App\Modules\Purchase\Models\VendorBill;

/**
 * Refund sisa uang muka pemasok, pembatalan refund, dan pembatalan satu pemakaian uang muka.
 */
class VendorDepositRefundAndCancelTest extends PurchaseTestCase
{
    private array $ctx;

    private array $accounts;

    private int $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ctx = $this->setUpTenant();
        $this->accounts = $this->seedPurchaseMappings();
        $this->vendor = $this->createVendor();
    }

    public function test_refund_uses_its_own_date_and_can_be_cancelled(): void
    {
        $id = $this->deposit(100, '2026-05-20');
        $url = '/api/purchase/vendor-deposits/'.$id.'/refund';

        $this->patchJson($url, ['amount' => 40, 'refund_date' => '2026-05-19'], $this->ctx['headers'])->assertStatus(422)->assertJsonPath('code', 'REFUND_DATE_BEFORE_DEPOSIT');
        $data = $this->patchJson($url, ['amount' => 100, 'refund_date' => '2026-06-10'], $this->ctx['headers'])->assertOk()->assertJsonPath('data.status', 'refunded')->json('data');
        $journal = JournalEntry::query()->findOrFail($data['refunds'][0]['id']);
        $this->assertSame('2026-06-10', $journal->journal_date->toDateString());
        $this->assertEquals(100.0, (float) $journal->lines()->where('account_id', $this->accounts['cash'])->value('debit'));
        $this->patchJson($url, ['amount' => 1, 'refund_date' => '2026-06-10'], $this->ctx['headers'])->assertStatus(422)->assertJsonPath('code', 'VENDOR_DEPOSIT_NOT_AVAILABLE');

        $after = $this->patchJson('/api/purchase/vendor-deposits/'.$id.'/refunds/'.$journal->id.'/void', ['reason' => 'Salah'], $this->ctx['headers'])->assertOk()->json('data');
        $this->assertSame('posted', $after['status']);
        $this->assertEquals(100.0, $after['remaining_amount']);
        $this->assertSame('void', $journal->refresh()->status);
    }

    public function test_deposit_cannot_be_used_before_the_bill_or_the_deposit_date(): void
    {
        $bill = $this->bill('2026-05-20');
        $this->allocate($this->deposit(50, '2026-05-10'), $bill, 30, '2026-05-19')->assertStatus(422)->assertJsonPath('code', 'ALLOCATION_DATE_BEFORE_DOCUMENT');
        $late = $this->deposit(50, '2026-05-25');
        $this->allocate($late, $bill, 30, '2026-05-24')->assertStatus(422)->assertJsonPath('code', 'ALLOCATION_DATE_BEFORE_DEPOSIT');
        $this->allocate($late, $bill, 30)->assertOk();
        $this->assertSame('2026-05-25', $this->show($late)['allocations'][0]['date']);
    }

    public function test_cancelling_one_use_restores_only_that_bill_and_deposit(): void
    {
        $bill = $this->bill('2026-05-20');
        $grand = (float) VendorBill::query()->findOrFail($bill)->grand_total;
        $a = $this->deposit(60, '2026-05-20');
        $b = $this->deposit(40, '2026-05-20');
        $this->allocate($a, $bill, 60)->assertOk();
        $this->allocate($b, $bill, 40)->assertOk();

        $use = $this->show($b)['allocations'][0];
        $this->assertSame($bill, $use['document_id']);
        $url = '/api/purchase/vendor-deposits/'.$b.'/allocations/'.$use['id'].'/void';
        $this->patchJson($url, ['reason' => 'Salah tagihan'], $this->ctx['headers'])->assertOk()->assertJsonPath('data.status', 'posted')->assertJsonCount(0, 'data.allocations');
        $this->patchJson($url, ['reason' => 'Lagi'], $this->ctx['headers'])->assertStatus(422)->assertJsonPath('code', 'VENDOR_DEPOSIT_ALLOCATION_ALREADY_VOID');

        $fresh = VendorBill::query()->findOrFail($bill);
        $this->assertSame(['partially_paid', 60.0, 60.0, $grand - 60], [$fresh->status, (float) $fresh->paid_amount, (float) $fresh->applied_vendor_deposit_amount, (float) $fresh->balance_due]);
        $this->assertSame('fully_allocated', $this->show($a)['status']);
        $this->assertSame('posted', JournalEntry::query()->findOrFail($fresh->deposit_allocation_journal_entry_id)->status);
        $this->getJson('/api/purchase/ap/reconciliation', $this->ctx['headers'])->assertOk()->assertJsonPath('data.is_reconciled', true);
    }

    public function test_voiding_one_of_two_bills_keeps_the_deposit_partially_allocated(): void
    {
        $id = $this->deposit(100, '2026-05-20');
        $first = $this->bill('2026-05-20');
        $this->allocate($id, $first, 40)->assertOk();
        $this->allocate($id, $this->bill('2026-05-20'), 60)->assertOk();
        // Lewat layanan void tagihan, bukan pembatalan per pemakaian.
        $this->patchJson('/api/purchase/bills/'.$first.'/void', ['reason' => 'Batal'], $this->ctx['headers'])->assertOk();

        $this->assertSame('partially_allocated', $this->show($id)['status']);
    }

    private function deposit(float $amount, string $date): int
    {
        $id = $this->postJson('/api/purchase/vendor-deposits', ['vendor_id' => $this->vendor, 'deposit_date' => $date, 'cash_bank_account_id' => $this->accounts['cash'], 'amount' => $amount], $this->ctx['headers'])->assertStatus(201)->json('data.id');
        $this->patchJson('/api/purchase/vendor-deposits/'.$id.'/post', [], $this->ctx['headers'])->assertOk();

        return $id;
    }

    private function bill(string $date): int
    {
        $id = $this->postJson('/api/purchase/bills', $this->vendorBillPayload(['vendor_id' => $this->vendor, 'bill_date' => $date, 'is_taxable' => false]), $this->ctx['headers'])->assertStatus(201)->json('data.id');
        $this->patchJson('/api/purchase/bills/'.$id.'/post', [], $this->ctx['headers'])->assertOk();

        return $id;
    }

    private function allocate(int $deposit, int $bill, float $amount, ?string $date = null)
    {
        return $this->postJson('/api/purchase/vendor-deposits/'.$deposit.'/allocate-to-bill/'.$bill, array_filter(['amount' => $amount, 'allocation_date' => $date]), $this->ctx['headers']);
    }

    private function show(int $deposit): array
    {
        return $this->getJson('/api/purchase/vendor-deposits/'.$deposit, $this->ctx['headers'])->assertOk()->json('data');
    }
}
