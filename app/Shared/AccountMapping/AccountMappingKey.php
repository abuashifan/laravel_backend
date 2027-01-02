<?php

namespace App\Shared\AccountMapping;

class AccountMappingKey
{
    // Sales
    public const SALES_ACCOUNTS_RECEIVABLE = 'sales.accounts_receivable';

    public const SALES_REVENUE = 'sales.revenue';

    public const SALES_DISCOUNT = 'sales.discount';

    public const SALES_RETURN = 'sales.return';

    public const SALES_SHIPPING_REVENUE = 'sales.shipping_revenue';

    public const SALES_TAX_OUTPUT = 'sales.tax_output';

    public const SALES_CUSTOMER_DEPOSIT = 'sales.customer_deposit';

    public const SALES_DEFAULT_CASH_BANK = 'sales.default_cash_bank';

    // Purchase
    public const PURCHASE_ACCOUNTS_PAYABLE = 'purchase.accounts_payable';

    public const PURCHASE_DEFAULT_PURCHASE = 'purchase.default_purchase';

    public const PURCHASE_EXPENSE = 'purchase.expense';

    public const PURCHASE_INVENTORY_INTERIM = 'purchase.inventory_interim';

    public const PURCHASE_TAX_INPUT = 'purchase.tax_input';

    public const PURCHASE_DISCOUNT = 'purchase.discount';

    public const PURCHASE_RETURN = 'purchase.return';

    public const PURCHASE_VENDOR_DEPOSIT = 'purchase.vendor_deposit';

    public const PURCHASE_DEFAULT_CASH_BANK = 'purchase.default_cash_bank';

    // Inventory
    public const INVENTORY_ASSET = 'inventory.asset';

    public const INVENTORY_COGS = 'inventory.cogs';

    public const INVENTORY_ADJUSTMENT_GAIN = 'inventory.adjustment_gain';

    public const INVENTORY_ADJUSTMENT_LOSS = 'inventory.adjustment_loss';

    public const INVENTORY_WRITE_OFF = 'inventory.write_off';

    // Fixed Assets
    public const FIXED_ASSETS_CLEARING = 'fixed_assets.clearing';

    public const FIXED_ASSETS_COST = 'fixed_assets.cost';

    public const FIXED_ASSETS_ACCUMULATED_AMORTIZATION = 'fixed_assets.accumulated_amortization';

    public const FIXED_ASSETS_AMORTIZATION_EXPENSE = 'fixed_assets.amortization_expense';

    public const FIXED_ASSETS_DISPOSAL_GAIN = 'fixed_assets.disposal_gain';

    public const FIXED_ASSETS_DISPOSAL_LOSS = 'fixed_assets.disposal_loss';

    // Fixed Assets -- per kelas aset. Optional: dipakai sebagai acuan akun
    // kategori aset tetap. Untuk penyusutan tidak ada lagi key generik --
    // kelas Peralatan yang jadi fallback posting (lihat FixedAssetService).
    public const FIXED_ASSETS_VEHICLE_COST = 'fixed_assets.vehicle_cost';

    public const FIXED_ASSETS_VEHICLE_ACCUMULATED_DEPRECIATION = 'fixed_assets.vehicle_accumulated_depreciation';

    public const FIXED_ASSETS_VEHICLE_DEPRECIATION_EXPENSE = 'fixed_assets.vehicle_depreciation_expense';

    public const FIXED_ASSETS_BUILDING_COST = 'fixed_assets.building_cost';

    public const FIXED_ASSETS_BUILDING_ACCUMULATED_DEPRECIATION = 'fixed_assets.building_accumulated_depreciation';

    public const FIXED_ASSETS_BUILDING_DEPRECIATION_EXPENSE = 'fixed_assets.building_depreciation_expense';

    public const FIXED_ASSETS_EQUIPMENT_COST = 'fixed_assets.equipment_cost';

