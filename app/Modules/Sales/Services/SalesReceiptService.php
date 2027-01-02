<?php

namespace App\Modules\Sales\Services;

use App\Modules\Journal\Models\JournalEntry;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesReceipt;
use App\Modules\Sales\Services\Concerns\HandlesSalesDocuments;
use App\Modules\Tax\Models\TaxWithholding;
use App\Modules\Tax\Services\WithholdingService;
use App\Shared\Api\AppliesListQuery;
use App\Shared\Audit\AuditLogService;
use App\Shared\DocumentNumbering\DocumentNumberService;
use App\Shared\DocumentNumbering\DocumentType;
use App\Shared\Exceptions\ApiException;
use App\Shared\Tenant\TenantContext;
use App\Shared\TransactionLifecycle\ChangesTransactionDocuments;
use App\Shared\TransactionLifecycle\DocumentLock;
use App\Shared\TransactionLifecycle\ExternalReferenceCheck;
use App\Shared\TransactionLifecycle\TracksDocumentHistory;
use App\Shared\TransactionLifecycle\TransactionDateGuardService;
use App\Shared\TransactionLifecycle\TransactionDependents;
use App\Shared\TransactionLifecycle\TransactionModule;
use App\Shared\TransactionLifecycle\TransactionPolicyService;
use App\Shared\TransactionLifecycle\TransactionVoidEffectService;
use App\Shared\Validation\BusinessReferenceValidator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class SalesReceiptService
{
    use AppliesListQuery;
    use ChangesTransactionDocuments;
    use HandlesSalesDocuments;
    use TracksDocumentHistory;

    protected array $listSearchable = ['receipt_number', 'external_reference'];

    protected array $listSearchableRelations = ['customer' => ['name', 'contact_code']];

    protected string $listDateColumn = 'receipt_date';

    protected string $listStatusColumn = 'status';

    protected string $listAmountColumn = 'amount';

    protected array $listDefaultSort = ['receipt_date' => 'desc', 'id' => 'desc'];

    protected array $listSortable = ['receipt_number', 'receipt_date', 'status', 'created_at'];

    public function __construct(private readonly TenantContext $tenantContext, private readonly DocumentNumberService $documentNumberService, private readonly TransactionDateGuardService $dateGuardService, private readonly TransactionVoidEffectService $voidEffectService, private readonly SalesAccountResolverService $accountResolver, private readonly CustomerDepositService $depositService, private readonly ARSubsidiaryLedgerService $ledgerService, private readonly WithholdingService $withholdings, private readonly ?AuditLogService $auditLogService = null) {}

    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator|Collection<int,SalesReceipt>
     */
    public function list(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = SalesReceipt::query()->with('customer', 'salesInvoice', 'cashBankAccount');

        if (! empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }

        return $this->applyListQuery($query, $filters);
    }

    public function find(int $id): SalesReceipt
    {
        return SalesReceipt::query()->with('lines.salesInvoice', 'lines.settlementDiscountAccount', 'customer', 'salesInvoice', 'cashBankAccount')->findOrFail($id);
    }

    public function create(array $data): SalesReceipt
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }
        $this->ensureCustomerExists((int) $data['customer_id']);
        $data = ExternalReferenceCheck::apply($data, new SalesReceipt, 'receipt_number', 'receipt_date', 'customer_id');

        return DB::connection('tenant')->transaction(function () use ($company, $data) {
            $receipt = SalesReceipt::query()->create(array_merge(Arr::except($data, ['lines']), ['receipt_number' => $this->documentNumberService->generate($company, DocumentType::SALES_RECEIPT, (string) $data['receipt_date']), 'status' => 'draft', 'created_by' => auth()->id()]));
            $receipt->lines()->createMany(isset($data['lines']) ? $this->withholdings->describeReceived($data['lines'], (string) $data['receipt_date']) : [['sales_invoice_id' => $data['sales_invoice_id'] ?? null, 'amount' => $data['amount'], 'description' => $data['notes'] ?? null]]);
            $receipt = $receipt->refresh()->load('lines', 'customer', 'salesInvoice');

            return $this->shouldAutoPostOnCreateAccountingWorkflow() ? $this->post($receipt) : $receipt;
        });
    }

    public function post(SalesReceipt $receipt): SalesReceipt
    {
        return DB::connection('tenant')->transaction(function () use ($receipt) {
            $receipt = SalesReceipt::query()->lockForUpdate()->findOrFail($receipt->id);
            if ($receipt->status !== 'draft') {
                throw ApiException::make('DOCUMENT_ALREADY_POSTED', 'Hanya dokumen draf yang bisa diposting.', 422);
            }
            $this->guardDate((string) $receipt->receipt_date);
            $allocations = $this->validatedAllocations($receipt);
            $journal = $this->journal($receipt, $allocations);
            $receipt->status = 'posted';
            $receipt->journal_entry_id = $journal->id;
            $receipt->posted_by = auth()->id();
            $receipt->posted_at = now();
            $receipt->save();
            foreach ($allocations as $allocation) {
                $this->applyToInvoiceAmount($allocation['invoice'], $allocation['amount'], $allocation['discount'], $allocation['withheld']);
            }
            $this->withholdings->record([
                'direction' => TaxWithholding::RECEIVED, 'source_type' => 'sales_receipt', 'source_id' => (int) $receipt->id,
                'source_number' => $receipt->receipt_number, 'date' => $receipt->receipt_date->toDateString(), 'contact_id' => (int) $receipt->customer_id,
            ], $receipt->lines);

            return $receipt->refresh()->load('lines', 'customer', 'salesInvoice');
        });
    }

    public function void(SalesReceipt $receipt, ?string $reason = null): SalesReceipt
    {
        $reason = $this->voidEffectService->requireReason($reason);

        return DB::connection('tenant')->transaction(function () use ($receipt, $reason) {
            $receipt = SalesReceipt::query()->lockForUpdate()->findOrFail($receipt->id);
            if ($receipt->status === 'void') {
                throw ApiException::make('SALES_RECEIPT_ALREADY_VOID', 'Sales receipt already void.', 422);
            }
            $this->guardDate((string) $receipt->receipt_date, 'void');
            $dependents = $this->dependents($receipt);
            if ($dependents !== []) {
                throw ApiException::make('TRANSACTION_HAS_DEPENDENCY', 'Batalkan rekonsiliasi bank sebelum membatalkan penerimaan ini.', 422, ['dependents' => $dependents]);
            }
            $journalIds = $this->reversePostingEffects($receipt, $reason);
            $receipt->status = 'void';
            $receipt->voided_by = auth()->id();
            $receipt->voided_at = now();
            $receipt->void_reason = $reason;
            $receipt->save();
            $this->auditSales($this->auditLogService, 'sales_receipt.voided', 'sales', $receipt, 'receipt_number', ['reason' => $reason, 'voided_journal_ids' => $journalIds]);

            return $receipt->refresh();
        });
    }

    /**
     * Edit penerimaan menurut mode lock/open. Draft diedit langsung; yang sudah
     * posted (mode open) dibatalkan dulu efeknya -- jurnal lama di-void, saldo
     * faktur dikembalikan -- lalu diedit dan diposting ulang dengan nomor sama.
     */
    public function update(SalesReceipt $receipt, array $data): SalesReceipt
    {
        return DocumentLock::run($receipt, function () use ($receipt, $data): SalesReceipt {
            return $this->withDocumentHistory($receipt, fn (): SalesReceipt => $this->applyUpdate($receipt, $data));
        });
    }

    private function applyUpdate(SalesReceipt $receipt, array $data): SalesReceipt
    {
        $data = ExternalReferenceCheck::apply($data, $receipt, 'receipt_number', 'receipt_date', 'customer_id');

        return DB::connection('tenant')->transaction(function () use ($receipt, $data) {
            $receipt = SalesReceipt::query()->lockForUpdate()->findOrFail($receipt->id);
            $this->changePolicy()->assertDocumentChange(
                TransactionPolicyService::CHANGE_EDIT,
                TransactionModule::SALES,
                (string) $receipt->status,
                $this->dependents($receipt),
                $receipt->receipt_date?->toDateString(),
            );
            $wasPosted = $receipt->status === 'posted';
            if ($wasPosted) {
                $this->reopenToDraft($receipt, 'Diedit setelah posting');
            }
            $receipt = $this->updateDraft($receipt->refresh(), $data);

            return $wasPosted ? $this->post($receipt) : $receipt;
        });
    }

    /**
     * Hapus penerimaan. Draft dihapus permanen; yang sudah posted di-void lalu
     * ditandai terhapus.
     */
    public function delete(SalesReceipt $receipt, ?string $reason = null): void
    {
        DocumentLock::run($receipt, function () use ($receipt, $reason): void {
            $this->changePolicy()->assertDocumentChange(
                TransactionPolicyService::CHANGE_DELETE,
                TransactionModule::SALES,
                (string) $receipt->status,
                $this->dependents($receipt),
                $receipt->receipt_date?->toDateString(),
            );

            $reason = trim((string) $reason);

            if ($receipt->status === 'draft') {
                $this->auditSales($this->auditLogService, 'sales_receipt.deleted', 'sales', $receipt, 'receipt_number', ['reason' => $reason, 'permanent' => true]);
                $receipt->lines()->delete();
                $receipt->forceDelete();

                return;
            }

            $voided = $this->void($receipt, $this->deleteVoidReason($reason));
            $this->markVoidedDocumentDeleted($voided, $reason);
            $this->auditSales($this->auditLogService, 'sales_receipt.deleted', 'sales', $voided, 'receipt_number', ['reason' => $reason, 'permanent' => false]);
        });
    }

    /**
     * @return list<string>
     */
    public function dependents(SalesReceipt $receipt): array
    {
        return app(TransactionDependents::class)->reconciledSource('sales_receipt', (int) $receipt->id);
    }

    private function updateDraft(SalesReceipt $receipt, array $data): SalesReceipt
    {
        $this->ensureCustomerExists((int) ($data['customer_id'] ?? $receipt->customer_id));
        $header = $data;
        unset($header['lines'], $header['receipt_number'], $header['status']);

        $receipt->fill($header);
        $receipt->save();
        $receipt->lines()->delete();
        $receipt->lines()->createMany(isset($data['lines']) ? $this->withholdings->describeReceived($data['lines'], $receipt->receipt_date->toDateString()) : [['sales_invoice_id' => $receipt->sales_invoice_id, 'amount' => $receipt->amount, 'description' => $receipt->notes]]);
        $receipt = $receipt->refresh()->load('lines', 'customer', 'salesInvoice');
        $this->auditSales($this->auditLogService, 'sales_receipt.updated', 'sales', $receipt, 'receipt_number');

        return $receipt;
    }

    /**
     * Batalkan efek posting penerimaan: jurnal di-void (tetap tersimpan) dan
     * jumlah terbayar faktur dikembalikan. Dipakai void & edit-setelah-posting.
     *
     * @return array<int>
     */
    private function reversePostingEffects(SalesReceipt $receipt, string $reason): array
    {
        $journalIds = $this->voidEffectService->voidJournalsForSource('sales_receipt', (int) $receipt->id, $reason);
        $this->withholdings->cancel('sales_receipt', (int) $receipt->id);
        if ($receipt->status === 'posted') {
            $receipt->loadMissing('lines');
            foreach ($receipt->lines->sortBy('sales_invoice_id') as $line) {
                if (! $line->sales_invoice_id) {
                    continue;
                }
                $invoice = SalesInvoice::query()->lockForUpdate()->find($line->sales_invoice_id);
                if ($invoice && $invoice->status !== 'void') {
                    $amount = (float) $line->amount;
                    $discount = (float) $line->settlement_discount_amount;
                    $withheld = (float) $line->withholding_amount;
                    $invoice->paid_amount = max(0, round((float) $invoice->paid_amount - $amount, 2));
                    $invoice->settlement_discount_amount = max(0, round((float) $invoice->settlement_discount_amount - $discount, 2));
                    $invoice->withheld_amount = max(0, round((float) $invoice->withheld_amount - $withheld, 2));
                    $maximumDue = round((float) $invoice->grand_total - (float) $invoice->returned_amount - (float) $invoice->paid_amount
                        - (float) $invoice->settlement_discount_amount - (float) $invoice->withheld_amount, 2);
                    $invoice->balance_due = max(0, min($maximumDue, round((float) $invoice->balance_due + $amount + $discount + $withheld, 2)));
                    if ((float) $invoice->balance_due === 0.0) {
                        $invoice->status = ((float) $invoice->paid_amount > 0 ? 'paid' : 'returned');
                    } else {
                        $invoice->status = $invoice->paid_amount > 0 ? 'partially_paid' : 'posted';
                    }
                    $invoice->save();
                }
            }
        }

        return $journalIds;
    }

    private function reopenToDraft(SalesReceipt $receipt, string $reason): void
    {
        $this->guardDate((string) $receipt->receipt_date, 'void');
        $this->reversePostingEffects($receipt, $reason);
        $receipt->status = 'draft';
        $receipt->journal_entry_id = null;
        $receipt->posted_by = null;
        $receipt->posted_at = null;
        $receipt->save();
        $this->auditSales($this->auditLogService, 'sales_receipt.reopened', 'sales', $receipt, 'receipt_number', ['reason' => $reason]);
    }

    public function applyToInvoice(SalesReceipt $receipt, SalesInvoice $invoice): void
    {
        $this->applyToInvoiceAmount($invoice, (float) $receipt->amount);
    }

    public function applyToInvoiceAmount(SalesInvoice $invoice, float $amount, float $discount = 0.0, float $withheld = 0.0): void
    {
        $invoice->paid_amount = round((float) $invoice->paid_amount + $amount, 2);
        $invoice->settlement_discount_amount = round((float) $invoice->settlement_discount_amount + $discount, 2);
        $invoice->withheld_amount = round((float) $invoice->withheld_amount + $withheld, 2);
        $invoice->balance_due = max(0, round((float) $invoice->balance_due - $amount - $discount - $withheld, 2));
        $invoice->status = $invoice->balance_due <= 0 ? 'paid' : 'partially_paid';
        $invoice->save();
    }

    public function customerContext(int $customerId): array
    {
        $openInvoices = $this->ledgerService->openInvoices(['customer_id' => $customerId]);
        $available = $this->depositService->availableForCustomer($customerId);
        $officialArBalance = round((float) collect($openInvoices)->sum('balance_due'), 2);
        $unappliedDeposit = (float) $available['unapplied_total'];

        return [
            'customer_id' => $customerId,
            'gross_ar_outstanding' => $officialArBalance,
            'official_ar_balance' => $officialArBalance,
            'unapplied_deposit_total' => $unappliedDeposit,
            'net_customer_exposure' => round($officialArBalance - $unappliedDeposit, 2),
            'open_invoices' => $openInvoices,
            'available_deposits' => $available['deposits'],
        ];
    }

    public function updateInvoicePaymentStatus(SalesInvoice $invoice): SalesInvoice
    {
        $invoice->status = (float) $invoice->balance_due <= 0 ? 'paid' : ((float) $invoice->paid_amount > 0 ? 'partially_paid' : $invoice->status);
        $invoice->save();

        return $invoice->refresh();
    }

    private function guardDate(string $date, string $action = 'post'): void
    {
        $check = $this->dateGuardService->check($date, $action, 'sales');
        if ($check->denied()) {
            $arr = $check->toArray();
            throw ApiException::make((string) $arr['code'], (string) $arr['message'], 422, (array) $arr['reasons'], (array) $arr['meta']);
        }
    }

    private function journal(SalesReceipt $receipt, array $allocations): JournalEntry
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        } $journal = JournalEntry::query()->create(['journal_number' => $this->documentNumberService->generate($company, DocumentType::JOURNAL_ENTRY, (string) $receipt->receipt_date), 'journal_date' => $receipt->receipt_date, 'description' => 'Sales receipt '.$receipt->receipt_number, 'status' => 'posted', 'revision_no' => 1, 'source_type' => 'sales_receipt', 'source_id' => $receipt->id, 'source_number' => $receipt->receipt_number, 'source_revision' => 1, 'source_module' => 'sales', 'is_system_generated' => true, 'created_by' => auth()->id(), 'posted_by' => auth()->id(), 'posted_at' => now()]);
        $lines = [['account_id' => $receipt->cash_bank_account_id, 'description' => 'Cash/Bank', 'debit' => $receipt->amount, 'credit' => 0, 'line_order' => 1]];
        $grouped = [];
        foreach ($allocations as $allocation) {
            $ar = $this->accountResolver->resolveInvoiceReceivableAccountId($allocation['invoice']);
            $grouped[$ar] = ($grouped[$ar] ?? 0.0) + $allocation['amount'] + $allocation['discount'] + $allocation['withheld'];
        }
        foreach ($grouped as $accountId => $amount) {
            $lines[] = ['account_id' => (int) $accountId, 'description' => 'Accounts Receivable', 'debit' => 0, 'credit' => round((float) $amount, 2), 'line_order' => count($lines) + 1];
        }

        foreach ($allocations as $allocation) {
            foreach ($allocation['discount_lines'] as $line) {
                $description = 'Potongan pelunasan '.$allocation['invoice']->invoice_number;
                if ($line['note'] !== null) {
                    $description .= ' — '.$line['note'];
                }
                $lines[] = [
                    'account_id' => $line['account_id'],
                    'description' => mb_substr($description, 0, 255),
                    'debit' => $line['amount'], 'credit' => 0,
                    'line_order' => count($lines) + 1,
                ];
            }
        }
        foreach ($receipt->lines as $line) {
            if ((float) $line->withholding_amount > 0) {
                $lines[] = [
                    'account_id' => $this->withholdings->receivedAccount($line->withholding_code),
                    'description' => 'PPh dipotong pelanggan '.($line->salesInvoice?->invoice_number ?? $receipt->receipt_number),
                    'debit' => $line->withholding_amount, 'credit' => 0,
                    'line_order' => count($lines) + 1,
                ];
            }
        }
        $journal->lines()->createMany($lines);

        return $journal->refresh();
    }

    private function validatedAllocations(SalesReceipt $receipt): array
    {
        $validator = app(BusinessReferenceValidator::class);
        $validator->customer((int) $receipt->customer_id);
        $cash = $validator->account((int) $receipt->cash_bank_account_id, ['asset']);
        if (! $cash->isCashBank()) {
            throw ApiException::make('CASH_BANK_ACCOUNT_NOT_VALID', 'Cash/bank account must be active cash or bank account.', 422);
        }

        $receipt->loadMissing('lines');
        $lines = $receipt->lines;
        if ($lines->isEmpty()) {
            throw ApiException::make('PAYMENT_LINES_REQUIRED', 'Receipt lines are required.', 422);
        }

        $total = round((float) $lines->sum('amount'), 2);
        if (abs($total - (float) $receipt->amount) > 0.0001) {
            throw ApiException::make('PAYMENT_TOTAL_MISMATCH', 'Total line amount must match receipt amount.', 422);
        }

        foreach ($lines as $line) {
            if ((float) $line->amount <= 0 || (float) $line->settlement_discount_amount < 0 || (float) $line->withholding_amount < 0) {
                throw ApiException::make('PAYMENT_AMOUNT_INVALID', 'Jumlah kas per baris wajib positif. Potongan dan PPh tidak boleh negatif.', 422);
            }
        }

        $allocations = [];
        foreach ($lines->groupBy('sales_invoice_id')->sortKeys() as $id => $invoiceLines) {
            $amount = round((float) $invoiceLines->sum('amount'), 2);
            $discount = round((float) $invoiceLines->sum('settlement_discount_amount'), 2);
            $withheld = round((float) $invoiceLines->sum('withholding_amount'), 2);
            $invoice = SalesInvoice::query()->lockForUpdate()->find($id);
            if (! $invoice || ! in_array($invoice->status, ['posted', 'partially_paid'], true)) {
                throw ApiException::make('SALES_INVOICE_NOT_PAYABLE', 'Sales invoice must be posted before payment.', 422);
            }
            if ((int) $invoice->customer_id !== (int) $receipt->customer_id) {
                throw ApiException::make('PAYMENT_CUSTOMER_MISMATCH', 'Receipt invoice customer must match receipt customer.', 422);
            }
            if (round($amount + $discount + $withheld, 2) > (float) $invoice->balance_due) {
                throw ApiException::make('OVERPAYMENT_NOT_ALLOWED', 'Jumlah kas, potongan, dan PPh yang dipotong melebihi sisa faktur.', 422);
            }
            $discountLines = [];
            foreach ($invoiceLines as $line) {
                if ((float) $line->settlement_discount_amount <= 0) {
                    continue;
                }
                if (! $line->settlement_discount_account_id) {
                    throw ApiException::make('SETTLEMENT_DISCOUNT_ACCOUNT_REQUIRED', 'Pilih akun untuk potongan pelunasan.', 422);
                }
                $account = $validator->account((int) $line->settlement_discount_account_id, ['expense', 'revenue']);
                $discountLines[] = [
                    'account_id' => (int) $account->id,
                    'amount' => (float) $line->settlement_discount_amount,
                    'note' => $line->settlement_discount_note,
                ];
            }
            $allocations[] = [
                'invoice' => $invoice, 'amount' => $amount, 'discount' => $discount, 'withheld' => $withheld, 'discount_lines' => $discountLines,
            ];
        }

        return $allocations;
    }
}
