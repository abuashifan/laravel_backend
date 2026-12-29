<?php

namespace Tests\Feature;

use App\Modules\CashBank\Models\BankTransfer;
use App\Modules\CashBank\Models\CashReceipt;
use App\Modules\CashBank\Services\BankTransferService;
use App\Modules\CashBank\Services\CashReceiptService;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\Journal\Services\JournalEntryService;
use App\Modules\Purchase\Models\PurchaseReturn;
use App\Modules\Purchase\Models\VendorBill;
use App\Modules\Purchase\Models\VendorDeposit;
use App\Modules\Purchase\Services\PurchaseReturnService;
use App\Modules\Purchase\Services\VendorBillService;
use App\Modules\Purchase\Services\VendorDepositService;
use App\Shared\Exceptions\ApiException;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Tests\Feature\Purchase\PurchaseTestCase;

/**
 * Dua orang menekan tombol yang sama bersamaan: keduanya sudah membaca dokumen
 * sebelum salah satunya selesai. Ditiru dengan dua salinan model yang dibaca
 * lebih dulu, sehingga salinan kedua masih membawa status lama.
 * Antrean kuncinya sendiri dibuktikan di tests/TenantPgsql/DocumentLockConcurrencyTest.
 */
class SimultaneousDocumentActionTest extends PurchaseTestCase
{
    /** @var array<string,mixed> */
    private array $headers;

