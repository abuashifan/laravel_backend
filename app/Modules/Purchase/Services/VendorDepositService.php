<?php

namespace App\Modules\Purchase\Services;

use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Services\AccountMappingStorageService;
use App\Modules\Purchase\Models\PurchaseOrder;
use App\Modules\Purchase\Models\PurchaseReturnRefund;
use App\Modules\Purchase\Models\VendorBill;
use App\Modules\Purchase\Models\VendorDeposit;
use App\Modules\Purchase\Models\VendorDepositAllocation;
use App\Modules\Purchase\Services\Concerns\HandlesPurchaseDocuments;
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

class VendorDepositService
{
    use AppliesListQuery;
    use ChangesTransactionDocuments;
    use HandlesPurchaseDocuments;
    use TracksDocumentHistory;

    protected array $listSearchable = ['deposit_number'];

    protected array $listSearchableRelations = ['vendor' => ['name', 'contact_code']];

    protected string $listDateColumn = 'deposit_date';

    protected string $listStatusColumn = 'status';

    protected array $listDefaultSort = ['deposit_date' => 'desc', 'id' => 'desc'];

    protected array $listSortable = ['deposit_number', 'deposit_date', 'status', 'created_at'];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DocumentNumberService $documentNumberService,
        private readonly TransactionDateGuardService $dateGuardService,
        private readonly PurchaseAccountResolverService $accountResolver,
        private readonly TransactionVoidEffectService $voidEffectService,
        private readonly ?AuditLogService $auditLogService = null,
    ) {}

    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator|Collection<int,VendorDeposit>
     */
    public function list(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = VendorDeposit::query()->with('vendor', 'purchaseOrder', 'cashBankAccount');

        if (! empty($filters['vendor_id'])) {
            $query->where('vendor_id', (int) $filters['vendor_id']);
        }

        return $this->applyListQuery($query, $filters);
    }

    public function find(int $id): VendorDeposit
    {
        return $this->withUsage(VendorDeposit::query()->with('vendor', 'purchaseOrder', 'cashBankAccount')->findOrFail($id));
    }

    public function availableForVendor(int $vendorId, array $filters = []): array
    {
        $purchaseOrderId = isset($filters['purchase_order_id']) ? (int) $filters['purchase_order_id'] : null;

        $deposits = VendorDeposit::query()
            ->with('purchaseOrder')
            ->where('vendor_id', $vendorId)
            ->whereIn('status', ['posted', 'partially_allocated'])
            ->where('remaining_amount', '>', 0)
            ->when($purchaseOrderId, fn ($query) => $query->orderByRaw('case when purchase_order_id = ? then 0 else 1 end', [$purchaseOrderId]))
            ->orderBy('deposit_date')
            ->orderBy('id')
            ->get()
            ->map(fn (VendorDeposit $deposit): array => $this->availableDepositRow($deposit, $purchaseOrderId))
            ->values()
            ->all();

        return [
            'vendor_id' => $vendorId,
            'unapplied_total' => round((float) collect($deposits)->sum('remaining_amount'), 2),
            'deposits' => $deposits,
        ];
    }

    public function availableForPurchaseOrder(int $purchaseOrderId): array
    {
        $order = PurchaseOrder::query()->findOrFail($purchaseOrderId);

        return $this->availableForVendor((int) $order->vendor_id, ['purchase_order_id' => $order->id]);
    }

    public function availableForBill(int $vendorBillId): array
    {
        $bill = VendorBill::query()->findOrFail($vendorBillId);

        return $this->availableForVendor((int) $bill->vendor_id, [
            'purchase_order_id' => $bill->purchase_order_id,
        ]);
    }

    public function calculateUnappliedTotalForVendor(int $vendorId): float
    {
        return round((float) VendorDeposit::query()
            ->where('vendor_id', $vendorId)
            ->whereIn('status', ['posted', 'partially_allocated'])
            ->where('remaining_amount', '>', 0)
            ->sum('remaining_amount'), 2);
    }

    public function create(array $data): VendorDeposit
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }

        $amount = (float) $data['amount'];
        if ($amount <= 0) {
            throw ApiException::make('AMOUNT_INVALID', 'Amount must be greater than zero.', 422);
        }
        $this->ensureVendorExists((int) $data['vendor_id']);
        $this->ensureCashBankAccount((int) $data['cash_bank_account_id']);

        $deposit = VendorDeposit::query()->create(array_merge($data, [
            'deposit_number' => $this->documentNumberService->generate($company, DocumentType::VENDOR_DEPOSIT, (string) $data['deposit_date']),
            'remaining_amount' => $amount,
            'allocated_amount' => 0,
            'status' => 'draft',
            'created_by' => auth()->id(),
        ]))->refresh()->load('vendor', 'purchaseOrder', 'cashBankAccount');

        return $this->shouldAutoPostOnCreateAccountingWorkflow() ? $this->post($deposit) : $deposit;
    }

    public function createFromPurchaseOrder(PurchaseOrder $order, array $depositData): VendorDeposit
    {
        return $this->create(array_merge($depositData, [
            'vendor_id' => $order->vendor_id,
            'purchase_order_id' => $order->id,
            'currency_code' => $order->currency_code,
            'exchange_rate' => $order->exchange_rate,
            'source_type' => 'purchase_order',
            'source_id' => $order->id,
            'source_number' => $order->order_number,
            'source_revision' => $order->revision_no,
        ]));
    }

    public function calculateReceivedForPurchaseOrder(PurchaseOrder $order): float
    {
        return (float) $order->deposits()->where('status', '!=', 'void')->sum('amount');
    }

    /**
     * Edit deposit vendor menurut mode lock/open (`TransactionPolicyService`).
     * Draft diedit langsung; yang sudah posted (mode open) jurnal lamanya di-void lalu diposting ulang dengan nomor yang sama. Deposit yang sudah dialokasikan atau di-refund tertaut transaksi lain.
     */
    public function update(VendorDeposit $deposit, array $data): VendorDeposit
    {
        return DocumentLock::run($deposit, function () use ($deposit, $data): VendorDeposit {
            return $this->withDocumentHistory($deposit, fn (): VendorDeposit => $this->applyUpdate($deposit, $data));
        });
    }

    private function applyUpdate(VendorDeposit $deposit, array $data): VendorDeposit
    {
        $this->changePolicy()->assertDocumentChange(
            TransactionPolicyService::CHANGE_EDIT,
            TransactionModule::PURCHASE,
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
     * Hapus deposit vendor. Status tanpa efek dihapus permanen; yang sudah berefek
     * di-void lewat jalur void biasa lalu ditandai terhapus.
     */
    public function delete(VendorDeposit $deposit, ?string $reason = null): void
    {
        DocumentLock::run($deposit, function () use ($deposit, $reason): void {
            $this->changePolicy()->assertDocumentChange(
                TransactionPolicyService::CHANGE_DELETE,
                TransactionModule::PURCHASE,
                (string) $deposit->status,
                $this->dependents($deposit),
                $deposit->deposit_date?->toDateString(),
            );

            $reason = trim((string) $reason);

            if (in_array($deposit->status, ['draft'], true)) {
                $this->auditPurchase($this->auditLogService, 'vendor_deposit.deleted', $deposit, 'deposit_number', ['reason' => $reason, 'permanent' => true]);
                if (method_exists($deposit, 'lines')) {
                    $deposit->lines()->delete();
                }
                $deposit->forceDelete();

                return;
            }

            $voided = $this->void($deposit, $this->deleteVoidReason($reason));
            $this->markVoidedDocumentDeleted($voided, $reason);
            $this->auditPurchase($this->auditLogService, 'vendor_deposit.deleted', $voided, 'deposit_number', ['reason' => $reason, 'permanent' => false]);
        });
    }

    /**
     * Transaksi lain yang masih bergantung pada deposit vendor ini.
     *
     * @return list<string>
     */
    public function dependents(VendorDeposit $deposit): array
    {
        $deps = app(TransactionDependents::class);
        $docIds = VendorDepositAllocation::query()->where('vendor_deposit_id', $deposit->id)->where('status', 'posted')->pluck('vendor_bill_id');
        $refund = $deposit->refund_journal_entry_id ? ['pengembalian (refund) deposit'] : [];

        return array_merge(
            $deps->documents('alokasi ke', VendorBill::query()->whereIn('id', $docIds)->pluck('bill_number')),
            $refund,
            $deps->reconciledSource('vendor_deposit', (int) $deposit->id),
        );
    }

    private function reopenToDraft(VendorDeposit $deposit, string $reason): void
    {
        $this->guardDate((string) $deposit->deposit_date, 'void');
        $this->voidEffectService->voidJournalsForSource('vendor_deposit', (int) $deposit->id, $reason);
        $deposit->status = 'draft';
        $deposit->journal_entry_id = null;
        $deposit->posted_by = null;
        $deposit->posted_at = null;
        $deposit->allocated_amount = 0;
        $deposit->remaining_amount = $deposit->amount;
        $deposit->save();
        $this->auditPurchase($this->auditLogService, 'vendor_deposit.reopened', $deposit, 'deposit_number', ['reason' => $reason]);
    }

    private function updateDraft(VendorDeposit $deposit, array $data): VendorDeposit
    {
        $amount = (float) ($data['amount'] ?? $deposit->amount);
        if ($amount <= 0) {
            throw ApiException::make('AMOUNT_INVALID', 'Amount must be greater than zero.', 422);
        }
        $this->ensureVendorExists((int) ($data['vendor_id'] ?? $deposit->vendor_id));
        $this->ensureCashBankAccount((int) ($data['cash_bank_account_id'] ?? $deposit->cash_bank_account_id));

        $header = $data;
        unset($header['deposit_number'], $header['status'], $header['allocated_amount'], $header['remaining_amount']);
        $deposit->fill($header);
        $deposit->allocated_amount = 0;
        $deposit->remaining_amount = $amount;
        $deposit->save();

        return $deposit->refresh();
    }

    public function post(VendorDeposit $deposit): VendorDeposit
    {
        return DocumentLock::run($deposit, function () use ($deposit): VendorDeposit {
            if ($deposit->status === 'posted') {
                throw ApiException::make('DOCUMENT_ALREADY_POSTED', 'Document has already been posted.', 422);
            }
            $this->guardDate((string) $deposit->deposit_date);
            $this->ensureCashBankAccount((int) $deposit->cash_bank_account_id);

            $journal = $this->journal($deposit, 'Vendor deposit '.$deposit->deposit_number, [
                ['account_id' => $this->mapping('purchase.vendor_deposit'), 'description' => 'Vendor Deposit', 'debit' => $deposit->amount, 'credit' => 0, 'line_order' => 1],
                ['account_id' => $deposit->cash_bank_account_id, 'description' => 'Cash/Bank', 'debit' => 0, 'credit' => $deposit->amount, 'line_order' => 2],
            ]);
            $deposit->status = 'posted';
            $deposit->journal_entry_id = $journal->id;
            $deposit->posted_by = auth()->id();
            $deposit->posted_at = now();
            $deposit->remaining_amount = $deposit->amount;
            $deposit->save();

            return $deposit->refresh()->load('vendor', 'purchaseOrder', 'cashBankAccount');
        });
    }

    public function void(VendorDeposit $deposit, ?string $reason = null): VendorDeposit
    {
        return DocumentLock::run($deposit, function () use ($deposit, $reason): VendorDeposit {
            if ($deposit->status === 'void') {
                throw ApiException::make('VENDOR_DEPOSIT_ALREADY_VOID', 'Vendor deposit already void.', 422);
            }
            $reason = $this->voidEffectService->requireReason($reason);
            $this->guardDate((string) $deposit->deposit_date, 'void');

            $journalIds = $this->voidEffectService->voidJournalsForSource('vendor_deposit', (int) $deposit->id, $reason);
            $allocations = VendorDepositAllocation::query()->where('vendor_deposit_id', $deposit->id)->where('status', 'posted')->get();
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
            $this->auditPurchase($this->auditLogService, 'vendor_deposit.voided', $deposit, 'deposit_number', ['reason' => $reason, 'voided_journal_ids' => array_values(array_unique($journalIds)), 'voided_allocation_ids' => $allocations->pluck('id')->all()]);

            return $deposit->refresh()->load('vendor', 'purchaseOrder', 'cashBankAccount');
        });
    }

    /**
     * Catat sisa uang muka yang dikembalikan pemasok. Jurnalnya memakai tanggal uang kembali diterima
     * (bukan tanggal uang muka dibayar), supaya kas per bulan sesuai kenyataan.
     */
    public function refund(VendorDeposit $deposit, float $amount, string $refundDate, ?int $cashBankAccountId = null, ?string $reason = null): VendorDeposit
    {
        return DocumentLock::run($deposit, function () use ($deposit, $amount, $refundDate, $cashBankAccountId, $reason): VendorDeposit {
            if (! in_array($deposit->status, ['posted', 'partially_allocated'], true)) {
                throw ApiException::make('VENDOR_DEPOSIT_NOT_AVAILABLE', 'Uang muka ini tidak bisa direfund: belum diposting, sudah dibatalkan, atau sudah tidak bersisa.', 422);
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

            $journal = $this->journal($deposit, 'Refund vendor deposit '.$deposit->deposit_number, [
                ['account_id' => $cashBankAccountId, 'description' => 'Cash/Bank', 'debit' => $amount, 'credit' => 0, 'line_order' => 1],
                ['account_id' => $this->mapping('purchase.vendor_deposit'), 'description' => 'Vendor Deposit', 'debit' => 0, 'credit' => $amount, 'line_order' => 2],
            ], journalDate: $refundDate);
            $deposit->remaining_amount = round((float) $deposit->remaining_amount - $amount, 2);
            $deposit->refund_journal_entry_id = $journal->id;
            $deposit->status = $deposit->remaining_amount <= 0 ? 'refunded' : 'partially_allocated';
            $deposit->refunded_by = auth()->id();
            $deposit->refunded_at = now();
            $deposit->refund_reason = $reason;
            $deposit->save();
            $this->auditPurchase($this->auditLogService, 'vendor_deposit.refunded', $deposit, 'deposit_number', ['amount' => $amount, 'refund_date' => $refundDate, 'journal_entry_id' => $journal->id, 'reason' => $reason]);

            return $this->withUsage($deposit->refresh()->load('vendor', 'purchaseOrder', 'cashBankAccount'));
        });
    }

    /**
     * Batalkan satu refund: jurnalnya di-void dan jumlahnya kembali menjadi sisa uang muka.
     */
    public function voidRefund(VendorDeposit $deposit, int $journalId, ?string $reason = null): VendorDeposit
    {
        $reason = $this->voidEffectService->requireReason($reason);

        return DocumentLock::run($deposit, function () use ($deposit, $journalId, $reason): VendorDeposit {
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
            $this->auditPurchase($this->auditLogService, 'vendor_deposit.refund_voided', $deposit, 'deposit_number', ['amount' => $amount, 'journal_entry_id' => $journalId, 'reason' => $reason]);

            return $this->withUsage($deposit->refresh()->load('vendor', 'purchaseOrder', 'cashBankAccount'));
        });
    }

    /**
     * Jurnal refund yang masih berlaku, urut dari yang paling lama. Jurnal lain bersumber sama
     * hanyalah jurnal posting uang muka itu sendiri.
     *
     * @return Collection<int,JournalEntry>
     */
    private function refundJournals(VendorDeposit $deposit): Collection
    {
        if (! $deposit->journal_entry_id) {
            return new Collection;
        }

        return JournalEntry::query()->with('lines.account')
            ->where('source_type', 'vendor_deposit')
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
     * Pemakaian uang muka yang masih berlaku (tagihan dan refund) untuk layar detail.
     */
    private function withUsage(VendorDeposit $deposit): VendorDeposit
    {
        $allocations = VendorDepositAllocation::query()->with('vendorBill')
            ->where('vendor_deposit_id', $deposit->id)
            ->where('status', 'posted')
            ->orderBy('allocation_date')->orderBy('id')
            ->get()
            ->map(fn (VendorDepositAllocation $allocation): array => [
                'id' => (int) $allocation->id,
                'date' => $allocation->allocation_date?->toDateString(),
                'amount' => (float) $allocation->allocated_amount,
                'document_id' => (int) $allocation->vendor_bill_id,
                'document_number' => $allocation->vendorBill?->bill_number,
                'document_date' => $allocation->vendorBill?->bill_date?->toDateString(),
            ])->all();

        $refunds = $this->refundJournals($deposit)->map(function (JournalEntry $journal): array {
            $cash = $journal->lines->first(fn ($line): bool => (float) $line->debit > 0);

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

    public function allocateToBill(VendorDeposit $deposit, VendorBill $bill, float $amount, array $options = []): VendorDepositAllocation
    {
        if ($deposit->vendor_id !== $bill->vendor_id) {
            throw ApiException::make('VENDOR_MISMATCH', 'Deposit and bill vendor mismatch.', 422);
        }
        if (! in_array($deposit->status, ['posted', 'partially_allocated'], true)) {
            throw ApiException::make('VENDOR_DEPOSIT_NOT_AVAILABLE', 'Vendor deposit is not available for allocation.', 422);
        }
        if (! in_array($bill->status, ['posted', 'partially_paid'], true) || ! $bill->posted_at) {
            throw ApiException::make('VENDOR_BILL_NOT_PAYABLE', 'Vendor bill must be posted before deposit allocation.', 422);
        }
        if ($amount > (float) $deposit->remaining_amount) {
            throw ApiException::make('VENDOR_DEPOSIT_INSUFFICIENT', 'Cannot allocate more than remaining deposit.', 422);
        }
        if ($amount > (float) $bill->balance_due) {
            throw ApiException::make('VENDOR_DEPOSIT_ALLOCATION_EXCEEDS_BILL', 'Allocation exceeds bill balance.', 422);
        }
        // Uang muka baru bisa dipakai setelah uangnya ada dan tagihannya terbit.
        $documentDate = $bill->bill_date->toDateString();
        $depositDate = $deposit->deposit_date->toDateString();
        $allocationDate = isset($options['allocation_date']) ? Carbon::parse((string) $options['allocation_date'])->toDateString() : max($documentDate, $depositDate);
        if ($allocationDate < $documentDate) {
            $this->rejectDate('ALLOCATION_DATE_BEFORE_DOCUMENT', 'allocation_date', 'Tanggal pemakaian uang muka tidak boleh sebelum tanggal tagihan ('.$this->displayDate($documentDate).').');
        }
        if ($allocationDate < $depositDate) {
            $this->rejectDate('ALLOCATION_DATE_BEFORE_DEPOSIT', 'allocation_date', 'Tanggal pemakaian uang muka tidak boleh sebelum tanggal uang muka ('.$this->displayDate($depositDate).').');
        }
        $this->guardDate($allocationDate);

        return DB::connection('tenant')->transaction(function () use ($deposit, $bill, $amount, $allocationDate, $options) {
            $lockedDeposit = VendorDeposit::query()->lockForUpdate()->findOrFail($deposit->id);
            $lockedBill = VendorBill::query()->lockForUpdate()->findOrFail($bill->id);

            if ($lockedDeposit->vendor_id !== $lockedBill->vendor_id) {
                throw ApiException::make('VENDOR_MISMATCH', 'Deposit and bill vendor mismatch.', 422);
            }
            if (! in_array($lockedDeposit->status, ['posted', 'partially_allocated'], true)) {
                throw ApiException::make('VENDOR_DEPOSIT_NOT_AVAILABLE', 'Vendor deposit is not available for allocation.', 422);
            }
            if (! in_array($lockedBill->status, ['posted', 'partially_paid'], true) || ! $lockedBill->posted_at) {
                throw ApiException::make('VENDOR_BILL_NOT_PAYABLE', 'Vendor bill must be posted before deposit allocation.', 422);
            }
            if ($amount > (float) $lockedDeposit->remaining_amount) {
                throw ApiException::make('VENDOR_DEPOSIT_INSUFFICIENT', 'Cannot allocate more than remaining deposit.', 422);
            }
            if ($amount > (float) $lockedBill->balance_due) {
                throw ApiException::make('VENDOR_DEPOSIT_ALLOCATION_EXCEEDS_BILL', 'Allocation exceeds bill balance.', 422);
            }

            $journal = $this->journal($lockedDeposit, 'Apply vendor deposit '.$lockedBill->bill_number, [
                ['account_id' => $this->accountResolver->resolveBillPayableAccountId($lockedBill), 'description' => 'Accounts Payable', 'debit' => $amount, 'credit' => 0, 'line_order' => 1],
                ['account_id' => $this->mapping('purchase.vendor_deposit'), 'description' => 'Vendor Deposit', 'debit' => 0, 'credit' => $amount, 'line_order' => 2],
            ], $lockedBill, $allocationDate);

            $metadata = array_filter([
                'source_context' => $options['source_context'] ?? null,
                'notes' => $options['notes'] ?? null,
            ], fn ($value) => $value !== null && $value !== '');

            $allocation = VendorDepositAllocation::query()->create([
                'vendor_deposit_id' => $lockedDeposit->id,
                'vendor_bill_id' => $lockedBill->id,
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

            $lockedBill->applied_vendor_deposit_amount = (float) $lockedBill->applied_vendor_deposit_amount + $amount;
            $lockedBill->paid_amount = (float) $lockedBill->paid_amount + $amount;
            $lockedBill->balance_due = max(0, (float) $lockedBill->balance_due - $amount);
            $lockedBill->status = $lockedBill->balance_due <= 0 ? 'paid' : 'partially_paid';
            $lockedBill->deposit_allocation_journal_entry_id = $journal->id;
            $lockedBill->save();
            $this->auditPurchase($this->auditLogService, 'vendor_deposit.allocated', $lockedDeposit, 'deposit_number', ['allocation_id' => $allocation->id, 'vendor_bill_id' => $lockedBill->id, 'amount' => $amount, 'source_context' => $options['source_context'] ?? null]);

            return $allocation->refresh()->load('vendorDeposit', 'vendorBill');
        });
    }

    /**
     * Batalkan satu pemakaian uang muka: jurnalnya di-void, sisa uang muka dan sisa tagihan kembali
     * seperti sebelum dipakai.
     */
    public function voidAllocation(VendorDeposit $deposit, int $allocationId, ?string $reason = null): VendorDeposit
    {
        $reason = $this->voidEffectService->requireReason($reason);

        return DocumentLock::run($deposit, function () use ($deposit, $allocationId, $reason): VendorDeposit {
            $allocation = VendorDepositAllocation::query()->where('vendor_deposit_id', $deposit->id)->lockForUpdate()->findOrFail($allocationId);
            if ($allocation->status !== 'posted') {
                throw ApiException::make('VENDOR_DEPOSIT_ALLOCATION_ALREADY_VOID', 'Pemakaian uang muka ini sudah dibatalkan.', 422);
            }
            $this->guardDate($allocation->allocation_date->toDateString(), 'void');

            $amount = (float) $allocation->allocated_amount;
            $this->releaseAllocation($allocation, $reason);
            $deposit->allocated_amount = max(0, round((float) $deposit->allocated_amount - $amount, 2));
            $deposit->remaining_amount = round((float) $deposit->remaining_amount + $amount, 2);
            $deposit->status = $deposit->statusFromBalance();
            $deposit->save();
            $this->auditPurchase($this->auditLogService, 'vendor_deposit.allocation_voided', $deposit, 'deposit_number', ['allocation_id' => $allocation->id, 'vendor_bill_id' => $allocation->vendor_bill_id, 'amount' => $amount, 'reason' => $reason]);

            return $this->withUsage($deposit->refresh()->load('vendor', 'purchaseOrder', 'cashBankAccount'));
        });
    }

    /**
     * Balik satu alokasi di sisi tagihan dan jurnalnya. Angka uang mukanya diurus pemanggil.
     *
     * @return int|null Jurnal yang di-void.
     */
    private function releaseAllocation(VendorDepositAllocation $allocation, string $reason): ?int
    {
        $amount = (float) $allocation->allocated_amount;
        $document = VendorBill::query()->lockForUpdate()->find($allocation->vendor_bill_id);
        if ($document && $document->status !== 'void') {
            $paid = max(0, round((float) $document->paid_amount - $amount, 2));
            // Nilai retur dan diskon pelunasan tetap mengurangi sisa, sama seperti saat pembayaran dibatalkan.
            $settled = round((float) $document->returned_amount + $paid + (float) $document->settlement_discount_amount - (float) $document->grand_total, 2);
            $returnRefunded = (float) PurchaseReturnRefund::query()->where('vendor_bill_id', $document->id)->where('status', 'posted')->sum('amount');
            if ($returnRefunded - max(0, $settled) > 0.004) {
                throw ApiException::make('TRANSACTION_HAS_DEPENDENCY', 'Uang untuk retur tagihan '.$document->bill_number.' sudah dikembalikan. Batalkan pengembalian dana returnya lebih dulu.', 422);
            }
            $document->paid_amount = $paid;
            $document->balance_due = max(0, min(-$settled, round((float) $document->balance_due + $amount, 2)));
            $document->status = (float) $document->balance_due > 0
                ? ($paid > 0 ? 'partially_paid' : 'posted')
                : ($paid > 0 ? 'paid' : 'returned');
        }

        $journalId = (int) $allocation->journal_entry_id;
        if ($document) {
            $document->applied_vendor_deposit_amount = max(0, round((float) $document->applied_vendor_deposit_amount - $amount, 2));
            if ((int) $document->deposit_allocation_journal_entry_id === $journalId) {
                $document->deposit_allocation_journal_entry_id = VendorDepositAllocation::query()
                    ->where('vendor_bill_id', $document->id)->where('status', 'posted')->where('id', '!=', $allocation->id)
                    ->orderByDesc('id')->value('journal_entry_id');
            }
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

    public function calculateAvailableForPurchaseOrder(PurchaseOrder $order): float
    {
        return (float) VendorDeposit::query()->where('purchase_order_id', $order->id)->whereIn('status', ['posted', 'partially_allocated'])->sum('remaining_amount');
    }

    public function calculateAvailableForVendor(int $vendorId): float
    {
        return (float) VendorDeposit::query()->where('vendor_id', $vendorId)->whereIn('status', ['posted', 'partially_allocated'])->sum('remaining_amount');
    }

    private function mapping(string $key): int
    {
        app(AccountMappingStorageService::class)->syncDefaultMappingsFromConfig();
        $mapping = AccountMapping::query()->where('mapping_key', $key)->where('is_active', true)->first();
        if (! $mapping?->account_id) {
            throw ApiException::make(
                'ACCOUNT_MAPPING_MISSING',
                $key === 'purchase.vendor_deposit'
                    ? 'Mapping akun Uang Muka Pemasok belum diatur. Silakan atur purchase.vendor_deposit di Pemetaan Akun.'
                    : 'Required account mapping is missing: '.$key,
                422
            );
        }
        app(BusinessReferenceValidator::class)->account((int) $mapping->account_id, $key === 'purchase.vendor_deposit' ? ['asset'] : null);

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
        $check = $this->dateGuardService->check($date, $action, 'purchase');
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

    private function availableDepositRow(VendorDeposit $deposit, ?int $purchaseOrderId = null): array
    {
        $matchesPurchaseOrder = $purchaseOrderId !== null && (int) $deposit->purchase_order_id === $purchaseOrderId;

        return [
            'id' => $deposit->id,
            'deposit_number' => $deposit->deposit_number,
            'deposit_date' => optional($deposit->deposit_date)->toDateString(),
            'vendor_id' => $deposit->vendor_id,
            'amount' => (float) $deposit->amount,
            'allocated_amount' => (float) $deposit->allocated_amount,
            'remaining_amount' => (float) $deposit->remaining_amount,
            'purchase_order_id' => $deposit->purchase_order_id,
            'purchase_order_number' => $deposit->purchaseOrder?->order_number,
            'match_strength' => $matchesPurchaseOrder ? 'purchase_order' : 'vendor_only',
        ];
    }

    private function journal(VendorDeposit $deposit, string $description, array $lines, ?VendorBill $bill = null, ?string $journalDate = null): JournalEntry
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }
        $date = $journalDate ?? (string) ($bill?->bill_date ?? $deposit->deposit_date);
        $journal = JournalEntry::query()->create([
            'journal_number' => $this->documentNumberService->generate($company, DocumentType::JOURNAL_ENTRY, $date),
            'journal_date' => $date,
            'description' => $description,
            'status' => 'posted',
            'revision_no' => 1,
            'source_type' => $bill ? 'vendor_deposit_allocation' : 'vendor_deposit',
            'source_id' => $bill?->id ?? $deposit->id,
            'source_number' => $bill?->bill_number ?? $deposit->deposit_number,
            'source_revision' => $bill?->revision_no ?? 1,
            'source_module' => 'purchase',
            'is_system_generated' => true,
            'created_by' => auth()->id(),
            'posted_by' => auth()->id(),
            'posted_at' => now(),
        ]);
        $journal->lines()->createMany($lines);

        return $journal->refresh();
    }
}
