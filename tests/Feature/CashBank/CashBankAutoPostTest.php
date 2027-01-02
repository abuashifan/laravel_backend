<?php

namespace Tests\Feature\CashBank;

use App\Modules\Accounting\Services\FiscalYearService;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Shared\Models\AccountingPeriod;
use App\Shared\Models\Company;
use App\Shared\Models\CompanyAccountingSetting;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Journal\JournalTestCase;

class CashBankAutoPostTest extends JournalTestCase
{
    private const AUTO = ['transaction_workflow_mode' => 'simple_auto_post', 'auto_post_transactions' => true, 'approval_enabled' => false];

    public static function documents(): array
    {
        return [
            'pembayaran lainnya' => ['cash-payments', 'cash_payment', 'cash_payments'],
            'penerimaan lainnya' => ['cash-receipts', 'cash_receipt', 'cash_receipts'],
            'transfer bank' => ['bank-transfers', 'bank_transfer', 'bank_transfers'],
        ];
    }

    #[DataProvider('documents')]
    public function test_document_is_posted_on_save_in_auto_post_mode(string $route, string $source, string $table): void
    {
        [$headers, $payload] = $this->prepare($route, self::AUTO);

        $document = $this->postJson("/api/cash-bank/{$route}", $payload, $headers)
            ->assertCreated()->assertJsonPath('data.status', 'posted')->json('data');

        $journal = JournalEntry::query()->with('lines')->where('source_type', $source)->where('source_id', $document['id'])->sole();
        $this->assertSame($document['journal_entry_id'], $journal->id);
        $this->assertEquals([250_000, 250_000], [$journal->lines->sum('debit'), $journal->lines->sum('credit')]);

        // Klien lama yang masih memanggil Post sesudah menyimpan tidak membuat jurnal kedua.
        $this->patchJson("/api/cash-bank/{$route}/{$document['id']}/post", [], $headers)->assertOk()->assertJsonPath('data.status', 'posted');
        $this->assertSame(1, JournalEntry::query()->where('source_type', $source)->count());
    }

    #[DataProvider('documents')]
    public function test_document_stays_draft_in_the_other_modes(string $route, string $source, string $table): void
    {
        foreach ([
            ['transaction_workflow_mode' => 'draft_then_post', 'auto_post_transactions' => false, 'approval_enabled' => false],
            ['transaction_workflow_mode' => 'draft_approve_post', 'auto_post_transactions' => false, 'approval_enabled' => true],
            ['approval_enabled' => true] + self::AUTO,
        ] as $mode) {
            [$headers, $payload] = $this->prepare($route, $mode);
            $this->postJson("/api/cash-bank/{$route}", $payload, $headers)->assertCreated()->assertJsonPath('data.status', 'draft');
            $this->assertSame(0, JournalEntry::query()->count());
        }
    }

    #[DataProvider('documents')]
    public function test_rejected_posting_leaves_no_draft_behind(string $route, string $source, string $table): void
    {
        [$headers, $payload] = $this->prepare($route, self::AUTO);
        $company = Company::query()->findOrFail((int) $headers['X-Company-ID']);
        app(FiscalYearService::class)->getOrCreateActiveFiscalYear($company, 2026);
        AccountingPeriod::query()->where('company_id', $company->id)->where('period_year', 2026)->where('period_month', 1)->update(['status' => 'closed', 'closed_at' => now()]);

        $this->postJson("/api/cash-bank/{$route}", $payload, $headers)->assertUnprocessable()->assertJsonPath('code', 'TRANSACTION_PERIOD_LOCKED');
        $this->assertSame(0, DB::connection('tenant')->table($table)->count());
        $this->assertSame(0, JournalEntry::query()->count());
    }

    /** @return array{0: array<string,string>, 1: array<string,mixed>} */
    private function prepare(string $route, array $mode): array
    {
        $ctx = $this->setUpTenant(role: 'finance');
        CompanyAccountingSetting::query()->where('company_id', $ctx['company']->id)->update($mode);
        $cash = $ctx['accounts']['debit'];
        $bank = ChartOfAccount::query()->create([
            'account_code' => '1010', 'account_name' => 'Bank', 'account_type' => 'asset', 'normal_balance' => 'debit',
            'is_cash_bank' => true, 'is_active' => true, 'is_system_default' => false,
        ])->id;
        $lines = ['cash_bank_account_id' => $cash, 'amount' => 250_000, 'lines' => [['account_id' => $ctx['accounts']['credit'], 'amount' => 250_000]]];

        return [$ctx['headers'], match ($route) {
            'cash-payments' => ['payment_date' => '2026-01-11'] + $lines,
            'cash-receipts' => ['receipt_date' => '2026-01-11'] + $lines,
            'bank-transfers' => ['transfer_date' => '2026-01-11', 'from_cash_bank_account_id' => $cash, 'to_cash_bank_account_id' => $bank, 'amount' => 250_000],
        }];
    }
}