    /** @var array<string,int|null> */
    private array $accounts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->headers = $this->setUpTenant()['headers'];
        $this->accounts = $this->seedPurchaseMappings();
    }

    public function test_manual_journal_is_posted_and_voided_once(): void
    {
        [$first, $second] = $this->twoCopies(JournalEntry::class, $this->journal());
        $service = app(JournalEntryService::class);

        $service->post($first);
        $this->assertRejected(fn () => $service->post($second));

        [$first, $second] = $this->twoCopies(JournalEntry::class, $first->id);
        $service->void($first, 'Salah input');
        $this->assertRejected(fn () => $service->void($second, 'Salah input'));
    }

    public function test_journal_edited_by_two_people_keeps_one_set_of_lines(): void
    {
        [$first, $second] = $this->twoCopies(JournalEntry::class, $this->journal());
        $service = app(JournalEntryService::class);

        $service->updateManual($first, $this->journalPayload(200));
        $service->updateManual($second, $this->journalPayload(300));

        $journal = JournalEntry::query()->with('lines')->findOrFail($first->id);
        $this->assertCount(2, $journal->lines);
        $this->assertSame(300.0, (float) $journal->lines->sum('debit'));
        $this->assertSame(3, (int) $journal->revision_no);
    }

    public function test_cash_receipt_and_bank_transfer_are_journaled_once(): void
    {
        $bank = $this->createAccount('asset', 'BANK-'.uniqid(), true);
        $receipt = $this->create('/api/cash-bank/cash-receipts', [
            'receipt_date' => '2026-05-20', 'cash_bank_account_id' => $this->accounts['cash'], 'amount' => 50,
            'lines' => [['account_id' => $this->accounts['expense'], 'amount' => 50]],
        ]);
        $transfer = $this->create('/api/cash-bank/bank-transfers', [
            'transfer_date' => '2026-05-20', 'from_cash_bank_account_id' => $this->accounts['cash'],
            'to_cash_bank_account_id' => $bank, 'amount' => 50,
        ]);

        foreach ([[CashReceipt::class, $receipt, CashReceiptService::class, 'cash_receipt'], [BankTransfer::class, $transfer, BankTransferService::class, 'bank_transfer']] as [$model, $id, $service, $source]) {
            [$first, $second, $third] = $this->twoCopies($model, $id);
            app($service)->post($first);
            app($service)->post($second);
            $this->assertSame(1, $this->postedJournals($source, $id), $source);

            app($service)->void($first, 'Salah input');
            $this->assertRejected(fn () => app($service)->update($third, ['amount' => 70]));
            $this->assertSame(0, $this->postedJournals($source, $id), $source);
        }
    }

    public function test_vendor_bill_is_posted_once(): void
    {
        [$first, $second] = $this->twoCopies(VendorBill::class, $this->bill());

        app(VendorBillService::class)->post($first);
        $this->assertRejected(fn () => app(VendorBillService::class)->post($second));
        $this->assertSame(1, $this->postedJournals('vendor_bill', $first->id));
    }

    public function test_vendor_deposit_is_posted_and_refunded_once(): void
    {
        $id = $this->create('/api/purchase/vendor-deposits', [
            'vendor_id' => $this->createVendor(), 'deposit_date' => '2026-05-20', 'cash_bank_account_id' => $this->accounts['cash'], 'amount' => 100,
        ]);
        $service = app(VendorDepositService::class);

        [$first, $second] = $this->twoCopies(VendorDeposit::class, $id);
        $service->post($first);
        $this->assertRejected(fn () => $service->post($second));

        [$first, $second] = $this->twoCopies(VendorDeposit::class, $id);
        $service->refund($first, 100, '2026-05-20');
        $this->assertRejected(fn () => $service->refund($second, 100, '2026-05-20'));
        $this->assertSame(0.0, (float) $first->refresh()->remaining_amount);
    }

    public function test_return_cannot_be_posted_twice_or_after_its_bill_is_void(): void
    {
        $billId = $this->bill();
        $this->patchJson('/api/purchase/bills/'.$billId.'/post', [], $this->headers)->assertOk();
        $service = app(PurchaseReturnService::class);

        [$first, $second] = $this->twoCopies(PurchaseReturn::class, $this->create('/api/purchase/returns/from-bill/'.$billId));
        $service->post($first);
        $this->assertRejected(fn () => $service->post($second));
        $this->assertSame(1, $this->postedJournals('purchase_return', $first->id));

        $service->void($first, 'Salah input');
        $late = $this->twoCopies(PurchaseReturn::class, $this->create('/api/purchase/returns/from-bill/'.$billId))[0];
        $this->patchJson('/api/purchase/bills/'.$billId.'/void', ['reason' => 'Salah input'], $this->headers)->assertOk();
        $this->assertRejected(fn () => $service->post($late), 'SOURCE_DOCUMENT_NOT_ACTIVE');
    }

    public function test_bill_paid_through_payment_lines_cannot_be_voided(): void
    {
        $billId = $this->bill();
        $this->patchJson('/api/purchase/bills/'.$billId.'/post', [], $this->headers)->assertOk();
        $bill = VendorBill::query()->findOrFail($billId);
        $payment = $this->create('/api/purchase/payments', [
            'payment_date' => '2026-05-20', 'vendor_id' => $bill->vendor_id, 'cash_bank_account_id' => $this->accounts['cash'],
            'amount' => (float) $bill->grand_total, 'lines' => [['vendor_bill_id' => $billId, 'amount' => (float) $bill->grand_total]],
        ]);
        $this->patchJson('/api/purchase/payments/'.$payment.'/post', [], $this->headers)->assertOk();

        $this->patchJson('/api/purchase/bills/'.$billId.'/void', ['reason' => 'Salah input'], $this->headers)
            ->assertStatus(422)
            ->assertJsonPath('code', 'VENDOR_BILL_HAS_PAYMENT');
    }

    /**
     * @param  class-string<Model>  $model
     * @return list<Model>
     */
    private function twoCopies(string $model, int $id): array
    {
        return [$model::query()->findOrFail($id), $model::query()->findOrFail($id), $model::query()->findOrFail($id)];
    }

    private function assertRejected(Closure $action, ?string $code = null): void
    {
        try {
            $action();
        } catch (ApiException $e) {
            if ($code !== null) {
                $this->assertSame($code, $e->codeName);
            }
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Aksi kedua pada dokumen yang sama seharusnya ditolak.');
    }

    private function postedJournals(string $source, int $id): int
    {
        return JournalEntry::query()->where('source_type', $source)->where('source_id', $id)->where('status', 'posted')->count();
    }

    /** @param  array<string,mixed>  $payload */
    private function create(string $url, array $payload = []): int
    {
        return (int) $this->postJson($url, $payload, $this->headers)->assertStatus(201)->json('data.id');
    }

    private function bill(): int
    {
        return $this->create('/api/purchase/bills', $this->vendorBillPayload(['is_taxable' => false]));
    }

    private function journal(): int
    {
        return $this->create('/api/journals', $this->journalPayload(100));
    }

    /** @return array<string,mixed> */
    private function journalPayload(float $amount): array
    {
        $this->accounts['equity'] ??= $this->createAccount('equity', 'EQ-'.uniqid());

        return ['journal_date' => '2026-05-20', 'lines' => [
            ['account_id' => $this->accounts['expense'], 'debit' => $amount],
            ['account_id' => $this->accounts['equity'], 'credit' => $amount],
        ]];
    }
}
