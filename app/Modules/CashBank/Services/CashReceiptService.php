<?php

namespace App\Modules\CashBank\Services;

use App\Modules\Accounting\Support\SubsidiaryLines;
use App\Modules\CashBank\Models\CashReceipt;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\Settings\Support\AutoPostsOnCreate;
use App\Shared\Api\AppliesListQuery;
use App\Shared\Api\AttachesCreatorNames;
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
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class CashReceiptService
{
    use AppliesListQuery;
    use AttachesCreatorNames;
    use AutoPostsOnCreate;
    use ChangesTransactionDocuments;
    use TracksDocumentHistory;

    /**
     * Rencana Fase 4 menyebut `description`; kolom itu tidak ada di
     * `cash_receipts` -- yang ada `notes`. Dipakai `notes` karena itu yang
     * dimaksud ("nomor + keterangan"), simetris dengan `bank_transfers`.
     */
    protected array $listSearchable = ['receipt_number', 'external_reference', 'notes'];

    protected array $listSearchableRelations = [];

    protected string $listDateColumn = 'receipt_date';

    protected string $listStatusColumn = 'status';

    protected string $listAmountColumn = 'amount';

    protected array $listDefaultSort = ['receipt_date' => 'desc', 'id' => 'desc'];

    protected array $listSortable = ['receipt_number', 'receipt_date', 'amount', 'status', 'created_at'];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DocumentNumberService $documentNumberService,
        private readonly TransactionDateGuardService $dateGuardService,
        private readonly CashBankAccountService $cashBankAccountService,
        private readonly TransactionVoidEffectService $voidEffectService,
        private readonly SubsidiaryLines $subsidiaryLines,
        private readonly ?AuditLogService $auditLogService = null,
    ) {}

    /**
     * Mengembalikan `LengthAwarePaginator` saat `page`/`per_page` dikirim, atau
     * `Collection` tanpa paginasi saat tidak -- lihat kontrak di
     * `AppliesListQuery::applyListQuery()`.
     *
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator|Collection<int,CashReceipt>
     */
    public function list(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = CashReceipt::query()->with('contact', 'cashBankAccount');

        if (! empty($filters['cash_bank_account_id'])) {
            $query->where('cash_bank_account_id', (int) $filters['cash_bank_account_id']);
        }

        $result = $this->applyListQuery($query, $filters);
        $this->attachCreatorNames($result instanceof LengthAwarePaginator ? $result->getCollection() : $result);

        return $result;
    }

    public function find(int $id): CashReceipt
    {
        return CashReceipt::query()->with('lines.account', 'lines.contact:id,name', 'lines.vendorBill:id,bill_number', 'lines.salesInvoice:id,invoice_number', 'contact', 'cashBankAccount')->findOrFail($id);
    }

    /** Langsung terposting bila perusahaan memakai auto post; lihat catatan di CashPaymentService::create(). */
    public function create(array $data): CashReceipt
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }

        $data = ExternalReferenceCheck::apply($data, new CashReceipt, 'receipt_number', 'receipt_date');

        $cashAccountId = (int) $data['cash_bank_account_id'];
        if (! $this->cashBankAccountService->isCashBankAccount($cashAccountId)) {
            throw ApiException::make('CASH_BANK_ACCOUNT_REQUIRED', 'Cash/bank account must be a cash/bank marked COA.', 422);
        }

        // Kosong/tidak dikirim -> nomor digenerate otomatis. Keunikan nomor
        // manual sudah dicek StoreCashReceiptRequest (unique:cash_receipts),
        // jadi di sini cukup pakai apa adanya kalau diisi.
        $manualNumber = trim((string) ($data['receipt_number'] ?? ''));

        return DB::connection('tenant')->transaction(function () use ($company, $data, $manualNumber) {
            $header = $data;
            unset($header['lines'], $header['receipt_number']);

            $receipt = CashReceipt::query()->create(array_merge($header, [
                'receipt_number' => $manualNumber !== '' ? $manualNumber : $this->documentNumberService->generate($company, DocumentType::CASH_RECEIPT, (string) $data['receipt_date']),
                'status' => 'draft',
                'created_by' => auth()->id(),
            ]));

            $lines = $data['lines'] ?? [];
            if ($lines === []) {
                throw ApiException::make('LINES_REQUIRED', 'Cash receipt lines are required.', 422);
            }

            $sum = 0.0;
            foreach ($lines as $ln) {
                $sum += (float) ($ln['amount'] ?? 0);
            }

            if (abs($sum - (float) $data['amount']) > 0.01) {
                throw ApiException::make('AMOUNT_MISMATCH', 'Header amount must equal sum(lines.amount).', 422, [
                    'amount' => ['Header amount must equal sum of lines.'],
                ], ['lines_sum' => $sum]);
            }

            $lines = $this->subsidiaryLines->check($lines, 'credit', isset($data['contact_id']) ? (int) $data['contact_id'] : null);
            $receipt->lines()->createMany(array_map(function ($ln) {
                return array_merge($ln, [
                    'line_order' => (int) ($ln['line_order'] ?? 1),
                ]);
            }, $lines));
            $receipt = $receipt->refresh()->load('lines', 'contact', 'cashBankAccount');

            return $this->shouldAutoPostOnCreate() ? $this->post($receipt) : $receipt;
        });
    }

    public function post(CashReceipt $receipt): CashReceipt
    {
        return DocumentLock::run($receipt, function () use ($receipt): CashReceipt {
            if ($receipt->status === 'posted') {
                return $receipt;
            }
            $this->guardDate((string) $receipt->receipt_date);

            if (! $this->cashBankAccountService->isCashBankAccount((int) $receipt->cash_bank_account_id)) {
                throw ApiException::make('CASH_BANK_ACCOUNT_REQUIRED', 'Cash/bank account must be a cash/bank marked COA.', 422);
            }

            $receipt->loadMissing('lines');
            if ($receipt->lines->count() === 0) {
                throw ApiException::make('LINES_REQUIRED', 'Cash receipt lines are required.', 422);
            }

            $checked = $this->subsidiaryLines->check($receipt->lines->toArray(), 'credit', ((int) $receipt->contact_id) ?: null);
            $journal = $this->journal($receipt);
            $this->subsidiaryLines->record([
                'type' => 'cash_receipt', 'id' => (int) $receipt->id, 'number' => (string) $receipt->receipt_number,
                'date' => $receipt->receipt_date->toDateString(), 'journal_entry_id' => (int) $journal->id,
            ], $checked, 'credit');
            $receipt->status = 'posted';
            $receipt->journal_entry_id = $journal->id;
            $receipt->posted_by = auth()->id();
            $receipt->posted_at = now();
            $receipt->save();

            return $receipt->refresh()->load('lines', 'contact', 'cashBankAccount');
        });
    }

    public function void(CashReceipt $receipt, ?string $reason = null): CashReceipt
    {
        return DocumentLock::run($receipt, function () use ($receipt, $reason): CashReceipt {
            if ($receipt->status === 'void') {
                throw ApiException::make('CASH_RECEIPT_ALREADY_VOID', 'Cash receipt already void.', 422);
            }
            $reason = $this->voidEffectService->requireReason($reason);
            $this->guardDate((string) $receipt->receipt_date, 'void');

            $this->subsidiaryLines->reverse('cash_receipt', (int) $receipt->id, $reason);
            $journalIds = $this->voidEffectService->voidJournalsForSource('cash_receipt', (int) $receipt->id, $reason);
            $receipt->status = 'void';
            $receipt->voided_by = auth()->id();
            $receipt->voided_at = now();
            $receipt->void_reason = $reason;
            $receipt->save();
            $this->auditVoid('cash_receipt', $receipt->id, $receipt->receipt_number, $reason, $journalIds);

            return $receipt->refresh();
        });
    }

    /**
     * Edit kas masuk menurut mode lock/open. Draft diedit langsung; yang sudah
     * posted (mode open) jurnal lamanya di-void dulu, lalu diedit dan
     * diposting ulang dengan nomor yang sama.
     */
    public function update(CashReceipt $receipt, array $data): CashReceipt
    {
        return DocumentLock::run($receipt, function () use ($receipt, $data): CashReceipt {
            return $this->withDocumentHistory($receipt, fn (): CashReceipt => $this->applyUpdate($receipt, $data));
        });
    }

    private function applyUpdate(CashReceipt $receipt, array $data): CashReceipt
    {
        $data = ExternalReferenceCheck::apply($data, $receipt, 'receipt_number', 'receipt_date');

        $this->changePolicy()->assertDocumentChange(
            TransactionPolicyService::CHANGE_EDIT,
            TransactionModule::CASH_BANK,
            (string) $receipt->status,
            $this->dependents($receipt),
            $receipt->receipt_date?->toDateString(),
        );

        return DB::connection('tenant')->transaction(function () use ($receipt, $data) {
            $wasPosted = $receipt->status === 'posted';
            if ($wasPosted) {
                $this->guardDate((string) $receipt->receipt_date, 'void');
                $this->subsidiaryLines->reverse('cash_receipt', (int) $receipt->id, 'Diedit setelah posting');
                $this->voidEffectService->voidJournalsForSource('cash_receipt', (int) $receipt->id, 'Diedit setelah posting');
                $receipt->status = 'draft';
                $receipt->journal_entry_id = null;
                $receipt->posted_by = null;
                $receipt->posted_at = null;
                $receipt->save();
            }
            $receipt = $this->updateDraft($receipt->refresh(), $data);

            return $wasPosted ? $this->post($receipt) : $receipt;
        });
    }

    /**
     * Hapus kas masuk. Draft dihapus permanen; yang sudah posted di-void lalu
     * ditandai terhapus.
     */
    public function delete(CashReceipt $receipt, ?string $reason = null): void
    {
        DocumentLock::run($receipt, function () use ($receipt, $reason): void {
            $this->changePolicy()->assertDocumentChange(
                TransactionPolicyService::CHANGE_DELETE,
                TransactionModule::CASH_BANK,
                (string) $receipt->status,
                $this->dependents($receipt),
                $receipt->receipt_date?->toDateString(),
            );

            $reason = trim((string) $reason);

            if ($receipt->status === 'draft') {
                $receipt->lines()->delete();
                $receipt->forceDelete();

                return;
            }

            $voided = $this->void($receipt, $this->deleteVoidReason($reason));
            $this->markVoidedDocumentDeleted($voided, $reason);
        });
    }

    /**
     * @return list<string>
     */
    public function dependents(CashReceipt $receipt): array
    {
        return array_merge(
            app(TransactionDependents::class)->reconciledSource('cash_receipt', (int) $receipt->id),
            $this->subsidiaryLines->dependents('cash_receipt', (int) $receipt->id),
        );
    }

    private function updateDraft(CashReceipt $receipt, array $data): CashReceipt
    {
        $cashAccountId = (int) ($data['cash_bank_account_id'] ?? $receipt->cash_bank_account_id);
        if (! $this->cashBankAccountService->isCashBankAccount($cashAccountId)) {
            throw ApiException::make('CASH_BANK_ACCOUNT_REQUIRED', 'Cash/bank account must be a cash/bank marked COA.', 422);
        }

        $lines = $data['lines'] ?? $receipt->lines()->get()->map(fn ($line) => $line->only(['account_id', 'amount', 'description', 'department_id', 'project_id', 'contact_id', 'vendor_bill_id', 'sales_invoice_id', 'line_order']))->all();
        if ($lines === []) {
            throw ApiException::make('LINES_REQUIRED', 'Cash receipt lines are required.', 422);
        }

        $amount = (float) ($data['amount'] ?? $receipt->amount);
        $sum = 0.0;
        foreach ($lines as $ln) {
            $sum += (float) ($ln['amount'] ?? 0);
        }
        if (abs($sum - $amount) > 0.01) {
            throw ApiException::make('AMOUNT_MISMATCH', 'Header amount must equal sum(lines.amount).', 422, [
                'amount' => ['Header amount must equal sum of lines.'],
            ], ['lines_sum' => $sum]);
        }

        $header = $data;
        unset($header['lines'], $header['status']);
        if (trim((string) ($header['receipt_number'] ?? '')) === '') {
            unset($header['receipt_number']);
        }

        $receipt->fill($header);
        $receipt->save();
        $lines = $this->subsidiaryLines->check($lines, 'credit', ((int) $receipt->contact_id) ?: null);
        $receipt->lines()->delete();
        $receipt->lines()->createMany(array_map(fn ($ln) => array_merge($ln, ['line_order' => (int) ($ln['line_order'] ?? 1)]), $lines));

        return $receipt->refresh()->load('lines', 'contact', 'cashBankAccount');
    }

    private function journal(CashReceipt $receipt): JournalEntry
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }

        $receipt->loadMissing('lines');
        $journal = JournalEntry::query()->create([
            'journal_number' => $this->documentNumberService->generate($company, DocumentType::JOURNAL_ENTRY, (string) $receipt->receipt_date),
            'journal_date' => $receipt->receipt_date,
            'description' => 'Cash receipt '.$receipt->receipt_number,
            'status' => 'posted',
            'revision_no' => 1,
            'source_type' => 'cash_receipt',
            'source_id' => $receipt->id,
            'source_number' => $receipt->receipt_number,
            'source_revision' => 1,
            'source_module' => 'cash_bank',
            'is_system_generated' => true,
            'created_by' => auth()->id(),
            'posted_by' => auth()->id(),
            'posted_at' => now(),
        ]);

        $lines = [];
        $lines[] = [
            'account_id' => (int) $receipt->cash_bank_account_id,
            'description' => 'Cash/Bank',
            'debit' => $receipt->amount,
            'credit' => 0,
            'line_order' => 1,
        ];

        $order = 2;
        foreach ($receipt->lines as $ln) {
            $lines[] = [
                'account_id' => (int) $ln->account_id,
                'description' => $ln->description ?? 'Offset',
                'debit' => 0,
                'credit' => (float) $ln->amount,
                'line_order' => $order++,
                'department_id' => $ln->department_id,
                'project_id' => $ln->project_id,
                'contact_id' => $ln->contact_id ?? $receipt->contact_id,
                'vendor_bill_id' => $ln->vendor_bill_id,
                'sales_invoice_id' => $ln->sales_invoice_id,
            ];
        }

        $journal->lines()->createMany($lines);

        return $journal->refresh();
    }

    private function guardDate(string $date, string $action = 'post'): void
    {
        $check = $this->dateGuardService->check($date, $action, 'cash_bank');
        if ($check->denied()) {
            $arr = $check->toArray();
            throw ApiException::make((string) $arr['code'], (string) $arr['message'], 422, (array) $arr['reasons'], (array) $arr['meta']);
        }
    }

    private function auditVoid(string $type, int $id, string $number, string $reason, array $journalIds): void
    {
        $this->auditLogService?->logSuccess(['event' => 'cash_bank.'.$type.'_voided', 'module' => 'cash_bank', 'record_type' => $type, 'record_id' => $id, 'record_number' => $number, 'user_id' => auth()->id(), 'metadata' => ['reason' => $reason, 'voided_journal_ids' => $journalIds]], tenant: true);
    }
}
