<?php

namespace App\Modules\CashBank\Services;

use App\Modules\Accounting\Support\SubsidiaryLines;
use App\Modules\CashBank\Models\CashPayment;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\Settings\Support\AutoPostsOnCreate;
use App\Modules\Tax\Models\TaxWithholding;
use App\Modules\Tax\Services\WithholdingService;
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

class CashPaymentService
{
    use AppliesListQuery;
    use AttachesCreatorNames;
    use AutoPostsOnCreate;
    use ChangesTransactionDocuments;
    use TracksDocumentHistory;

    /** `notes`, bukan `description` -- lihat catatan di CashReceiptService. */
    protected array $listSearchable = ['payment_number', 'external_reference', 'notes'];

    protected array $listSearchableRelations = [];

    protected string $listDateColumn = 'payment_date';

    protected string $listStatusColumn = 'status';

    protected string $listAmountColumn = 'amount';

    protected array $listDefaultSort = ['payment_date' => 'desc', 'id' => 'desc'];

    protected array $listSortable = ['payment_number', 'payment_date', 'amount', 'status', 'created_at'];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DocumentNumberService $documentNumberService,
        private readonly TransactionDateGuardService $dateGuardService,
        private readonly CashBankAccountService $cashBankAccountService,
        private readonly TransactionVoidEffectService $voidEffectService,
        private readonly WithholdingService $withholdings,
        private readonly SubsidiaryLines $subsidiaryLines,
        private readonly ?AuditLogService $auditLogService = null,
    ) {}

    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator|Collection<int,CashPayment>
     */
    public function list(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = CashPayment::query()->with('contact', 'cashBankAccount');

        if (! empty($filters['cash_bank_account_id'])) {
            $query->where('cash_bank_account_id', (int) $filters['cash_bank_account_id']);
        }

        $result = $this->applyListQuery($query, $filters);
        $this->attachCreatorNames($result instanceof LengthAwarePaginator ? $result->getCollection() : $result);

        return $result;
    }

    public function find(int $id): CashPayment
    {
        return CashPayment::query()->with('lines.account', 'lines.contact:id,name', 'lines.vendorBill:id,bill_number', 'lines.salesInvoice:id,invoice_number', 'contact', 'cashBankAccount')
            ->withExists('workspaceDisbursement')->findOrFail($id);
    }

    /**
     * Langsung terposting bila perusahaan memakai auto post. Posting berjalan di
     * dalam transaksi pembuatan, jadi kalau ditolak (mis. bulan terkunci) tidak ada
     * draft yang tertinggal. Dipakai juga oleh Pencairan Workspace saat QC disetujui.
     */
    public function create(array $data): CashPayment
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }

        $data = ExternalReferenceCheck::apply($data, new CashPayment, 'payment_number', 'payment_date');

        $cashAccountId = (int) $data['cash_bank_account_id'];
        if (! $this->cashBankAccountService->isCashBankAccount($cashAccountId)) {
            throw ApiException::make('CASH_BANK_ACCOUNT_REQUIRED', 'Cash/bank account must be a cash/bank marked COA.', 422);
        }

        return DB::connection('tenant')->transaction(function () use ($company, $data) {
            $header = $data;
            unset($header['lines']);

            $payment = CashPayment::query()->create(array_merge($header, [
                'payment_number' => $this->documentNumberService->generate($company, DocumentType::CASH_PAYMENT, (string) $data['payment_date']),
                'status' => 'draft',
                'created_by' => auth()->id(),
            ]));

            $lines = $this->checkedLines($data['lines'] ?? [], (float) $data['amount'], (string) $data['payment_date'], $data['contact_id'] ?? null);

            $lines = $this->subsidiaryLines->check($lines, 'debit', isset($data['contact_id']) ? (int) $data['contact_id'] : null);
            $payment->lines()->createMany(array_map(function ($ln) {
                return array_merge($ln, [
                    'line_order' => (int) ($ln['line_order'] ?? 1),
                ]);
            }, $lines));
            $payment = $payment->refresh()->load('lines', 'contact', 'cashBankAccount');

            return $this->shouldAutoPostOnCreate() ? $this->post($payment) : $payment;
        });
    }

    public function post(CashPayment $payment): CashPayment
    {
        return DocumentLock::run($payment, function () use ($payment): CashPayment {
            $payment = $this->lockedPayment($payment);
            if ($payment->status === 'posted') {
                return $payment;
            }
            if ($payment->status !== 'draft') {
                throw ApiException::make('CASH_PAYMENT_NOT_DRAFT', 'Hanya kas keluar berstatus draf yang bisa diposting.', 422);
            }
            $this->guardDate((string) $payment->payment_date);
            if (! $this->cashBankAccountService->isCashBankAccount((int) $payment->cash_bank_account_id)) {
                throw ApiException::make('CASH_BANK_ACCOUNT_REQUIRED', 'Cash/bank account must be a cash/bank marked COA.', 422);
            }

            $payment->loadMissing('lines');
            if ($payment->lines->count() === 0) {
                throw ApiException::make('LINES_REQUIRED', 'Cash payment lines are required.', 422);
            }

            $date = $payment->payment_date->toDateString();
            $this->withholdings->assertUnchanged($payment->lines, $date, $payment->contact_id);
            $checked = $this->subsidiaryLines->check($payment->lines->toArray(), 'debit', ((int) $payment->contact_id) ?: null);
            $journal = $this->journal($payment);
            $this->subsidiaryLines->record([
                'type' => 'cash_payment', 'id' => (int) $payment->id, 'number' => (string) $payment->payment_number,
                'date' => $payment->payment_date->toDateString(), 'journal_entry_id' => (int) $journal->id,
            ], $checked, 'debit');
            $this->withholdings->record([
                'direction' => TaxWithholding::MADE, 'source_type' => 'cash_payment', 'source_id' => (int) $payment->id,
                'source_number' => $payment->payment_number, 'date' => $date, 'contact_id' => $payment->contact_id,
            ], $payment->lines);
            $payment->status = 'posted';
            $payment->journal_entry_id = $journal->id;
            $payment->posted_by = auth()->id();
            $payment->posted_at = now();
            $payment->save();

            return $payment->refresh()->load('lines', 'contact', 'cashBankAccount');
        });
    }

    public function void(CashPayment $payment, ?string $reason = null): CashPayment
    {
        return DocumentLock::run($payment, function () use ($payment, $reason): CashPayment {
            $reason = $this->voidEffectService->requireReason($reason);

            $payment = $this->lockedPayment($payment);
            if ($payment->status === 'void') {
                throw ApiException::make('CASH_PAYMENT_ALREADY_VOID', 'Cash payment already void.', 422);
            }
            if ($payment->status === 'draft') {
                $this->assertEditableSource($payment);
            }
            $this->guardDate((string) $payment->payment_date, 'void');
            $this->withholdings->cancel('cash_payment', (int) $payment->id);

            $this->subsidiaryLines->reverse('cash_payment', (int) $payment->id, $reason);
            $journalIds = $this->voidEffectService->voidJournalsForSource('cash_payment', (int) $payment->id, $reason);
            $payment->status = 'void';
            $payment->voided_by = auth()->id();
            $payment->voided_at = now();
            $payment->void_reason = $reason;
            $payment->save();
            $this->auditLogService?->logSuccess(['event' => 'cash_bank.cash_payment_voided', 'module' => 'cash_bank', 'record_type' => 'cash_payment', 'record_id' => $payment->id, 'record_number' => $payment->payment_number, 'user_id' => auth()->id(), 'metadata' => ['reason' => $reason, 'voided_journal_ids' => $journalIds]], tenant: true);

            return $payment->refresh();
        });
    }

    /**
     * Edit kas keluar menurut mode lock/open. Draft diedit langsung; yang sudah
     * posted (mode open) jurnal lamanya di-void dulu, lalu diedit dan
     * diposting ulang dengan nomor yang sama.
     */
    public function update(CashPayment $payment, array $data): CashPayment
    {
        return DocumentLock::run($payment, function () use ($payment, $data): CashPayment {
            $this->assertEditableSource($payment);

            return $this->withDocumentHistory($payment, fn (): CashPayment => $this->applyUpdate($payment, $data));
        });
    }

    private function applyUpdate(CashPayment $payment, array $data): CashPayment
    {
        $data = ExternalReferenceCheck::apply($data, $payment, 'payment_number', 'payment_date');

        $this->changePolicy()->assertDocumentChange(
            TransactionPolicyService::CHANGE_EDIT,
            TransactionModule::CASH_BANK,
            (string) $payment->status,
            $this->dependents($payment),
            $payment->payment_date?->toDateString(),
        );

        return DB::connection('tenant')->transaction(function () use ($payment, $data) {
            $wasPosted = $payment->status === 'posted';
            if ($wasPosted) {
                $this->guardDate((string) $payment->payment_date, 'void');
                $this->withholdings->cancel('cash_payment', (int) $payment->id);
                $this->subsidiaryLines->reverse('cash_payment', (int) $payment->id, 'Diedit setelah posting');
                $this->voidEffectService->voidJournalsForSource('cash_payment', (int) $payment->id, 'Diedit setelah posting');
                $payment->status = 'draft';
                $payment->journal_entry_id = null;
                $payment->posted_by = null;
                $payment->posted_at = null;
                $payment->save();
            }
            $payment = $this->updateDraft($payment->refresh(), $data);

            return $wasPosted ? $this->post($payment) : $payment;
        });
    }

    /**
     * Hapus kas keluar. Draft dihapus permanen; yang sudah posted di-void lalu
     * ditandai terhapus.
     */
    public function delete(CashPayment $payment, ?string $reason = null): void
    {
        DocumentLock::run($payment, function () use ($payment, $reason): void {
            $this->assertEditableSource($payment);
            $this->changePolicy()->assertDocumentChange(
                TransactionPolicyService::CHANGE_DELETE,
                TransactionModule::CASH_BANK,
                (string) $payment->status,
                $this->dependents($payment),
                $payment->payment_date?->toDateString(),
            );

            $reason = trim((string) $reason);

            if ($payment->status === 'draft') {
                $payment->lines()->delete();
                $payment->forceDelete();

                return;
            }

            $voided = $this->void($payment, $this->deleteVoidReason($reason));
            $this->markVoidedDocumentDeleted($voided, $reason);
        });
    }

    /**
     * @return list<string>
     */
    public function dependents(CashPayment $payment): array
    {
        return array_merge(
            app(TransactionDependents::class)->reconciledSource('cash_payment', (int) $payment->id),
            $this->subsidiaryLines->dependents('cash_payment', (int) $payment->id),
        );
    }

    private function updateDraft(CashPayment $payment, array $data): CashPayment
    {
        $cashAccountId = (int) ($data['cash_bank_account_id'] ?? $payment->cash_bank_account_id);
        if (! $this->cashBankAccountService->isCashBankAccount($cashAccountId)) {
            throw ApiException::make('CASH_BANK_ACCOUNT_REQUIRED', 'Cash/bank account must be a cash/bank marked COA.', 422);
        }

        $lines = $data['lines'] ?? $payment->lines()->get()->map(fn ($line) => $line->only(['account_id', 'amount', 'description', 'department_id', 'project_id', 'contact_id', 'vendor_bill_id', 'sales_invoice_id', 'line_order', 'withholding_code', 'withholding_base']))->all();

        $lines = $this->checkedLines(
            $lines,
            (float) ($data['amount'] ?? $payment->amount),
            (string) ($data['payment_date'] ?? $payment->payment_date->toDateString()),
            array_key_exists('contact_id', $data) ? $data['contact_id'] : $payment->contact_id,
        );

        $header = $data;
        unset($header['lines'], $header['status']);
        if (trim((string) ($header['payment_number'] ?? '')) === '') {
            unset($header['payment_number']);
        }

        $payment->fill($header);
        $payment->save();
        $lines = $this->subsidiaryLines->check($lines, 'debit', ((int) $payment->contact_id) ?: null);
        $payment->lines()->delete();
        $payment->lines()->createMany(array_map(fn ($ln) => array_merge($ln, ['line_order' => (int) ($ln['line_order'] ?? 1)]), $lines));

        return $payment->refresh()->load('lines', 'contact', 'cashBankAccount');
    }

    /**
     * Hitung pemotongan PPh tiap baris, lalu cocokkan dengan uang yang keluar: jumlah baris dikurangi PPh yang dipotong.
     *
     * @param  list<array<string,mixed>>  $lines
     * @return list<array<string,mixed>>
     */
    private function checkedLines(array $lines, float $amount, string $date, ?int $contactId): array
    {
        if ($lines === []) {
            throw ApiException::make('LINES_REQUIRED', 'Cash payment lines are required.', 422);
        }
        $lines = $this->withholdings->calculateLines($lines, $date, $contactId);
        $sum = (float) array_sum(array_map(fn (array $line): float => (float) ($line['amount'] ?? 0) - (float) $line['withholding_amount'], $lines));
        if (abs($sum - $amount) > 0.01) {
            throw ApiException::make('AMOUNT_MISMATCH', 'Jumlah kas keluar harus sama dengan jumlah semua baris dikurangi PPh yang dipotong.', 422, [
                'amount' => ['Jumlah kas keluar tidak sama dengan jumlah baris dikurangi PPh yang dipotong.'],
            ], ['lines_sum' => $sum]);
        }

        return $lines;
    }

    private function journal(CashPayment $payment): JournalEntry
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }

        $payment->loadMissing('lines');
        $journal = JournalEntry::query()->create([
            'journal_number' => $this->documentNumberService->generate($company, DocumentType::JOURNAL_ENTRY, (string) $payment->payment_date),
            'journal_date' => $payment->payment_date,
            'description' => 'Cash payment '.$payment->payment_number,
            'status' => 'posted',
            'revision_no' => 1,
            'source_type' => 'cash_payment',
            'source_id' => $payment->id,
            'source_number' => $payment->payment_number,
            'source_revision' => 1,
            'source_module' => 'cash_bank',
            'is_system_generated' => true,
            'created_by' => auth()->id(),
            'posted_by' => auth()->id(),
            'posted_at' => now(),
        ]);

        $lines = [];
        $order = 1;
        foreach ($payment->lines as $ln) {
            $lines[] = [
                'account_id' => (int) $ln->account_id,
                'description' => $ln->description ?? 'Expense/Offset',
                'debit' => (float) $ln->amount,
                'credit' => 0,
                'line_order' => $order++,
                'department_id' => $ln->department_id,
                'project_id' => $ln->project_id,
                'contact_id' => $ln->contact_id ?? $payment->contact_id,
                'vendor_bill_id' => $ln->vendor_bill_id,
                'sales_invoice_id' => $ln->sales_invoice_id,
            ];
        }

        $withheld = [];
        foreach ($payment->lines as $ln) {
            if ((float) $ln->withholding_amount > 0) {
                $account = $this->withholdings->payableAccount($ln->withholding_code);
                $withheld[$account] = ($withheld[$account] ?? 0.0) + (float) $ln->withholding_amount;
            }
        }
        foreach ($withheld as $account => $amount) {
            $lines[] = ['account_id' => $account, 'description' => 'PPh dipotong '.$payment->payment_number, 'debit' => 0, 'credit' => $amount, 'line_order' => $order++];
        }

        $lines[] = [
            'account_id' => (int) $payment->cash_bank_account_id,
            'description' => 'Cash/Bank',
            'debit' => 0,
            'credit' => (float) $payment->amount,
            'line_order' => $order,
        ];

        $journal->lines()->createMany($lines);

        return $journal->refresh();
    }

    private function lockedPayment(CashPayment $payment): CashPayment
    {
        $db = DB::connection('tenant');
        if ($db->getDriverName() === 'sqlite') {
            $db->table('cash_payments')->where('id', $payment->id)->update(['id' => DB::raw('id')]);
        }

        return CashPayment::query()->lockForUpdate()->findOrFail($payment->id);
    }

    private function assertEditableSource(CashPayment $payment): void
    {
        if ($payment->workspaceDisbursement()->exists()) {
            throw ApiException::make('WORKSPACE_CASH_PAYMENT_MANAGED', 'Kas keluar ini dikelola lewat Pencairan Workspace dan QC Accounting.', 409);
        }
    }

    private function guardDate(string $date, string $action = 'post'): void
    {
        $check = $this->dateGuardService->check($date, $action, 'cash_bank');
        if ($check->denied()) {
            $arr = $check->toArray();
            throw ApiException::make((string) $arr['code'], (string) $arr['message'], 422, (array) $arr['reasons'], (array) $arr['meta']);
        }
    }
}
