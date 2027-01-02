<?php

namespace Tests\Feature\Journal;

use App\Modules\Accounting\Models\JournalSettlement;
use App\Modules\CashBank\Models\CashPayment;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\Contact;
use App\Modules\Purchase\Models\VendorBill;
use App\Modules\Reports\Services\AccrualToCashBridgeService;
use App\Modules\Reports\Services\CashBasisIncomeService;
use App\Modules\Sales\Models\SalesInvoice;
use Illuminate\Testing\TestResponse;

/** Baris akun utang/piutang usaha di Jurnal Umum, Pembayaran Lainnya, dan Penerimaan Lainnya. */
class ControlAccountLinesTest extends JournalTestCase
{
    /** @var array<string,string> */
    private array $headers;

    /** @var array<string,int> */
    private array $acc;

    private int $supplier;

    private int $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $ctx = $this->setUpTenant(accountingSettingOverrides: ['transaction_workflow_mode' => 'simple_auto_post', 'auto_post_transactions' => true, 'approval_enabled' => false, 'transaction_edit_mode' => 'open']);
        $this->headers = $ctx['headers'];
        $this->acc = ['cash' => $ctx['accounts']['debit'], 'revenue' => $ctx['accounts']['credit']];
        foreach ([
            'payable' => ['2110', 'Utang Usaha', 'liability'], 'other_payable' => ['2190', 'Utang Lain-lain', 'liability'],
            'receivable' => ['1130', 'Piutang Usaha', 'asset'], 'supplies' => ['1150', 'Perlengkapan', 'asset'], 'expense' => ['6100', 'Beban Umum', 'expense'],
        ] as $key => [$code, $name, $type]) {
            $this->acc[$key] = (int) ChartOfAccount::query()->create([
                'account_code' => $code, 'account_name' => $name, 'account_type' => $type,
                'normal_balance' => in_array($type, ['asset', 'expense'], true) ? 'debit' : 'credit', 'is_active' => true,
            ])->id;
        }
        foreach (['purchase.accounts_payable' => 'payable', 'sales.accounts_receivable' => 'receivable'] as $key => $account) {
            AccountMapping::query()->updateOrCreate(['mapping_key' => $key], ['module' => explode('.', $key)[0], 'account_id' => $this->acc[$account], 'is_required' => true, 'is_active' => true]);
        }
        $this->supplier = (int) Contact::query()->create(['name' => 'Toko Jaya', 'is_supplier' => true, 'is_active' => true])->id;
        $this->customer = (int) Contact::query()->create(['name' => 'Warung Ibu Sri', 'is_customer' => true, 'is_active' => true])->id;
    }

    public function test_payable_line_needs_a_supplier_but_other_payable_does_not(): void
    {
        $this->journal([['supplies', 500000, 0], ['payable', 0, 500000]])
            ->assertStatus(422)->assertJsonPath('code', 'CONTROL_ACCOUNT_LINE_INVALID')
            ->assertJsonPath('message', 'Baris 2: pilih pemasok karena akunnya Utang Usaha.');
        $this->journal([['supplies', 500000, 0], ['payable', 0, 500000, ['contact_id' => $this->customer]]])
            ->assertStatus(422)->assertJsonPath('message', 'Baris 2: Warung Ibu Sri bukan pemasok, sedangkan akunnya Utang Usaha.');
        $this->assertSame(0, JournalEntry::query()->count());

        $this->journal([['supplies', 500000, 0], ['other_payable', 0, 500000]])->assertStatus(201);
        $this->assertSame(0, VendorBill::query()->count());
    }

    public function test_journal_payable_is_in_the_ledger_and_can_be_paid(): void
    {
        $journal = $this->buySupplies();
        $bill = VendorBill::query()->sole();
        $this->assertTrue($bill->from_journal);
        $this->assertSame($journal['journal_number'], $bill->bill_number);
        $this->assertSame('posted', $bill->status);

        $open = $this->getJson('/api/purchase/ap/open-bills', $this->headers)->assertOk()->json('data');
        $this->assertSame([500000.0], array_map('floatval', array_column($open, 'balance_due')));
        $ledger = $this->getJson("/api/purchase/ap/vendors/{$this->supplier}/ledger", $this->headers)->assertOk()->json('data.movements');
        $this->assertSame(['journal_bill', 'manual_journal', $journal['id']], [$ledger[0]['document_type'], $ledger[0]['source_type'], $ledger[0]['source_id']]);
        $this->assertReconciled();

        // Bukan faktur pembelian biasa: tidak ada di daftar, tidak dihitung sebagai pembelian, dan tidak bisa diubah dari sana.
        $this->assertSame([], $this->getJson('/api/purchase/bills', $this->headers)->assertOk()->json('data'));
        $this->assertSame([], $this->getJson('/api/reports/purchase/by-vendor?start_date=2026-01-01&end_date=2026-12-31', $this->headers)->assertOk()->json('data.rows'));
        $this->patchJson("/api/purchase/bills/{$bill->id}/void", ['reason' => 'coba'], $this->headers)->assertStatus(422)->assertJsonPath('code', 'DOCUMENT_FROM_JOURNAL');

        $this->postJson('/api/purchase/payments', [
            'vendor_id' => $this->supplier, 'payment_date' => '2026-02-01', 'cash_bank_account_id' => $this->acc['cash'], 'amount' => 200000,
            'lines' => [['vendor_bill_id' => $bill->id, 'amount' => 200000]],
        ], $this->headers)->assertStatus(201)->assertJsonPath('data.status', 'posted');
        $this->assertSame(300000.0, (float) $bill->refresh()->balance_due);
        $this->assertReconciled();

        // Sudah dibayar, jadi jurnal asalnya tidak bisa dibatalkan atau diubah.
        $this->postJson("/api/journals/{$journal['id']}/void", ['reason' => 'salah'], $this->headers)->assertStatus(422);
        $this->patchJson("/api/journals/{$journal['id']}", $this->payload([['supplies', 400000, 0], ['payable', 0, 400000, ['contact_id' => $this->supplier]]]), $this->headers)->assertStatus(422);
        $this->assertSame('partially_paid', $bill->refresh()->status);
        $this->assertReconciled();
    }

    public function test_reducing_a_payable_needs_the_bill_and_stays_within_its_balance(): void
    {
        $this->buySupplies();
        $bill = VendorBill::query()->sole();
        $line = fn (float $amount, array $extra = []): array => [['payable', $amount, 0, ['contact_id' => $this->supplier] + $extra], ['revenue', 0, $amount]];

        $this->journal($line(100000))->assertStatus(422)->assertJsonPath('message', 'Baris 1: pilih tagihan Toko Jaya yang dikurangi.');
        $this->journal($line(600000, ['vendor_bill_id' => $bill->id]))->assertStatus(422)->assertJsonPath('message', "Baris 1: melebihi sisa tagihan {$bill->bill_number}, yaitu Rp 500.000,00.");

        $settling = $this->journal($line(100000, ['vendor_bill_id' => $bill->id]))->assertStatus(201)->json('data');
        $this->assertSame([400000.0, 'partially_paid'], [(float) $bill->refresh()->balance_due, $bill->status]);
        $this->assertReconciled();

        // Umur utang per tanggal sebelum pengurangan tetap utuh.
        $this->assertSame(500000.0, (float) $this->getJson('/api/purchase/ap/aging?as_of_date=2026-01-15', $this->headers)->assertOk()->json('data.total'));

        // Diubah, lalu dibatalkan: sisa tagihan ikut kembali.
        $this->patchJson("/api/journals/{$settling['id']}", $this->payload($line(150000, ['vendor_bill_id' => $bill->id]), '2026-01-20'), $this->headers)->assertOk();
        $this->assertSame(350000.0, (float) $bill->refresh()->balance_due);
        $this->assertSame(1, JournalSettlement::query()->where('status', 'posted')->count());
        $this->assertReconciled();
        $this->postJson("/api/journals/{$settling['id']}/void", ['reason' => 'salah'], $this->headers)->assertOk();
        $this->assertSame([500000.0, 'posted'], [(float) $bill->refresh()->balance_due, $bill->status]);
        $this->assertReconciled();
    }

    public function test_editing_and_voiding_the_source_journal_updates_the_payable(): void
    {
        $journal = $this->buySupplies();
        $this->patchJson("/api/journals/{$journal['id']}", $this->payload([['supplies', 700000, 0], ['payable', 0, 700000, ['contact_id' => $this->supplier]]]), $this->headers)->assertOk();
        $bill = VendorBill::query()->sole();
        $this->assertSame([700000.0, 'posted', $journal['journal_number']], [(float) $bill->balance_due, $bill->status, $bill->bill_number]);
        $this->assertReconciled();

        $this->postJson("/api/journals/{$journal['id']}/void", ['reason' => 'salah'], $this->headers)->assertOk();
        $this->assertSame('void', $bill->refresh()->status);
        $this->assertSame([], $this->getJson('/api/purchase/ap/open-bills', $this->headers)->json('data'));
        $this->assertReconciled();
    }

    public function test_draft_journal_changes_the_ledger_only_when_posted(): void
    {
        $this->useDraftThenPost();
        $journal = $this->buySupplies();
        $this->assertSame(0, VendorBill::query()->count());
        $this->postJson("/api/journals/{$journal['id']}/post", [], $this->headers)->assertOk();
        $this->assertSame(500000.0, (float) VendorBill::query()->sole()->balance_due);
        $this->assertReconciled();
    }

    public function test_cash_documents_follow_the_same_rule(): void
    {
        $this->buySupplies();
        $bill = VendorBill::query()->sole();
        $payment = fn (array $line, array $header = []): TestResponse => $this->postJson('/api/cash-bank/cash-payments', $header + [
            'payment_date' => '2026-01-25', 'cash_bank_account_id' => $this->acc['cash'], 'amount' => 50000, 'lines' => [$line + ['amount' => 50000]],
        ], $this->headers);

        $payment(['account_id' => $this->acc['payable']])->assertStatus(422)->assertJsonPath('code', 'CONTROL_ACCOUNT_LINE_INVALID');
        $this->assertSame(0, CashPayment::query()->count());
        // Kontak di kepala dokumen dipakai bila barisnya kosong.
        $id = $payment(['account_id' => $this->acc['payable'], 'vendor_bill_id' => $bill->id], ['contact_id' => $this->supplier])->assertStatus(201)->assertJsonPath('data.status', 'posted')->json('data.id');
        $this->assertSame(450000.0, (float) $bill->refresh()->balance_due);
        $this->assertReconciled();
        $this->patchJson("/api/cash-bank/cash-payments/{$id}/void", ['reason' => 'salah'], $this->headers)->assertOk();
        $this->assertSame(500000.0, (float) $bill->refresh()->balance_due);
        $this->assertReconciled();

        // Uang masuk dari pemasok yang harus dikembalikan menambah utang.
        $this->postJson('/api/cash-bank/cash-receipts', [
            'receipt_date' => '2026-01-26', 'cash_bank_account_id' => $this->acc['cash'], 'amount' => 75000,
            'lines' => [['account_id' => $this->acc['payable'], 'amount' => 75000, 'contact_id' => $this->supplier]],
        ], $this->headers)->assertStatus(201);
        $this->assertSame(575000.0, (float) VendorBill::query()->where('status', '!=', 'void')->sum('balance_due'));
        $this->assertReconciled();
    }

    public function test_receivable_lines_work_the_same_way_and_cash_reports_still_balance(): void
    {
        // Jurnal piutang: Rp 1.000.000, Rp 800.000 di antaranya pendapatan.
        $this->journal([['receivable', 1000000, 0, ['contact_id' => $this->customer]], ['revenue', 0, 800000], ['other_payable', 0, 200000]])->assertStatus(201);
        $invoice = SalesInvoice::query()->sole();
        $this->assertSame([true, 1000000.0], [$invoice->from_journal, (float) $invoice->balance_due]);
        $this->assertSame([], $this->getJson('/api/sales/invoices', $this->headers)->assertOk()->json('data'));

        // Dilunasi sebagian lewat Penerimaan Penjualan, sebagian lewat Penerimaan Lainnya, sebagian dihapus lewat jurnal.
        $this->postJson('/api/sales/receipts', [
            'customer_id' => $this->customer, 'receipt_date' => '2026-02-01', 'cash_bank_account_id' => $this->acc['cash'], 'amount' => 500000,
            'lines' => [['sales_invoice_id' => $invoice->id, 'amount' => 500000]],
        ], $this->headers)->assertStatus(201)->assertJsonPath('data.status', 'posted');
        $this->postJson('/api/cash-bank/cash-receipts', [
            'receipt_date' => '2026-02-02', 'cash_bank_account_id' => $this->acc['cash'], 'amount' => 100000,
            'lines' => [['account_id' => $this->acc['receivable'], 'amount' => 100000, 'contact_id' => $this->customer, 'sales_invoice_id' => $invoice->id]],
        ], $this->headers)->assertStatus(201);
        $this->journal([['expense', 50000, 0], ['receivable', 0, 50000, ['contact_id' => $this->customer, 'sales_invoice_id' => $invoice->id]]], '2026-02-03')->assertStatus(201);
        $this->assertSame(350000.0, (float) $invoice->refresh()->balance_due);
        $this->assertReconciled();

        $summary = $this->getJson('/api/sales/ar/settlement-summary?start_date=2026-01-01&end_date=2026-12-31&as_of=2026-12-31', $this->headers);
        $this->assertSame([350000.0, 150000.0], [(float) $summary->assertOk()->json('data.totals.outstanding'), (float) $summary->json('data.totals.via_journal')]);

        // Hanya 80% kas yang berasal dari pendapatan, dan jembatan ke kas tetap seimbang.
        $rows = app(CashBasisIncomeService::class)->totalsByRow('2026-01-01', '2026-12-31');
        $this->assertSame(480000.0, $rows['receipt_current']);
        $bridge = app(AccrualToCashBridgeService::class)->getBridge(['start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
        $this->assertTrue($bridge['check']['balanced'], json_encode($bridge));
        $this->assertSame(600000.0, $bridge['check']['cash_per_ledger']);
    }

    public function test_old_lines_without_a_contact_are_listed_in_the_reconciliation(): void
    {
        $journal = JournalEntry::query()->create(['journal_number' => 'JU-LAMA', 'journal_date' => '2026-01-05', 'status' => 'posted', 'source_type' => 'manual_journal', 'posted_at' => now()]);
        $journal->lines()->createMany([
            ['account_id' => $this->acc['supplies'], 'debit' => 90000, 'credit' => 0, 'line_order' => 1],
            ['account_id' => $this->acc['payable'], 'debit' => 0, 'credit' => 90000, 'line_order' => 2],
        ]);
        $report = $this->getJson('/api/reports/reconciliation/ap', $this->headers)->assertOk();
        $this->assertSame(90000.0, (float) $report->json('data.without_contact.total'));
        $this->assertSame('JU-LAMA', $report->json('data.without_contact.lines.0.journal_number'));
    }

    public function test_account_can_be_marked_as_trade_payable(): void
    {
        $url = '/api/master-data/chart-of-accounts/'.$this->acc['other_payable'];
        $this->patchJson($url, ['subsidiary_type' => 'receivable'], $this->headers)->assertStatus(422);
        $this->patchJson($url, ['subsidiary_type' => 'payable'], $this->headers)->assertOk();
        $this->journal([['supplies', 1000, 0], ['other_payable', 0, 1000]])->assertStatus(422);
        $this->assertContains($this->acc['other_payable'], $this->getJson('/api/accounting/control-accounts', $this->headers)->assertOk()->json('data.payable'));
    }

    public function test_open_documents_lists_only_this_contact_and_account(): void
    {
        $this->buySupplies();
        $url = '/api/accounting/control-accounts/open-documents?type=payable&contact_id=';
        $this->assertSame([500000.0], array_map('floatval', array_column($this->getJson($url.$this->supplier, $this->headers)->assertOk()->json('data'), 'balance_due')));
        $this->assertSame([], $this->getJson($url.$this->supplier.'&account_id='.$this->acc['other_payable'], $this->headers)->json('data'));
        $this->assertSame([], $this->getJson($url.$this->customer, $this->headers)->json('data'));
    }

    /** Buku besar, buku pembantu, dan laporan rekonsiliasi per kontak harus sama. */
    private function assertReconciled(): void
    {
        foreach (['/api/purchase/ap/reconciliation', '/api/sales/ar/reconciliation'] as $url) {
            $this->assertSame(0.0, (float) $this->getJson($url, $this->headers)->assertOk()->json('data.difference'), $url);
        }
        foreach (['ap', 'ar'] as $type) {
            $report = $this->getJson("/api/reports/reconciliation/{$type}", $this->headers)->assertOk();
            $this->assertSame([0, []], [$report->json('data.summary.mismatch_count'), $report->json('data.without_contact.lines')], $type);
        }
    }

    /** @return array<string,mixed> */
    private function buySupplies(): array
    {
        return $this->journal([['supplies', 500000, 0], ['payable', 0, 500000, ['contact_id' => $this->supplier]]], '2026-01-10')->assertStatus(201)->json('data');
    }

    private function journal(array $lines, string $date = '2026-01-20'): TestResponse
    {
        return $this->postJson('/api/journals', $this->payload($lines, $date), $this->headers);
    }

    private function payload(array $lines, string $date = '2026-01-10'): array
    {
        return ['journal_date' => $date, 'description' => 'Beli perlengkapan', 'lines' => array_map(
            fn (array $line): array => ['account_id' => $this->acc[$line[0]], 'debit' => $line[1], 'credit' => $line[2]] + ($line[3] ?? []), $lines,
        )];
    }
}
