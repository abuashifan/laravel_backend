<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\StockMovementLine;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\Product;
use App\Modules\Purchase\Services\PurchaseAccountResolverService;
use App\Shared\AccountMapping\AccountMappingKey;
use App\Shared\Exceptions\ApiException;
use App\Shared\Validation\BusinessReferenceValidator;

class InventoryAccountMappingService
{
    public function __construct(private readonly BusinessReferenceValidator $referenceValidator) {}

    public function getInventoryAccount(): int
    {
        return $this->resolveRequiredAccount(AccountMappingKey::INVENTORY_ASSET);
    }

    public function getInventoryInterimAccount(): ?int
    {
        return $this->resolveOptionalAccount(AccountMappingKey::PURCHASE_INVENTORY_INTERIM);
    }

    public function getCogsAccount(): int
    {
        return $this->resolveRequiredAccount(AccountMappingKey::INVENTORY_COGS);
    }

    public function getStockAdjustmentGainAccount(): ?int
    {
        return $this->resolveOptionalAccount(AccountMappingKey::INVENTORY_ADJUSTMENT_GAIN);
    }

    public function getStockAdjustmentLossAccount(): ?int
    {
        return $this->resolveOptionalAccount(AccountMappingKey::INVENTORY_ADJUSTMENT_LOSS);
    }

    public function getPurchaseReturnAccount(): ?int
    {
        // Reuse purchase return mapping.
        return $this->resolveOptionalAccount(AccountMappingKey::PURCHASE_RETURN);
    }

    public function getSalesReturnAccount(): ?int
    {
        // Reuse sales return mapping.
        return $this->resolveOptionalAccount(AccountMappingKey::SALES_RETURN);
    }

    public function getOpeningStockEquityAccount(): ?int
    {
        // Reuse opening balance equity mapping.
        return $this->resolveOptionalAccount(AccountMappingKey::OPENING_BALANCE_EQUITY);
    }

    public function tryCogsAccountIdForLine(array|StockMovementLine $line): ?int
    {
        $snapshotAccountId = $line instanceof StockMovementLine
            ? $line->cogs_account_id
            : ($line['cogs_account_id'] ?? null);

        if ($snapshotAccountId && $this->activeAccountExists((int) $snapshotAccountId, ['expense'])) {
            return (int) $snapshotAccountId;
        }

        $productId = $line instanceof StockMovementLine
            ? $line->product_id
            : ($line['product_id'] ?? null);
        $product = $productId ? Product::query()->find((int) $productId) : null;

        if ($product?->cogs_account_id && $this->activeAccountExists((int) $product->cogs_account_id, ['expense'])) {
            return (int) $product->cogs_account_id;
        }

        return $this->resolveOptionalAccount(AccountMappingKey::INVENTORY_COGS);
    }

    public function tryInventoryAccountIdForLine(array|StockMovementLine $line): ?int
    {
        $snapshotAccountId = $line instanceof StockMovementLine
            ? $line->inventory_account_id
            : ($line['inventory_account_id'] ?? null);

        if ($snapshotAccountId && $this->activeAccountExists((int) $snapshotAccountId, ['asset'])) {
            return (int) $snapshotAccountId;
        }

        $productId = $line instanceof StockMovementLine
            ? $line->product_id
            : ($line['product_id'] ?? null);
        $product = $productId ? Product::query()->find((int) $productId) : null;

        if ($product?->inventory_account_id && $this->activeAccountExists((int) $product->inventory_account_id, ['asset'])) {
            return (int) $product->inventory_account_id;
        }

        return $this->resolveOptionalAccount(AccountMappingKey::INVENTORY_ASSET);
    }

    private function activeAccountExists(int $accountId, array $accountTypes): bool
    {
        return ChartOfAccount::query()
            ->whereKey($accountId)
            ->whereIn('account_type', $accountTypes)
            ->where('is_active', true)
            ->whereDoesntHave('children')
            ->exists();
    }

    public function resolveRequiredAccount(string $key): int
    {
        $mapping = AccountMapping::query()->where('mapping_key', $key)->where('is_active', true)->first();
        if (! $mapping?->account_id) {
            throw ApiException::make('ACCOUNT_MAPPING_MISSING', $this->missingMappingMessage($key), 422, [
                'account_mapping' => [$this->missingMappingMessage($key)],
            ]);
        }

        $this->referenceValidator->account((int) $mapping->account_id, $this->accountTypesForKey($key));

        return (int) $mapping->account_id;
    }

    public function resolveOptionalAccount(string $key): ?int
    {
        $mapping = AccountMapping::query()->where('mapping_key', $key)->where('is_active', true)->first();
        if (! $mapping?->account_id) {
            return null;
        }

        $this->referenceValidator->account((int) $mapping->account_id, $this->accountTypesForKey($key));

        return (int) $mapping->account_id;
    }

    public function missingMappingMessage(string $key): string
    {
        if ($key === AccountMappingKey::PURCHASE_INVENTORY_INTERIM) {
            return PurchaseAccountResolverService::INVENTORY_INTERIM_MAPPING_MESSAGE;
        }

        $label = match ($key) {
            AccountMappingKey::INVENTORY_ASSET => 'Inventory Asset',
            AccountMappingKey::INVENTORY_COGS => 'Inventory COGS',
            AccountMappingKey::PURCHASE_INVENTORY_INTERIM => 'Purchase Inventory Interim',
            AccountMappingKey::INVENTORY_ADJUSTMENT_GAIN => 'Stock Adjustment Gain',
            AccountMappingKey::INVENTORY_ADJUSTMENT_LOSS => 'Stock Adjustment Loss',
            AccountMappingKey::PURCHASE_RETURN => 'Purchase Return',
            AccountMappingKey::SALES_RETURN => 'Sales Return',
            AccountMappingKey::OPENING_BALANCE_EQUITY => 'Opening Balance Equity',
            default => str($key)->replace(['.', '_'], ' ')->headline()->toString(),
        };

        return $label.' account mapping is not configured. Set it in Account Mappings before posting inventory transactions.';
    }

    private function accountTypesForKey(string $key): ?array
    {
        return match ($key) {
            AccountMappingKey::INVENTORY_ASSET => ['asset'],
            AccountMappingKey::INVENTORY_COGS => ['expense'],
            AccountMappingKey::INVENTORY_ADJUSTMENT_GAIN => ['revenue', 'expense', 'equity'],
            AccountMappingKey::INVENTORY_ADJUSTMENT_LOSS => ['expense'],
            AccountMappingKey::OPENING_BALANCE_EQUITY => ['equity'],
            AccountMappingKey::PURCHASE_INVENTORY_INTERIM => ['liability'],
            default => null,
        };
    }
}
