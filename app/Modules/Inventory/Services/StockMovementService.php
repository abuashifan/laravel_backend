<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\Product;
use App\Modules\Settings\Services\Concerns\AutoPostsOnCreate;
use App\Shared\Api\AppliesListQuery;
use App\Shared\Audit\AuditLogService;
use App\Shared\DocumentNumbering\DocumentNumberService;
use App\Shared\DocumentNumbering\DocumentType;
use App\Shared\Exceptions\ApiException;
use App\Shared\Tenant\TenantContext;
use App\Shared\TransactionLifecycle\ChangesTransactionDocuments;
use App\Shared\TransactionLifecycle\DocumentLock;
use App\Shared\TransactionLifecycle\TracksDocumentHistory;
use App\Shared\TransactionLifecycle\TransactionModule;
use App\Shared\TransactionLifecycle\TransactionPolicyService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class StockMovementService
{
    use AppliesListQuery;
    use AutoPostsOnCreate;
    use ChangesTransactionDocuments;
    use TracksDocumentHistory;

    /**
     * `source_number` disertakan karena placeholder halamannya berbunyi
     * "Nomor, sumber..." -- 00-conventions.md 4 hanya menyebut
     * `movement_number` + `description`, tapi prinsip di 4 itu sendiri adalah
     * menepati janji placeholder.
     */
    protected array $listSearchable = ['movement_number', 'source_number', 'description'];

    protected array $listSearchableRelations = [];

    protected string $listDateColumn = 'movement_date';

    protected string $listStatusColumn = 'status';

    protected array $listDefaultSort = ['movement_date' => 'desc', 'id' => 'desc'];

    protected array $listSortable = ['movement_number', 'movement_date', 'movement_type', 'status', 'created_at'];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DocumentNumberService $documentNumberService,
        private readonly StockMovementValidationService $validation,
        private readonly InventoryQuantityService $qtyService,
        private readonly InventorySourceService $sourceService,
        private readonly StockMovementJournalService $journalService,
        private readonly StockBalanceService $stockBalanceService,
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * Mengembalikan `LengthAwarePaginator` saat `page`/`per_page` dikirim, atau
     * `Collection` tanpa paginasi saat tidak -- lihat kontrak di
     * `AppliesListQuery::applyListQuery()`.
     *
     * Status dan rentang tanggal sudah ditangani trait; filter khusus modul
     * (`movement_type`, `warehouse_id`, `product_id`) tetap di sini.
     *
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator|Collection<int,StockMovement>
     */
    public function list(array $filters = []): LengthAwarePaginator|Collection
    {
        $query = StockMovement::query()->with('warehouse');

        if (! empty($filters['movement_type'])) {
            $types = array_values(array_filter(array_map('trim', explode(',', (string) $filters['movement_type']))));
            if ($types !== []) {
                $query->whereIn('movement_type', $types);
            }
        }

        if (! empty($filters['warehouse_id'])) {
            $warehouseId = (int) $filters['warehouse_id'];
            $query->where(function ($q) use ($warehouseId) {
                $q->where('warehouse_id', $warehouseId)
                    ->orWhereHas('lines', fn ($lq) => $lq->where('warehouse_id', $warehouseId));
            });
        }

        if (! empty($filters['product_id'])) {
            $productId = (int) $filters['product_id'];
            $query->whereHas('lines', fn ($lq) => $lq->where('product_id', $productId));
        }

        return $this->applyListQuery($query, $filters);
    }

    public function find(int $id): StockMovement
    {
        return StockMovement::query()->with('lines.product', 'lines.warehouse', 'journalEntry', 'reversalOf', 'reversedBy')->findOrFail($id);
    }

    /** Mutasi yang diinput pengguna: langsung terposting di perusahaan auto post, selain itu draft. */
    public function create(array $data): StockMovement
    {
        return DB::connection('tenant')->transaction(function () use ($data): StockMovement {
            $movement = $this->createDraft($data);

            return $this->shouldAutoPostOnCreate() ? $this->post($movement) : $movement;
        });
    }

    public function createDraft(array $data): StockMovement
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }

        $this->validation->validateMovementType((string) $data['movement_type']);
        $this->validation->validateLines((array) $data['lines']);

        $movementDate = Carbon::parse((string) $data['movement_date'])->toDateString();
        $movementType = (string) $data['movement_type'];
        $direction = $this->validation->directionForType($movementType);

        $this->validateSourceNotAlreadyMoved($data);

        return DB::connection('tenant')->transaction(function () use ($company, $data, $movementDate, $movementType, $direction) {
            $header = $data;
            $lines = (array) ($header['lines'] ?? []);
            unset($header['lines']);

            $totals = $this->computeTotals($lines);

            $movement = StockMovement::query()->create(array_merge($header, [
                'movement_number' => $this->documentNumberService->generate($company, DocumentType::STOCK_MOVEMENT, $movementDate),
                'movement_date' => $movementDate,
                'movement_type' => $movementType,
                'direction' => $direction,
                'status' => 'draft',
                'total_quantity' => $totals['total_quantity'],
                'total_value' => $totals['total_value'],
                'created_by' => auth()->id(),
            ]));

            $order = 0;
            foreach ($lines as $ln) {
                $product = $this->validation->validateStockMovementLine($ln);

                $qty = $this->qtyService->normalizeQuantity($ln['quantity']);
                $unitCost = (float) ($ln['unit_cost'] ?? 0);
                $totalCost = round($qty * $unitCost, (int) config('inventory.amount_precision', 2));

                $movement->lines()->create(array_merge($ln, [
                    'movement_type' => $movementType,
                    'direction' => $direction,
                    'product_code' => $product->product_code,
                    'quantity' => $qty,
                    'unit_cost' => $unitCost,
                    'total_cost' => $totalCost,
                    'sort_order' => (int) ($ln['sort_order'] ?? $order++),
                ]));
            }

            $movement->refresh()->load('lines');

            $this->auditLogService->logSuccess([
                'event' => 'inventory.stock_movement_draft_created',
                'module' => 'inventory',
                'action' => 'stock_movement.create_draft',
                'message' => 'Stock movement draft created.',
                'record_type' => 'stock_movement',
                'record_id' => $movement->id,
                'record_number' => $movement->movement_number,
                'source_type' => $movement->source_type,
                'source_id' => $movement->source_id,
                'source_number' => $movement->source_number,
                'source_revision' => $movement->source_revision,
            ], tenant: true);

            return $movement;
        });
    }

    public function post(StockMovement $movement): StockMovement
    {
        return DocumentLock::run($movement, function () use ($movement): StockMovement {
            if ($movement->status === 'posted') {
                throw ApiException::make('DOCUMENT_ALREADY_POSTED', 'Document has already been posted.', 422);
            }

            $this->validation->validatePeriodNotLocked((string) $movement->movement_date);

            $movement->loadMissing('lines');
            $this->validation->validateLines($movement->lines->toArray());

            $this->stockBalanceService->lockBalancesFor($movement->lines);

            $totalQty = 0.0;
            $totalValue = 0.0;
            foreach ($movement->lines as $ln) {
                $ln->setRelation('stockMovement', $movement);
                $this->stockBalanceService->applyMovementLine($ln);
                $totalQty += (float) $ln->quantity;
                $totalValue += (float) $ln->total_cost;
            }

            $movement->total_quantity = $totalQty;
            $movement->total_value = round($totalValue, (int) config('inventory.amount_precision', 2));
            $movement->save();

            $journal = $this->journalService->createInventoryJournalForMovement($movement);
            if ($journal) {
                $movement->journal_entry_id = $journal->id;
            }

            $movement->status = 'posted';
            $movement->posted_by = auth()->id();
            $movement->posted_at = now();
            $movement->save();

            $this->auditLogService->logSuccess([
                'event' => 'inventory.stock_movement_posted',
                'module' => 'inventory',
                'action' => 'stock_movement.post',
                'message' => 'Stock movement posted.',
                'record_type' => 'stock_movement',
                'record_id' => $movement->id,
                'record_number' => $movement->movement_number,
            ], tenant: true);

            return $movement->refresh()->load('lines', 'journalEntry');
        });
    }

    public function void(StockMovement $movement, ?string $reason = null): StockMovement
    {
        return DocumentLock::run($movement, function () use ($movement, $reason): StockMovement {
            $reason = trim((string) $reason);
            if ($reason === '') {
                throw ApiException::make('VALIDATION_ERROR', 'Void reason is required.', 422, ['reason' => ['Void reason is required.']]);
            }

            if ($movement->status === 'void') {
                throw ApiException::make('MOVEMENT_ALREADY_VOIDED', 'Stock movement already voided.', 422);
            }

            $this->validation->validatePeriodNotLocked((string) $movement->movement_date);

            if ($movement->status !== 'posted') {
                $movement->status = 'void';
                $movement->voided_by = auth()->id();
                $movement->voided_at = now();
                $movement->void_reason = $reason;
                $movement->save();
                $this->auditLogService->logSuccess([
                    'event' => 'inventory.stock_movement_voided',
                    'module' => 'inventory',
                    'action' => 'stock_movement.void',
                    'message' => 'Stock movement voided.',
                    'record_type' => 'stock_movement',
                    'record_id' => $movement->id,
                    'record_number' => $movement->movement_number,
                    'metadata' => ['reason' => $reason],
                ], tenant: true);

                return $movement->refresh();
            }

            if ($movement->journal_entry_id) {
                JournalEntry::query()
                    ->whereKey((int) $movement->journal_entry_id)
                    ->update([
                        'status' => 'void',
                        'voided_by' => auth()->id(),
                        'voided_at' => now(),
                        'void_reason' => $reason,
                    ]);
            }

            $reversal = $this->createReversal($movement, $reason);
            // Jurnal asli sudah void (tidak dihitung laporan), jadi jurnal pembaliknya harus void juga.
            // Kalau tetap posted, pembatalan terhitung dua kali di buku besar.
            if ($movement->journal_entry_id && $reversal->journal_entry_id) {
                JournalEntry::query()
                    ->whereKey((int) $reversal->journal_entry_id)
                    ->update([
                        'status' => 'void',
                        'voided_by' => auth()->id(),
                        'voided_at' => now(),
                        'void_reason' => $reason,
                    ]);
            }
            $movement->status = 'void';
            $movement->voided_by = auth()->id();
            $movement->voided_at = now();
            $movement->void_reason = $reason;
            $movement->reversed_by_id = $reversal->id;
            $movement->save();

            $this->auditLogService->logSuccess([
                'event' => 'inventory.stock_movement_voided',
                'module' => 'inventory',
                'action' => 'stock_movement.void',
                'message' => 'Stock movement voided.',
                'record_type' => 'stock_movement',
                'record_id' => $movement->id,
                'record_number' => $movement->movement_number,
                'metadata' => ['reason' => $reason, 'reversal_id' => $reversal->id],
            ], tenant: true);

            return $movement->refresh()->load('reversedBy');
        });
    }

    /**
     * Edit mutasi stok MANUAL menurut mode lock/open. Mutasi yang dibuat
     * otomatis oleh dokumen lain hanya bisa diubah lewat dokumennya.
     *
     * Draft diedit di tempat. Mutasi manual yang sudah posted (mode open)
     * di-void (stoknya dibalik lewat mutasi pembalik) lalu diganti mutasi baru
     * yang langsung diposting -- nomornya BARU, karena nomor lama tetap melekat
     * pada jejak void-nya.
     */
    public function update(StockMovement $movement, array $data): StockMovement
    {
        return DocumentLock::run($movement, function () use ($movement, $data): StockMovement {
            return $this->withDocumentHistory($movement, fn (): StockMovement => $this->applyUpdate($movement, $data));
        });
    }

    private function applyUpdate(StockMovement $movement, array $data): StockMovement
    {
        $this->changePolicy()->assertDocumentChange(
            TransactionPolicyService::CHANGE_EDIT,
            TransactionModule::INVENTORY,
            (string) $movement->status,
            $this->dependents($movement),
            $movement->movement_date?->toDateString(),
        );

        $data = array_merge($data, ['source_type' => null, 'source_id' => null]);

        if ($movement->status === 'draft') {
            return DB::connection('tenant')->transaction(function () use ($movement, $data) {
                $movement->lines()->delete();
                $movement->forceDelete();

                return $this->createDraft($data);
            });
        }

        return DB::connection('tenant')->transaction(function () use ($movement, $data) {
            $voided = $this->void($movement, 'Diedit setelah posting');
            $this->markVoidedDocumentDeleted($voided, 'Diganti oleh mutasi hasil edit');

            return $this->post($this->createDraft($data));
        });
    }

    /**
     * Hapus mutasi stok manual. Draft dihapus permanen; yang sudah posted
     * di-void (stoknya dibalik) lalu ditandai terhapus.
     */
    public function delete(StockMovement $movement, ?string $reason = null): void
    {
        DocumentLock::run($movement, function () use ($movement, $reason): void {
            $this->changePolicy()->assertDocumentChange(
                TransactionPolicyService::CHANGE_DELETE,
                TransactionModule::INVENTORY,
                (string) $movement->status,
                $this->dependents($movement),
                $movement->movement_date?->toDateString(),
            );

            $reason = trim((string) $reason);

            if ($movement->status === 'draft') {
                $movement->lines()->delete();
                $movement->forceDelete();

                return;
            }

            $voided = $this->void($movement, $this->deleteVoidReason($reason));
            $this->markVoidedDocumentDeleted($voided, $reason);
        });
    }

    /**
     * Mutasi yang dibuat otomatis oleh dokumen lain (faktur, penerimaan barang,
     * penyesuaian, pembalik, dst.) dianggap tertaut ke dokumen sumbernya.
     *
     * @return list<string>
     */
    public function dependents(StockMovement $movement): array
    {
        if ($movement->source_type === null || $movement->source_type === '' || $movement->source_type === 'manual') {
            return [];
        }

        return ['dibuat otomatis dari '.str_replace('_', ' ', (string) $movement->source_type).' '.($movement->source_number ?? '#'.$movement->source_id).' -- ubah lewat dokumen sumbernya'];
    }

    public function createAndPost(array $data): StockMovement
    {
        $draft = $this->createDraft($data);

        return $this->post($draft);
    }

    public function createReversal(StockMovement $movement, ?string $reason = null): StockMovement
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            throw ApiException::make('COMPANY_NOT_FOUND', 'Company context not resolved.', 422);
        }

        $movement->loadMissing('lines');
        $movementType = $this->reversalMovementTypeFor((string) $movement->movement_type);
        $direction = (string) $movement->direction;
        $reversalDirection = $direction === 'in' ? 'out' : 'in';

        $linesPayload = [];
        foreach ($movement->lines as $ln) {
            $linesPayload[] = [
                'product_id' => (int) $ln->product_id,
                'inventory_account_id' => $ln->inventory_account_id,
                'warehouse_id' => (int) $ln->warehouse_id,
                'unit_id' => $ln->unit_id,
                'quantity' => (float) $ln->quantity,
                'unit_cost' => (float) $ln->unit_cost,
                'department_id' => $ln->department_id,
                'project_id' => $ln->project_id,
                'source_line_type' => 'reversal_of_stock_movement_line',
                'source_line_id' => (int) $ln->id,
                'sort_order' => (int) ($ln->sort_order ?? 0),
            ];
        }

        $reversal = StockMovement::query()->create([
            'movement_number' => $this->documentNumberService->generate($company, DocumentType::STOCK_MOVEMENT, (string) $movement->movement_date),
            'movement_date' => $movement->movement_date,
            'movement_type' => $movementType,
            'direction' => $reversalDirection,
            'status' => 'draft',
            'source_type' => 'reversal',
            'source_id' => $movement->id,
            'source_number' => $movement->movement_number,
            'source_revision' => $movement->revision_no,
            'description' => 'Reversal of '.$movement->movement_number,
            'notes' => $reason,
            'total_quantity' => (float) $movement->total_quantity,
            'total_value' => (float) $movement->total_value,
            'reversal_of_id' => $movement->id,
            'created_by' => auth()->id(),
            'metadata' => ['is_reversal' => true],
        ]);

        $order = 0;
        foreach ($linesPayload as $ln) {
            $product = Product::query()->findOrFail((int) $ln['product_id']);
            $qty = $this->qtyService->normalizeQuantity($ln['quantity']);
            $unitCost = (float) ($ln['unit_cost'] ?? 0);
            $totalCost = round($qty * $unitCost, (int) config('inventory.amount_precision', 2));
            $reversal->lines()->create(array_merge($ln, [
                'movement_type' => $movementType,
                'direction' => $reversalDirection,
                'product_code' => $product->product_code,
                'quantity' => $qty,
                'unit_cost' => $unitCost,
                'total_cost' => $totalCost,
                'sort_order' => (int) ($ln['sort_order'] ?? $order++),
            ]));
        }

        return $this->post($reversal);
    }

    private function reversalMovementTypeFor(string $movementType): string
    {
        return match ($movementType) {
            'adjustment_in' => 'adjustment_out',
            'adjustment_out' => 'adjustment_in',
            'opname_in', 'opname_out' => $movementType,
            'purchase_in' => 'purchase_return_out',
            'sales_out' => 'sales_return_in',
            'opening_stock' => 'adjustment_out',
            default => $movementType,
        };
    }

    public function assertSourceNotAlreadyMoved(string $sourceType, int $sourceId, ?int $sourceLineId = null, ?string $movementType = null): void
    {
        $q = StockMovement::query()
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->whereIn('status', ['draft', 'posted']);

        if ($movementType !== null) {
            $q->where('movement_type', $movementType);
        }

        if ($q->exists()) {
            throw ApiException::make('DUPLICATE_SOURCE_MOVEMENT', 'Source already has stock movement.', 422);
        }
    }

    private function validateSourceNotAlreadyMoved(array $data): void
    {
        $sourceType = $data['source_type'] ?? null;
        $sourceId = $data['source_id'] ?? null;
        if ($sourceType && $sourceId) {
            $this->assertSourceNotAlreadyMoved(
                (string) $sourceType,
                (int) $sourceId,
                null,
                isset($data['movement_type']) ? (string) $data['movement_type'] : null,
            );
        }
    }

    private function computeTotals(array $lines): array
    {
        $qty = 0.0;
        $value = 0.0;
        foreach ($lines as $ln) {
            $q = $this->qtyService->normalizeQuantity($ln['quantity'] ?? 0);
            $qty += $q;
            $unitCost = (float) ($ln['unit_cost'] ?? 0);
            $value += round($q * $unitCost, (int) config('inventory.amount_precision', 2));
        }

        return [
            'total_quantity' => $qty,
            'total_value' => $value,
        ];
    }
}
