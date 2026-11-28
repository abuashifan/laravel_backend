<?php

namespace App\Modules\Sales\Services\Concerns;

use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Models\Warehouse;
use App\Modules\Settings\Services\CompanySettingService;
use App\Shared\Audit\AuditLogService;
use App\Shared\Validation\BusinessReferenceValidator;
use Illuminate\Database\Eloquent\Model;

trait HandlesSalesDocuments
{
    private function ensureCustomerExists(int $customerId): void
    {
        app(BusinessReferenceValidator::class)->customer($customerId);
    }

    /**
     * @param  array<int,array<string,mixed>>  $lines
     * @return array<int,array<string,mixed>>
     */
    private function normalizeLines(array $lines, ?callable $sourceMap = null): array
    {
        return array_values(array_map(function (array $line, int $index) use ($sourceMap): array {
            $product = null;
            if (! empty($line['product_id'])) {
                $product = Product::query()->find((int) $line['product_id']);
            }

            $normalized = array_merge([
                'product_id' => $line['product_id'] ?? null,
                'product_code' => $line['product_code'] ?? $product?->product_code,
                'description' => $line['description'] ?? $product?->product_name,
                'quantity' => (float) ($line['quantity'] ?? 0),
                'unit_id' => $line['unit_id'] ?? $product?->unit_id,
                'unit_price' => (float) ($line['unit_price'] ?? 0),
                'discount_type' => $line['discount_type'] ?? null,
                'discount_value' => $line['discount_value'] ?? null,
                'tax_id' => $line['tax_id'] ?? null,
                'tax_rate' => $line['tax_rate'] ?? null,
                'warehouse_id' => $line['warehouse_id'] ?? ($product?->is_stock_item ? Warehouse::query()->where('is_default', true)->where('is_active', true)->value('id') : null),
                'department_id' => $line['department_id'] ?? null,
                'project_id' => $line['project_id'] ?? null,
                'source_line_type' => $line['source_line_type'] ?? null,
                'source_line_id' => $line['source_line_id'] ?? null,
                'sort_order' => $line['sort_order'] ?? $index,
                'metadata' => $line['metadata'] ?? null,
            ], $sourceMap ? $sourceMap($line, $index) : []);

            app(BusinessReferenceValidator::class)->transactionalLine($normalized);

            return $normalized;
        }, $lines, array_keys($lines)));
    }

    private function validateStockWarehousesForSalesLines(array $lines): void
    {
        foreach ($lines as $line) {
            app(BusinessReferenceValidator::class)->requireWarehouseForStockLine($line);
        }
    }

    private function guardedForHeader(array $data, array $excluded = []): array
    {
        $excluded = array_merge($excluded, ['lines', 'down_payment']);

        return array_filter(
            $data,
            fn (string $key): bool => ! in_array($key, $excluded, true),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Mode "Sederhana — Auto Post" tanpa approval: dokumen pra-transaksi tidak perlu melewati
     * draft dan approve manual. Aturannya sama dengan auto post dokumen yang diposting.
     */
    private function shouldSkipDraftApprovalOnCreate(): bool
    {
        return $this->shouldAutoPostOnCreateAccountingWorkflow();
    }

    private function shouldAutoPostOnCreateAccountingWorkflow(): bool
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            return false;
        }

        $workflow = app(CompanySettingService::class)->getOrCreateAccountingSetting($company);

        return ! (bool) $workflow->approval_enabled
            && $workflow->transaction_workflow_mode === 'simple_auto_post'
            && (bool) $workflow->auto_post_transactions;
    }

    private function auditSales(?AuditLogService $auditLogService, string $event, string $module, Model $record, string $numberField, array $meta = []): void
    {
        if (! $auditLogService) {
            return;
        }

        $auditLogService->logSuccess([
            'event' => $event,
            'module' => $module,
            'record_type' => $record->getTable(),
            'record_id' => (string) $record->getKey(),
            'record_number' => (string) $record->getAttribute($numberField),
            'user_id' => auth()->id(),
            'source_type' => $record->getAttribute('source_type'),
            'source_id' => $record->getAttribute('source_id'),
            'source_number' => $record->getAttribute('source_number'),
            'source_revision' => $record->getAttribute('source_revision'),
            'metadata' => $meta,
        ], tenant: true);
    }
}
