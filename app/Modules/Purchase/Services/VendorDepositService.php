<?php

namespace App\Modules\Purchase\Services;

use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Services\AccountMappingStorageService;
use App\Modules\Purchase\Models\PurchaseOrder;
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
        return VendorDeposit::query()->with('vendor', 'purchaseOrder', 'cashBankAccount')->findOrFail($id);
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
                $bill = VendorBill::query()->lockForUpdate()->find($allocation->vendor_bill_id);
                if ($bill && $bill->status !== 'void') {
                    $bill->paid_amount = max(0, (float) $bill->paid_amount - (float) $allocation->allocated_amount);
                    $bill->applied_vendor_deposit_amount = max(0, (float) $bill->applied_vendor_deposit_amount - (float) $allocation->allocated_amount);
                    $bill->balance_due = min((float) $bill->grand_total, (float) $bill->balance_due + (float) $allocation->allocated_amount);
                    $bill->status = $bill->paid_amount > 0 ? 'partially_paid' : 'posted';
                    $bill->save();
                }
                $journalId = $this->voidEffectService->voidJournalById((int) $allocation->journal_entry_id, $reason);
                if ($journalId) {
                    $journalIds[] = $journalId;
                }
                $allocation->status = 'void';
                $allocation->voided_by = auth()->id();
                $allocation->voided_at = now();
                $allocation->void_reason = $reason;
                $allocation->save();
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

    public function refund(VendorDeposit $deposit, float $amount, ?string $reason = null): VendorDeposit
    {
        return DocumentLock::run($deposit, function () use ($deposit, $amount, $reason): VendorDeposit {
            if ($amount > (float) $deposit->remaining_amount) {
                throw ApiException::make('REFUND_EXCEEDS_REMAINING_DEPOSIT', 'Refund exceeds remaining deposit.', 422);
            }
            $this->guardDate((string) $deposit->deposit_date);

            $journal = $this->journal($deposit, 'Refund vendor deposit '.$deposit->deposit_number, [
                ['account_id' => $deposit->cash_bank_account_id, 'description' => 'Cash/Bank', 'debit' => $amount, 'credit' => 0, 'line_order' => 1],
                ['account_id' => $this->mapping('purchase.vendor_deposit'), 'description' => 'Vendor Deposit', 'debit' => 0, 'credit' => $amount, 'line_order' => 2],
            ]);
            $deposit->remaining_amount = (float) $deposit->remaining_amount - $amount;
            $deposit->refund_journal_entry_id = $journal->id;
            $deposit->status = $deposit->remaining_amount <= 0 ? 'refunded' : 'partially_allocated';
            $deposit->refunded_by = auth()->id();
            $deposit->refunded_at = now();
            $deposit->refund_reason = $reason;
            $deposit->save();

            return $deposit->refresh()->load('vendor', 'purchaseOrder', 'cashBankAccount');
        });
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
        $allocationDate = (string) ($options['allocation_date'] ?? $bill->bill_date);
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

    public function voidAllocation(VendorDepositAllocation $allocation, ?string $reason = null): VendorDepositAllocation
    {
        if ($allocation->status === 'void') {
            throw ApiException::make('VENDOR_DEPOSIT_ALLOCATION_ALREADY_VOID', 'Vendor deposit allocation already void.', 422);
        }
        $reason = $this->voidEffectService->requireReason($reason);
        $this->guardDate((string) $allocation->allocation_date, 'void');

        return DB::connection('tenant')->transaction(function () use ($allocation, $reason) {
            $lockedAllocation = VendorDepositAllocation::query()->lockForUpdate()->findOrFail($allocation->id);
            $deposit = VendorDeposit::query()->lockForUpdate()->findOrFail($lockedAllocation->vendor_deposit_id);
            $bill = VendorBill::query()->lockForUpdate()->find($lockedAllocation->vendor_bill_id);
            $amount = (float) $lockedAllocation->allocated_amount;

            if ($bill && $bill->status !== 'void') {
                $bill->paid_amount = max(0, (float) $bill->paid_amount - $amount);
                $bill->applied_vendor_deposit_amount = max(0, (float) $bill->applied_vendor_deposit_amount - $amount);
                $bill->balance_due = min((float) $bill->grand_total, (float) $bill->balance_due + $amount);
                $bill->status = $bill->paid_amount > 0 ? 'partially_paid' : 'posted';
                $bill->save();
            }

            $deposit->allocated_amount = max(0, (float) $deposit->allocated_amount - $amount);
            $deposit->remaining_amount = (float) $deposit->remaining_amount + $amount;
            $deposit->status = $deposit->allocated_amount <= 0 ? 'posted' : 'partially_allocated';
            $deposit->save();

            $this->voidEffectService->voidJournalById((int) $lockedAllocation->journal_entry_id, $reason);
            $lockedAllocation->status = 'void';
            $lockedAllocation->voided_by = auth()->id();
            $lockedAllocation->voided_at = now();
            $lockedAllocation->void_reason = $reason;
            $lockedAllocation->save();

            return $lockedAllocation->refresh()->load('vendorDeposit', 'vendorBill');
        });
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
