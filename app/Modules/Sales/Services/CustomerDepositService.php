<?php

namespace App\Modules\Sales\Services;

use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Services\AccountMappingStorageService;
use App\Modules\Sales\Models\CustomerDeposit;
use App\Modules\Sales\Models\CustomerDepositAllocation;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesReturnRefund;
use App\Modules\Sales\Services\Concerns\HandlesSalesDocuments;
use App\Shared\Api\AppliesListQuery;
use App\Shared\Audit\AuditLogService;
use App\Shared\DocumentNumbering\DocumentNumberService;
use App\Shared\DocumentNumbering\DocumentType;
use App\Shared\Exceptions\ApiException;
use App\Shared\Tenant\TenantContext;
use App\Shared\TransactionLifecycle\ChangesTransactionDocuments;
use App\Shared\TransactionLifecycle\DocumentLock;
use App\Shared\TransactionLifecycle\TracksDocumentHistory;
use App\Shared\TransactionLifecycle\TransactionDateGuardService;
use App\Shared\TransactionLifecycle\TransactionDependents;
use App\Shared\TransactionLifecycle\TransactionModule;
use App\Shared\TransactionLifecycle\TransactionPolicyService;
use App\Shared\TransactionLifecycle\TransactionVoidEffectService;
use App\Shared\Validation\BusinessReferenceValidator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CustomerDepositService
{
    use AppliesListQuery;
    use ChangesTransactionDocuments;
    use HandlesSalesDocuments;
    use TracksDocumentHistory;

    protected array $listSearchable = ['deposit_number'];

    protected array $listSearchableRelations = ['customer' => ['name', 'contact_code']];

    protected string $listDateColumn = 'deposit_date';

    protected string $listStatusColumn = 'status';

    protected array $listDefaultSort = ['deposit_date' => 'desc', 'id' => 'desc'];

    protected array $listSortable = ['deposit_number', 'deposit_date', 'status', 'created_at'];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DocumentNumberService $documentNumberService,
        private readonly TransactionDateGuardService $dateGuardService,
        private readonly TransactionVoidEffectService $voidEffectService,
        private readonly SalesAccountResolverService $accountResolver,
        private readonly ?AuditLogService $auditLogService = null,
    ) {}

    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator|Collection<int,CustomerDeposit>
     */
    public function list(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = CustomerDeposit::query()->with('customer', 'salesOrder', 'cashBankAccount');

        if (! empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }

        return $this->applyListQuery($query, $filters);
    }

    public function find(int $id): CustomerDeposit
    {
        return $this->withUsage(CustomerDeposit::query()->with('customer', 'salesOrder', 'cashBankAccount')->findOrFail($id));
    }

    public function availableForCustomer(int $customerId, array $filters = []): array
    {
        $salesOrderId = isset($filters['sales_order_id']) ? (int) $filters['sales_order_id'] : null;

        $deposits = CustomerDeposit::query()
            ->with('salesOrder')
            ->where('customer_id', $customerId)
            ->whereIn('status', ['posted', 'partially_allocated'])
            ->where('remaining_amount', '>', 0)
            ->when($salesOrderId, fn ($query) => $query->orderByRaw('case when sales_order_id = ? then 0 else 1 end', [$salesOrderId]))
            ->orderBy('deposit_date')
            ->orderBy('id')
            ->get()
            ->map(fn (CustomerDeposit $deposit): array => $this->availableDepositRow($deposit, $salesOrderId))
            ->values()
            ->all();

        return [
            'customer_id' => $customerId,
            'unapplied_total' => round((float) collect($deposits)->sum('remaining_amount'), 2),
            'deposits' => $deposits,
        ];
    }

    public function availableForSalesOrder(int $salesOrderId): array
    {
        $order = SalesOrder::query()->findOrFail($salesOrderId);

        return $this->availableForCustomer((int) $order->customer_id, ['sales_order_id' => $order->id]);
    }

    public function availableForInvoice(int $salesInvoiceId): array
    {
        $invoice = SalesInvoice::query()->findOrFail($salesInvoiceId);

        return $this->availableForCustomer((int) $invoice->customer_id, [
            'sales_order_id' => $invoice->sales_order_id,
        ]);
    }

    public function calculateUnappliedTotalForCustomer(int $customerId): float
    {
        return round((float) CustomerDeposit::query()
            ->where('customer_id', $customerId)
            ->whereIn('status', ['posted', 'partially_allocated'])
            ->where('remaining_amount', '>', 0)
            ->sum('remaining_amount'), 2);
    }

    public function create(array $data): CustomerDeposit
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }
        $amount = (float) $data['amount'];
        if ($amount <= 0) {
            throw ApiException::make('AMOUNT_INVALID', 'Amount must be greater than zero.', 422);
        }
        $this->ensureCustomerExists((int) $data['customer_id']);
        $this->ensureCashBankAccount((int) $data['cash_bank_account_id']);
        $deposit = CustomerDeposit::query()->create(array_merge($data, [
            'deposit_number' => $this->documentNumberService->generate($company, DocumentType::CUSTOMER_DEPOSIT, (string) $data['deposit_date']),
            'remaining_amount' => $amount,
            'allocated_amount' => 0,
            'status' => 'draft',
            'created_by' => auth()->id(),
        ]))->refresh();

        $deposit = $deposit->load('customer', 'salesOrder', 'cashBankAccount');

        return $this->shouldAutoPostOnCreateAccountingWorkflow() ? $this->post($deposit) : $deposit;
    }

    public function createFromSalesOrder(SalesOrder $order, array $depositData): CustomerDeposit
    {
        return $this->create(array_merge($depositData, [
            'customer_id' => $order->customer_id,
            'sales_order_id' => $order->id,
            'currency_code' => $order->currency_code,
            'exchange_rate' => $order->exchange_rate,
            'source_type' => 'sales_order',
            'source_id' => $order->id,
            'source_number' => $order->order_number,
            'source_revision' => $order->revision_no,
        ]));
    }

    /**
     * Edit deposit pelanggan menurut mode lock/open (`TransactionPolicyService`).
     * Draft diedit langsung; yang sudah posted (mode open) jurnal lamanya di-void lalu diposting ulang dengan nomor yang sama. Deposit yang sudah dialokasikan atau di-refund tertaut transaksi lain.
     */
    public function update(CustomerDeposit $deposit, array $data): CustomerDeposit
    {
        return DocumentLock::run($deposit, function () use ($deposit, $data): CustomerDeposit {
            return $this->withDocumentHistory($deposit, fn (): CustomerDeposit => $this->applyUpdate($deposit, $data));
        });
    }

    private function applyUpdate(CustomerDeposit $deposit, array $data): CustomerDeposit
    {
        $this->changePolicy()->assertDocumentChange(
            TransactionPolicyService::CHANGE_EDIT,
            TransactionModule::SALES,
            (string) $deposit->status,
            $this->dependents($deposit),
            $deposit->deposit_date?->toDateString(),
        );

        if ($deposit->status === 'draft') {
            return $this->updateDraft($deposit, $data);
        }

        return DB::connection('tenant')->transaction(function () use ($deposit, $data) {
            $this->reopenToDraft($deposit, 'Diedit setelah posting (revisi '.((int) ($deposit->revision_no ?? 0) + 1).')');
            $deposit = $this->updateDraft($deposit->refresh(), $data);

            return $this->post($deposit);
        });
    }

    /**
     * Hapus deposit pelanggan. Status tanpa efek dihapus permanen; yang sudah berefek
     * di-void lewat jalur void biasa lalu ditandai terhapus.
     */
    public function delete(CustomerDeposit $deposit, ?string $reason = null): void
    {
        DocumentLock::run($deposit, function () use ($deposit, $reason): void {
            $this->changePolicy()->assertDocumentChange(
                TransactionPolicyService::CHANGE_DELETE,
                TransactionModule::SALES,
                (string) $deposit->status,
                $this->dependents($deposit),
                $deposit->deposit_date?->toDateString(),
            );

            $reason = trim((string) $reason);

            if (in_array($deposit->status, ['draft'], true)) {
                $this->auditSales($this->auditLogService, 'customer_deposit.deleted', 'sales', $deposit, 'deposit_number', ['reason' => $reason, 'permanent' => true]);
                if (method_exists($deposit, 'lines')) {
                    $deposit->lines()->delete();
                }
                $deposit->forceDelete();

                return;
            }

            $voided = $this->void($deposit, $this->deleteVoidReason($reason));
            $this->markVoidedDocumentDeleted($voided, $reason);
            $this->auditSales($this->auditLogService, 'customer_deposit.deleted', 'sales', $voided, 'deposit_number', ['reason' => $reason, 'permanent' => false]);
        });
    }

    /**
     * Transaksi lain yang masih bergantung pada deposit pelanggan ini.
     *
     * @return list<string>
     */
    public function dependents(CustomerDeposit $deposit): array
    {
        $deps = app(TransactionDependents::class);
        $docIds = CustomerDepositAllocation::query()->where('customer_deposit_id', $deposit->id)->where('status', 'posted')->pluck('sales_invoice_id');
        $refund = $deposit->refund_journal_entry_id ? ['pengembalian (refund) deposit'] : [];

        return array_merge(
            $deps->documents('alokasi ke', SalesInvoice::query()->whereIn('id', $docIds)->pluck('invoice_number')),
            $refund,
            $deps->reconciledSource('customer_deposit', (int) $deposit->id),
        );
    }

    private function reopenToDraft(CustomerDeposit $deposit, string $reason): void
    {
        $this->guardDate((string) $deposit->deposit_date, 'void');
        $this->voidEffectService->voidJournalsForSource('customer_deposit', (int) $deposit->id, $reason);
        $deposit->status = 'draft';
        $deposit->journal_entry_id = null;
        $deposit->posted_by = null;
        $deposit->posted_at = null;
        $deposit->allocated_amount = 0;
        $deposit->remaining_amount = $deposit->amount;
        $deposit->save();
        $this->auditSales($this->auditLogService, 'customer_deposit.reopened', 'sales', $deposit, 'deposit_number', ['reason' => $reason]);
    }

    private function updateDraft(CustomerDeposit $deposit, array $data): CustomerDeposit
    {
        $amount = (float) ($data['amount'] ?? $deposit->amount);
        if ($amount <= 0) {
            throw ApiException::make('AMOUNT_INVALID', 'Amount must be greater than zero.', 422);
        }
        $this->ensureCustomerExists((int) ($data['customer_id'] ?? $deposit->customer_id));
        $this->ensureCashBankAccount((int) ($data['cash_bank_account_id'] ?? $deposit->cash_bank_account_id));

        $header = $data;
        unset($header['deposit_number'], $header['status'], $header['allocated_amount'], $header['remaining_amount']);
        $deposit->fill($header);
        $deposit->allocated_amount = 0;
        $deposit->remaining_amount = $amount;
        $deposit->save();

        return $deposit->refresh();
    }

    public function post(CustomerDeposit $deposit): CustomerDeposit
    {
        return DocumentLock::run($deposit, function () use ($deposit): CustomerDeposit {
            if ($deposit->status === 'posted') {
                throw ApiException::make('DOCUMENT_ALREADY_POSTED', 'Document has already been posted.', 422);
            }
            $this->guardDate((string) $deposit->deposit_date);
            $this->ensureCashBankAccount((int) $deposit->cash_bank_account_id);

            $journal = $this->journal($deposit, 'Customer deposit '.$deposit->deposit_number, [
                ['account_id' => $deposit->cash_bank_account_id, 'description' => 'Cash/Bank', 'debit' => $deposit->amount, 'credit' => 0, 'line_order' => 1],
                ['account_id' => $this->mapping('sales.customer_deposit'), 'description' => 'Customer Deposit', 'debit' => 0, 'credit' => $deposit->amount, 'line_order' => 2],
            ]);
            $deposit->status = 'posted';
            $deposit->journal_entry_id = $journal->id;
            $deposit->posted_by = auth()->id();
            $deposit->posted_at = now();
            $deposit->remaining_amount = $deposit->amount;
            $deposit->save();

            return $deposit->refresh()->load('customer', 'salesOrder', 'cashBankAccount');
        });
    }

    public function void(CustomerDeposit $deposit, ?string $reason = null): CustomerDeposit
    {
        return DocumentLock::run($deposit, function () use ($deposit, $reason): CustomerDeposit {
            if ($deposit->status === 'void') {
                throw ApiException::make('CUSTOMER_DEPOSIT_ALREADY_VOID', 'Customer deposit already void.', 422);
            }
            $reason = $this->voidEffectService->requireReason($reason);
            $this->guardDate((string) $deposit->deposit_date, 'void');

            $journalIds = $this->voidEffectService->voidJournalsForSource('customer_deposit', (int) $deposit->id, $reason);
            $allocations = CustomerDepositAllocation::query()->where('customer_deposit_id', $deposit->id)->where('status', 'posted')->get();
            foreach ($allocations as $allocation) {
                $journalId = $this->releaseAllocation($allocation, $reason);
                if ($journalId) {
                    $journalIds[] = $journalId;
                }
            }
            $deposit->status = 'void';
            $deposit->voided_by = auth()->id();
            $deposit->voided_at = now();
            $deposit->void_reason = $reason;
            $deposit->save();
            $this->auditSales($this->auditLogService, 'customer_deposit.voided', 'sales', $deposit, 'deposit_number', ['reason' => $reason, 'voided_journal_ids' => array_values(array_unique($journalIds)), 'voided_allocation_ids' => $allocations->pluck('id')->all()]);

            return $deposit->refresh()->load('customer', 'salesOrder', 'cashBankAccount');
        });
    }

    /**
     * Kembalikan sisa uang muka ke pelanggan. Jurnalnya memakai tanggal uang keluar
     * (bukan tanggal uang muka diterima), supaya kas per bulan sesuai kenyataan.
     */
    public function refund(CustomerDeposit $deposit, float $amount, string $refundDate, ?int $cashBankAccountId = null, ?string $reason = null): CustomerDeposit
    {
        return DocumentLock::run($deposit, function () use ($deposit, $amount, $refundDate, $cashBankAccountId, $reason): CustomerDeposit {
            if (! in_array($deposit->status, ['posted', 'partially_allocated'], true)) {
                throw ApiException::make('CUSTOMER_DEPOSIT_NOT_AVAILABLE', 'Uang muka ini tidak bisa direfund: belum diposting, sudah dibatalkan, atau sudah tidak bersisa.', 422);
            }
            $amount = round($amount, 2);
            if ($amount <= 0 || $amount > round((float) $deposit->remaining_amount, 2)) {
                throw ApiException::make('REFUND_EXCEEDS_REMAINING_DEPOSIT', 'Jumlah refund harus lebih dari 0 dan tidak melebihi sisa uang muka ('.number_format((float) $deposit->remaining_amount, 2, ',', '.').').', 422);
            }
            $refundDate = Carbon::parse($refundDate)->toDateString();
            $depositDate = $deposit->deposit_date->toDateString();
            if ($refundDate < $depositDate) {
                $this->rejectDate('REFUND_DATE_BEFORE_DEPOSIT', 'refund_date', 'Tanggal refund tidak boleh sebelum tanggal uang muka ('.$this->displayDate($depositDate).').');
            }
            $this->guardDate($refundDate);
            $cashBankAccountId ??= (int) $deposit->cash_bank_account_id;
            $this->ensureCashBankAccount($cashBankAccountId);

            $journal = $this->journal($deposit, 'Refund customer deposit '.$deposit->deposit_number, [
                ['account_id' => $this->mapping('sales.customer_deposit'), 'description' => 'Customer Deposit', 'debit' => $amount, 'credit' => 0, 'line_order' => 1],
                ['account_id' => $cashBankAccountId, 'description' => 'Cash/Bank', 'debit' => 0, 'credit' => $amount, 'line_order' => 2],
            ], journalDate: $refundDate);
            $deposit->remaining_amount = round((float) $deposit->remaining_amount - $amount, 2);
            $deposit->refund_journal_entry_id = $journal->id;
            $deposit->status = $deposit->remaining_amount <= 0 ? 'refunded' : 'partially_allocated';
            $deposit->refunded_by = auth()->id();
            $deposit->refunded_at = now();
            $deposit->refund_reason = $reason;
            $deposit->save();
            $this->auditSales($this->auditLogService, 'customer_deposit.refunded', 'sales', $deposit, 'deposit_number', ['amount' => $amount, 'refund_date' => $refundDate, 'journal_entry_id' => $journal->id, 'reason' => $reason]);

            return $this->withUsage($deposit->refresh()->load('customer', 'salesOrder', 'cashBankAccount'));
        });
    }

    /**
     * Batalkan satu refund: jurnalnya di-void dan jumlahnya kembali menjadi sisa uang muka.
     */
    public function voidRefund(CustomerDeposit $deposit, int $journalId, ?string $reason = null): CustomerDeposit
    {
        $reason = $this->voidEffectService->requireReason($reason);

        return DocumentLock::run($deposit, function () use ($deposit, $journalId, $reason): CustomerDeposit {
            $journal = $this->refundJournals($deposit)->firstWhere('id', $journalId);
            if ($deposit->status === 'void' || ! $journal) {
                throw ApiException::make('DEPOSIT_REFUND_NOT_ACTIVE', 'Refund ini tidak ditemukan atau sudah dibatalkan.', 422);
            }
            $this->guardDate($journal->journal_date->toDateString(), 'void');
            if (app(TransactionDependents::class)->reconciledJournals([$journalId]) !== []) {
                throw ApiException::make('TRANSACTION_HAS_DEPENDENCY', 'Refund ini sudah masuk rekonsiliasi bank yang selesai, jadi tidak bisa dibatalkan.', 422);
            }

            $amount = $this->refundAmount($journal);
            $this->voidEffectService->voidJournalById($journalId, $reason);
            $latest = $this->refundJournals($deposit)->last();
            $deposit->remaining_amount = round((float) $deposit->remaining_amount + $amount, 2);
            $deposit->refund_journal_entry_id = $latest?->id;
            if (! $latest) {
                $deposit->refunded_by = null;
                $deposit->refunded_at = null;
                $deposit->refund_reason = null;
            }
            $deposit->status = $deposit->statusFromBalance();
            $deposit->save();
            $this->auditSales($this->auditLogService, 'customer_deposit.refund_voided', 'sales', $deposit, 'deposit_number', ['amount' => $amount, 'journal_entry_id' => $journalId, 'reason' => $reason]);

            return $this->withUsage($deposit->refresh()->load('customer', 'salesOrder', 'cashBankAccount'));
        });
    }

    /**
     * Jurnal refund yang masih berlaku, urut dari yang paling lama. Jurnal lain bersumber sama
     * hanyalah jurnal posting uang muka itu sendiri.
     *
     * @return Collection<int,JournalEntry>
     */
    private function refundJournals(CustomerDeposit $deposit): Collection
    {
        if (! $deposit->journal_entry_id) {
            return new Collection;
        }

        return JournalEntry::query()->with('lines.account')
            ->where('source_type', 'customer_deposit')
            ->where('source_id', $deposit->id)
            ->where('status', 'posted')
            ->where('id', '!=', $deposit->journal_entry_id)
            ->orderBy('id')
            ->get();
    }

    private function refundAmount(JournalEntry $journal): float
    {
        return round((float) $journal->lines->sum('debit'), 2);
    }

    /**
     * Pemakaian uang muka yang masih berlaku (faktur dan refund) untuk layar detail.
     */
    private function withUsage(CustomerDeposit $deposit): CustomerDeposit
    {
        $allocations = CustomerDepositAllocation::query()->with('salesInvoice')
            ->where('customer_deposit_id', $deposit->id)
            ->where('status', 'posted')
            ->orderBy('allocation_date')->orderBy('id')
            ->get()
            ->map(fn (CustomerDepositAllocation $allocation): array => [
                'id' => (int) $allocation->id,
                'date' => $allocation->allocation_date?->toDateString(),
                'amount' => (float) $allocation->allocated_amount,
                'document_id' => (int) $allocation->sales_invoice_id,
                'document_number' => $allocation->salesInvoice?->invoice_number,
                'document_date' => $allocation->salesInvoice?->invoice_date?->toDateString(),
            ])->all();

        $refunds = $this->refundJournals($deposit)->map(function (JournalEntry $journal): array {
            $cash = $journal->lines->first(fn ($line): bool => (float) $line->credit > 0);

            return [
                'id' => (int) $journal->id,
                'date' => $journal->journal_date->toDateString(),
                'amount' => $this->refundAmount($journal),
                'cash_bank_account_name' => $cash?->account ? trim($cash->account->account_code.' - '.$cash->account->account_name) : null,
                'journal_number' => $journal->journal_number,
            ];
        })->values()->all();

        return $deposit->setAttribute('allocations', $allocations)->setAttribute('refunds', $refunds);
    }

    public function allocateToInvoice(CustomerDeposit $deposit, SalesInvoice $invoice, float $amount, array $options = []): CustomerDepositAllocation
    {
        if ($deposit->customer_id !== $invoice->customer_id) {
            throw ApiException::make('CUSTOMER_MISMATCH', 'Deposit and invoice customer mismatch.', 422);
        }
        if (! in_array($deposit->status, ['posted', 'partially_allocated'], true)) {
            throw ApiException::make('CUSTOMER_DEPOSIT_NOT_AVAILABLE', 'Customer deposit is not available for allocation.', 422);
        }
        if (! in_array($invoice->status, ['posted', 'partially_paid'], true) || ! $invoice->posted_at) {
            throw ApiException::make('SALES_INVOICE_NOT_PAYABLE', 'Sales invoice must be posted before deposit allocation.', 422);
        }
        if ($amount > (float) $deposit->remaining_amount) {
            throw ApiException::make('CUSTOMER_DEPOSIT_INSUFFICIENT', 'Cannot allocate more than remaining deposit.', 422);
        }
        if ($amount > (float) $invoice->balance_due) {
            throw ApiException::make('CUSTOMER_DEPOSIT_ALLOCATION_EXCEEDS_INVOICE_BALANCE', 'Cannot allocate more than invoice balance due.', 422);
        }
        // Uang muka baru bisa dipakai setelah uangnya ada dan fakturnya terbit.
        $documentDate = $invoice->invoice_date->toDateString();
        $depositDate = $deposit->deposit_date->toDateString();
        $allocationDate = isset($options['allocation_date']) ? Carbon::parse((string) $options['allocation_date'])->toDateString() : max($documentDate, $depositDate);
        if ($allocationDate < $documentDate) {
            $this->rejectDate('ALLOCATION_DATE_BEFORE_DOCUMENT', 'allocation_date', 'Tanggal pemakaian uang muka tidak boleh sebelum tanggal faktur ('.$this->displayDate($documentDate).').');
        }
        if ($allocationDate < $depositDate) {
            $this->rejectDate('ALLOCATION_DATE_BEFORE_DEPOSIT', 'allocation_date', 'Tanggal pemakaian uang muka tidak boleh sebelum tanggal uang muka ('.$this->displayDate($depositDate).').');
        }
        $this->guardDate($allocationDate);

        return DB::connection('tenant')->transaction(function () use ($deposit, $invoice, $amount, $allocationDate, $options) {
            $lockedDeposit = CustomerDeposit::query()->lockForUpdate()->findOrFail($deposit->id);
            $lockedInvoice = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($lockedDeposit->customer_id !== $lockedInvoice->customer_id) {
                throw ApiException::make('CUSTOMER_MISMATCH', 'Deposit and invoice customer mismatch.', 422);
            }
            if (! in_array($lockedDeposit->status, ['posted', 'partially_allocated'], true)) {
                throw ApiException::make('CUSTOMER_DEPOSIT_NOT_AVAILABLE', 'Customer deposit is not available for allocation.', 422);
            }
            if (! in_array($lockedInvoice->status, ['posted', 'partially_paid'], true) || ! $lockedInvoice->posted_at) {
                throw ApiException::make('SALES_INVOICE_NOT_PAYABLE', 'Sales invoice must be posted before deposit allocation.', 422);
            }
            if ($amount > (float) $lockedDeposit->remaining_amount) {
                throw ApiException::make('CUSTOMER_DEPOSIT_INSUFFICIENT', 'Cannot allocate more than remaining deposit.', 422);
            }
            if ($amount > (float) $lockedInvoice->balance_due) {
                throw ApiException::make('CUSTOMER_DEPOSIT_ALLOCATION_EXCEEDS_INVOICE_BALANCE', 'Cannot allocate more than invoice balance due.', 422);
            }

            $journal = $this->journal($deposit, 'Apply customer deposit '.$invoice->invoice_number, [
                ['account_id' => $this->mapping('sales.customer_deposit'), 'description' => 'Customer Deposit', 'debit' => $amount, 'credit' => 0, 'line_order' => 1],
                ['account_id' => $this->accountResolver->resolveInvoiceReceivableAccountId($lockedInvoice), 'description' => 'Accounts Receivable', 'debit' => 0, 'credit' => $amount, 'line_order' => 2],
            ], $lockedInvoice, $allocationDate);

            $metadata = array_filter([
                'source_context' => $options['source_context'] ?? null,
                'notes' => $options['notes'] ?? null,
            ], fn ($value) => $value !== null && $value !== '');

            $allocation = CustomerDepositAllocation::query()->create([
                'customer_deposit_id' => $lockedDeposit->id,
                'sales_invoice_id' => $lockedInvoice->id,
                'allocation_date' => $allocationDate,
                'allocated_amount' => $amount,
                'journal_entry_id' => $journal->id,
                'status' => 'posted',
                'metadata' => $metadata === [] ? null : $metadata,
                'created_by' => auth()->id(),
            ]);
            $journal->source_id = $allocation->id;
            $journal->save();

            $lockedDeposit->allocated_amount = (float) $lockedDeposit->allocated_amount + $amount;
            $lockedDeposit->remaining_amount = (float) $lockedDeposit->remaining_amount - $amount;
            $lockedDeposit->status = $lockedDeposit->remaining_amount <= 0 ? 'fully_allocated' : 'partially_allocated';
            $lockedDeposit->save();
            $lockedInvoice->paid_amount = (float) $lockedInvoice->paid_amount + $amount;
            $lockedInvoice->balance_due = max(0, (float) $lockedInvoice->balance_due - $amount);
            $lockedInvoice->status = $lockedInvoice->balance_due <= 0 ? 'paid' : 'partially_paid';
            $lockedInvoice->save();
            $this->auditSales($this->auditLogService, 'customer_deposit.allocated', 'sales', $lockedDeposit, 'deposit_number', ['allocation_id' => $allocation->id, 'sales_invoice_id' => $lockedInvoice->id, 'amount' => $amount, 'source_context' => $options['source_context'] ?? null]);

            return $allocation->refresh()->load('customerDeposit', 'salesInvoice');
        });
    }

    /**
     * Batalkan satu pemakaian uang muka: jurnalnya di-void, sisa uang muka dan sisa faktur kembali
     * seperti sebelum dipakai.
     */
    public function voidAllocation(CustomerDeposit $deposit, int $allocationId, ?string $reason = null): CustomerDeposit
    {
        $reason = $this->voidEffectService->requireReason($reason);

        return DocumentLock::run($deposit, function () use ($deposit, $allocationId, $reason): CustomerDeposit {
            $allocation = CustomerDepositAllocation::query()->where('customer_deposit_id', $deposit->id)->lockForUpdate()->findOrFail($allocationId);
            if ($allocation->status !== 'posted') {
                throw ApiException::make('CUSTOMER_DEPOSIT_ALLOCATION_ALREADY_VOID', 'Pemakaian uang muka ini sudah dibatalkan.', 422);
            }
            $this->guardDate($allocation->allocation_date->toDateString(), 'void');

            $amount = (float) $allocation->allocated_amount;
            $this->releaseAllocation($allocation, $reason);
            $deposit->allocated_amount = max(0, round((float) $deposit->allocated_amount - $amount, 2));
            $deposit->remaining_amount = round((float) $deposit->remaining_amount + $amount, 2);
            $deposit->status = $deposit->statusFromBalance();
            $deposit->save();
            $this->auditSales($this->auditLogService, 'customer_deposit.allocation_voided', 'sales', $deposit, 'deposit_number', ['allocation_id' => $allocation->id, 'sales_invoice_id' => $allocation->sales_invoice_id, 'amount' => $amount, 'reason' => $reason]);

            return $this->withUsage($deposit->refresh()->load('customer', 'salesOrder', 'cashBankAccount'));
        });
    }

    /**
     * Balik satu alokasi di sisi faktur dan jurnalnya. Angka uang mukanya diurus pemanggil.
     *
     * @return int|null Jurnal yang di-void.
     */
    private function releaseAllocation(CustomerDepositAllocation $allocation, string $reason): ?int
    {
        $amount = (float) $allocation->allocated_amount;
        $document = SalesInvoice::query()->lockForUpdate()->find($allocation->sales_invoice_id);
        if ($document && $document->status !== 'void') {
            $paid = max(0, round((float) $document->paid_amount - $amount, 2));
            // Nilai retur dan diskon pelunasan tetap mengurangi sisa, sama seperti saat pembayaran dibatalkan.
            $settled = round((float) $document->returned_amount + $paid + (float) $document->settlement_discount_amount + (float) $document->withheld_amount - (float) $document->grand_total, 2);
            $returnRefunded = (float) SalesReturnRefund::query()->where('sales_invoice_id', $document->id)->where('status', 'posted')->sum('amount');
            if ($returnRefunded - max(0, $settled) > 0.004) {
                throw ApiException::make('TRANSACTION_HAS_DEPENDENCY', 'Uang untuk retur faktur '.$document->invoice_number.' sudah dikembalikan. Batalkan pengembalian dana returnya lebih dulu.', 422);
            }
            $document->paid_amount = $paid;
            $document->balance_due = max(0, min(-$settled, round((float) $document->balance_due + $amount, 2)));
            $document->status = (float) $document->balance_due > 0
                ? ($paid > 0 ? 'partially_paid' : 'posted')
                : ($paid > 0 ? 'paid' : 'returned');
        }

        // Uang muka pesanan yang terpakai otomatis saat faktur diposting berbagi satu jurnal. Bila masih ada
        // uang muka lain di jurnal itu, sisanya dicatat ulang sebelum jurnal lamanya di-void.
        $journalId = (int) $allocation->journal_entry_id;
        $isInvoiceJournal = $document && $journalId && (int) $document->deposit_allocation_journal_entry_id === $journalId;
        $siblings = CustomerDepositAllocation::query()->where('journal_entry_id', $journalId)->where('status', 'posted')->where('id', '!=', $allocation->id)->get();
        $replacement = $siblings->isEmpty() ? null : $this->replaceSharedJournal($journalId, (float) $siblings->sum('allocated_amount'));
        if ($replacement) {
            CustomerDepositAllocation::query()->whereIn('id', $siblings->pluck('id'))->update(['journal_entry_id' => $replacement->id]);
        }
        if ($isInvoiceJournal) {
            $document->deposit_allocation_journal_entry_id = $replacement?->id;
            $document->applied_down_payment_amount = max(0, round((float) $document->applied_down_payment_amount - $amount, 2));
        }
        $document?->save();

        $voidedJournalId = $this->voidEffectService->voidJournalById($journalId, $reason);
        $allocation->status = 'void';
        $allocation->voided_by = auth()->id();
        $allocation->voided_at = now();
        $allocation->void_reason = $reason;
        $allocation->save();

        return $voidedJournalId;
    }

    private function replaceSharedJournal(int $journalId, float $amount): JournalEntry
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }
        $old = JournalEntry::query()->with('lines')->findOrFail($journalId);
        $journal = $old->replicate();
        $journal->journal_number = $this->documentNumberService->generate($company, DocumentType::JOURNAL_ENTRY, $old->journal_date->toDateString());
        $journal->created_by = auth()->id();
        $journal->posted_by = auth()->id();
        $journal->posted_at = now();
        $journal->save();
        foreach ($old->lines as $line) {
            $journal->lines()->create([
                'account_id' => $line->account_id,
                'description' => $line->description,
                'debit' => (float) $line->debit > 0 ? $amount : 0,
                'credit' => (float) $line->credit > 0 ? $amount : 0,
                'line_order' => $line->line_order,
            ]);
        }

        return $journal;
    }

    public function calculateAvailableForSalesOrder(SalesOrder $order): float
    {
        return (float) CustomerDeposit::query()->where('sales_order_id', $order->id)->whereIn('status', ['posted', 'partially_allocated'])->sum('remaining_amount');
    }

    public function calculateAvailableForCustomer(int $customerId): float
    {
        return (float) CustomerDeposit::query()->where('customer_id', $customerId)->whereIn('status', ['posted', 'partially_allocated'])->sum('remaining_amount');
    }

    public function calculateReceivedForSalesOrder(SalesOrder $order): float
    {
        return (float) $order->deposits()->where('status', '!=', 'void')->sum('amount');
    }

    private function mapping(string $key): int
    {
        app(AccountMappingStorageService::class)->syncDefaultMappingsFromConfig();
        $mapping = AccountMapping::query()->where('mapping_key', $key)->where('is_active', true)->first();
        if (! $mapping?->account_id) {
            throw ApiException::make('ACCOUNT_MAPPING_MISSING', $key === 'sales.customer_deposit' ? 'Mapping akun Uang Muka Pelanggan belum diatur. Silakan atur sales.customer_deposit di Pemetaan Akun.' : 'Required account mapping is missing: '.$key, 422);
        } app(BusinessReferenceValidator::class)->account((int) $mapping->account_id, $key === 'sales.customer_deposit' ? ['liability'] : null);

        return (int) $mapping->account_id;
    }

    private function rejectDate(string $code, string $field, string $message): never
    {
        throw ApiException::make($code, $message, 422, [$field => [$message]]);
    }

    private function displayDate(string $date): string
    {
        return Carbon::parse($date)->format('d/m/Y');
    }

    private function guardDate(string $date, string $action = 'post'): void
    {
        $check = $this->dateGuardService->check($date, $action, 'sales');
        if ($check->denied()) {
            $arr = $check->toArray();
            throw ApiException::make((string) $arr['code'], (string) $arr['message'], 422, (array) $arr['reasons'], (array) $arr['meta']);
        }
    }

    private function ensureCashBankAccount(int $accountId): void
    {
        $account = app(BusinessReferenceValidator::class)->account($accountId, ['asset']);
        if (! $account->isCashBank()) {
            throw ApiException::make('CASH_BANK_ACCOUNT_NOT_VALID', 'Cash/bank account must be active cash or bank account.', 422);
        }
    }

    private function availableDepositRow(CustomerDeposit $deposit, ?int $salesOrderId = null): array
    {
        $matchesSalesOrder = $salesOrderId !== null && (int) $deposit->sales_order_id === $salesOrderId;

        return [
            'id' => $deposit->id,
            'deposit_number' => $deposit->deposit_number,
            'deposit_date' => optional($deposit->deposit_date)->toDateString(),
            'customer_id' => $deposit->customer_id,
            'amount' => (float) $deposit->amount,
            'allocated_amount' => (float) $deposit->allocated_amount,
            'remaining_amount' => (float) $deposit->remaining_amount,
            'sales_order_id' => $deposit->sales_order_id,
            'sales_order_number' => $deposit->salesOrder?->order_number,
            'match_strength' => $matchesSalesOrder ? 'sales_order' : 'customer_only',
        ];
    }

    private function journal(CustomerDeposit $deposit, string $description, array $lines, ?SalesInvoice $invoice = null, ?string $journalDate = null): JournalEntry
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        } $date = $journalDate ?? (string) ($invoice?->invoice_date ?? $deposit->deposit_date);
        $journal = JournalEntry::query()->create(['journal_number' => $this->documentNumberService->generate($company, DocumentType::JOURNAL_ENTRY, $date), 'journal_date' => $date, 'description' => $description, 'status' => 'posted', 'revision_no' => 1, 'source_type' => $invoice ? 'customer_deposit_allocation' : 'customer_deposit', 'source_id' => $invoice?->id ?? $deposit->id, 'source_number' => $invoice?->invoice_number ?? $deposit->deposit_number, 'source_revision' => $invoice?->revision_no ?? 1, 'source_module' => 'sales', 'is_system_generated' => true, 'created_by' => auth()->id(), 'posted_by' => auth()->id(), 'posted_at' => now()]);
        $journal->lines()->createMany($lines);

        return $journal->refresh();
    }
}