    public const FIXED_ASSETS_EQUIPMENT_ACCUMULATED_DEPRECIATION = 'fixed_assets.equipment_accumulated_depreciation';

    public const FIXED_ASSETS_EQUIPMENT_DEPRECIATION_EXPENSE = 'fixed_assets.equipment_depreciation_expense';

    public const FIXED_ASSETS_SOFTWARE_COST = 'fixed_assets.software_cost';

    public const FIXED_ASSETS_SOFTWARE_ACCUMULATED_AMORTIZATION = 'fixed_assets.software_accumulated_amortization';

    public const FIXED_ASSETS_SOFTWARE_AMORTIZATION_EXPENSE = 'fixed_assets.software_amortization_expense';

    // Cash/Bank
    public const CASH_BANK_DEFAULT_CASH = 'cash_bank.default_cash';

    public const CASH_BANK_DEFAULT_BANK = 'cash_bank.default_bank';

    public const CASH_BANK_ADMIN_FEE = 'cash_bank.bank_admin_fee';

    public const CASH_BANK_INTEREST_INCOME = 'cash_bank.bank_interest_income';

    // Opening/Closing
    public const OPENING_BALANCE_EQUITY = 'opening_balance.equity';

    public const OPENING_BALANCE_CLEARING = 'opening_balance.clearing';

    public const CLOSING_RETAINED_EARNINGS = 'closing.retained_earnings';

    public const CLOSING_CURRENT_YEAR_EARNINGS = 'closing.current_year_earnings';

    // Journal
    public const JOURNAL_SUSPENSE = 'journal.suspense';

    // Tax (add-on)
    public const TAX_PPH21_PAYABLE = 'tax.pph21_payable';

    public const TAX_PPH23_PAYABLE = 'tax.pph23_payable';

    public const TAX_PPH42_PAYABLE = 'tax.pph42_payable';

    public const TAX_PPH_FINAL_PAYABLE = 'tax.pph_final_payable';

    public const TAX_PPH29_PAYABLE = 'tax.pph29_payable';

    public const TAX_PPH23_PREPAID = 'tax.pph23_prepaid';

    public const TAX_PPH25_PREPAID = 'tax.pph25_prepaid';

    public const TAX_PPH_FINAL_EXPENSE = 'tax.pph_final_expense';

    public const TAX_CORPORATE_TAX_EXPENSE = 'tax.corporate_tax_expense';

    public const TAX_PAYROLL_EXPENSE = 'tax.payroll_expense';

    public const TAX_PAYROLL_DEDUCTIONS_PAYABLE = 'tax.payroll_deductions_payable';

    public static function all(): array
    {
        return array_keys((array) config('account_mappings.required_mappings', []));
    }

    public static function exists(string $key): bool
    {
        return array_key_exists($key, (array) config('account_mappings.required_mappings', []));
    }

    public static function moduleFor(string $key): ?string
    {
        $all = (array) config('account_mappings.required_mappings', []);
        $module = $all[$key]['module'] ?? null;

        return is_string($module) ? $module : null;
    }

    public static function requiredKeys(): array
    {
        $required = [];
        foreach ((array) config('account_mappings.required_mappings', []) as $key => $cfg) {
            if ((bool) ($cfg['required'] ?? false)) {
                $required[] = (string) $key;
            }
        }

        return $required;
    }

    public static function optionalKeys(): array
    {
        $optional = [];
        foreach ((array) config('account_mappings.required_mappings', []) as $key => $cfg) {
            if (! (bool) ($cfg['required'] ?? false)) {
                $optional[] = (string) $key;
            }
        }

        return $optional;
    }

    public static function keysForModule(string $module): array
    {
        $keys = [];
        foreach ((array) config('account_mappings.required_mappings', []) as $key => $cfg) {
            if (($cfg['module'] ?? null) === $module) {
                $keys[] = (string) $key;
            }
        }

        return $keys;
    }
}
