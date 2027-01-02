<?php

namespace Tests\Feature;

use App\Modules\Accounting\Services\FiscalYearService;
use App\Modules\MasterData\Models\AccountMapping;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\Contact;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Models\Unit;
use App\Modules\MasterData\Models\Warehouse;
use App\Modules\Purchase\Models\VendorBill;
use App\Modules\Purchase\Services\VendorBillService;
use App\Shared\AccountMapping\AccountMappingKey;
use App\Shared\Exceptions\ApiException;
use App\Shared\Models\AccountingPeriod;
use App\Shared\Models\CompanyAccountingSetting;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TenantTestCase;

class DocumentLifecycleMatrixTest extends TenantTestCase
{
    private Contact $customer;

    private Contact $vendor;

    private Unit $unit;

    private Warehouse $warehouse;

    private Product $product;

    protected function tenantRole(): string
    {
        return 'owner';
    }

    protected function accountingSettingOverrides(): array
    {
        return [
            'transaction_workflow_mode' => 'draft_then_post',
            'auto_post_transactions' => false,
            'approval_enabled' => false,
            'allow_future_transactions' => true,
            'max_future_days' => null,
            'allow_backdated_transactions' => true,
            'max_backdate_days' => null,
            'block_outside_current_fiscal_year' => false,
            'date_warning_enabled' => false,
            'require_void_reason' => true,
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = Contact::query()->create([
            'name' => 'Lifecycle Customer',
            'contact_type' => 'customer',
            'is_customer' => true,
            'is_active' => true,
        ]);
        $this->vendor = Contact::query()->create([
            'name' => 'Lifecycle Vendor',
            'contact_type' => 'supplier',
            'is_supplier' => true,
            'is_active' => true,
        ]);
        $this->unit = Unit::query()->create(['code' => 'PCS', 'name' => 'Pieces', 'precision' => 0, 'is_active' => true]);
        $this->warehouse = Warehouse::query()->create(['code' => 'WH1', 'name' => 'Main', 'is_default' => true, 'is_active' => true]);
        $this->product = Product::query()->create([
            'product_code' => 'LC-SKU',
            'product_name' => 'Lifecycle Stock',
            'product_type' => 'goods',
            'unit_id' => $this->unit->id,
            'is_stock_item' => true,
            'is_active' => true,
        ]);

        $this->seedMappings();
    }

    #[DataProvider('documentProvider')]
    public function test_edit_guard(string $document): void
    {
        $draft = $this->createDocument($document);

        $this->updateDocument($document, $draft['id'])
            ->assertStatus(200);

        $posted = $this->createDocument($document);
        $this->postDocument($document, $posted['id'])->assertStatus(200);

        $this->updateDocument($document, $posted['id'])
            ->assertStatus(422);
    }

    #[DataProvider('documentProvider')]
    public function test_post_guard(string $document): void
    {
        $draft = $this->createDocument($document);

        $this->postDocument($document, $draft['id'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', $this->postedStatus($document));

        $this->postDocument($document, $draft['id'])
            ->assertStatus(422);
    }

    #[DataProvider('documentProvider')]
    public function test_void_guard(string $document): void
    {
        $posted = $this->createDocument($document);
        $this->postDocument($document, $posted['id'])->assertStatus(200);

        if ($document === 'vendor_bill') {
            $this->assertVendorBillVoidWithoutReasonGuard((int) $posted['id']);
        } else {
            $this->assertGuardFailure($this->voidDocument($document, $posted['id'], null));
        }

        $this->voidDocument($document, $posted['id'], 'Lifecycle correction')
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'void');

        if ($document === 'vendor_bill') {
            $this->assertVendorBillDoubleVoidGuard((int) $posted['id']);
        } else {
            $this->assertGuardFailure($this->voidDocument($document, $posted['id'], 'Again'));
        }

        $draft = $this->createDocument($document);
        $this->voidDocument($document, $draft['id'], 'Draft void behavior')
            ->assertStatus($this->draftVoidStatus($document));
    }

    #[DataProvider('documentProvider')]
    public function test_period_lock_guard(string $document): void
    {
        $this->setPeriodStatus(2026, 5, 'closed');
        $draft = $this->createDocument($document);

        $this->postDocument($document, $draft['id'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'TRANSACTION_PERIOD_LOCKED');

        $this->setPeriodStatus(2026, 5, 'open');
        $posted = $this->createDocument($document);
        $this->postDocument($document, $posted['id'])->assertStatus(200);

        $this->setPeriodStatus(2026, 5, 'closed');
        $this->voidDocument($document, $posted['id'], 'Locked period void')
            ->assertStatus(422)
            ->assertJsonPath('code', 'TRANSACTION_PERIOD_LOCKED');
    }

    /** Tanggal terkunci: Approve menolak lebih dulu, dan dokumen tanpa jurnal tetap bisa diperbaiki. */
    #[DataProvider('approvableDocumentProvider')]
    public function test_unposted_document_is_never_stuck_on_its_date(string $document): void
    {
        $this->workflow(['transaction_edit_mode' => 'lock']);

        $draft = $this->createDocument($document);
        $this->setPeriodStatus(2026, 5, 'closed');
        $this->approveDocument($document, $draft['id'])->assertStatus(422)->assertJsonPath('code', 'TRANSACTION_PERIOD_LOCKED');
        $this->setPeriodStatus(2026, 5, 'open');

        $edited = $this->createDocument($document);
        $deleted = $this->createDocument($document);
        $voided = $this->createDocument($document);
        $posted = $this->createDocument($document);
        foreach ([$edited, $deleted, $voided, $posted] as $row) {
            $this->approveDocument($document, $row['id'])->assertOk()->assertJsonPath('data.status', 'approved');
        }
        $this->postDocument($document, $posted['id'])->assertOk();
        $this->setPeriodStatus(2026, 5, 'closed');

        $this->updateDocument($document, $edited['id'], [$this->dateField($document) => '2026-06-02', 'due_date' => '2026-06-30'])
            ->assertOk()->assertJsonPath('data.status', 'draft');
        $this->deleteDocument($document, $deleted['id'])->assertOk();
        $this->voidDocument($document, $voided['id'], 'Salah tanggal')->assertOk()->assertJsonPath('data.status', 'void');

        // Yang sudah diposting tetap terkunci.
        $this->updateDocument($document, $posted['id'])->assertStatus(422)->assertJsonPath('code', 'TRANSACTION_PERIOD_LOCKED');
        $this->deleteDocument($document, $posted['id'])->assertStatus(422)->assertJsonPath('code', 'TRANSACTION_PERIOD_LOCKED');
        $this->voidDocument($document, $posted['id'], 'Salah tanggal')->assertStatus(422)->assertJsonPath('code', 'TRANSACTION_PERIOD_LOCKED');
    }

    #[DataProvider('approvableDocumentProvider')]
    public function test_approval_is_only_needed_when_company_requires_it(string $document): void
    {
        $direct = $this->createDocument($document);
        $this->postDocument($document, $direct['id'])->assertOk()->assertJsonPath('data.status', 'posted');

        $this->workflow(['transaction_workflow_mode' => 'draft_approve_post', 'approval_enabled' => true, 'transaction_edit_mode' => 'open']);
        $row = $this->createDocument($document);
        $this->postDocument($document, $row['id'])->assertStatus(422);
        $this->approveDocument($document, $row['id'])->assertOk();
        $this->postDocument($document, $row['id'])->assertOk()->assertJsonPath('data.status', 'posted');

        // Edit setelah posting langsung terposting lagi tanpa persetujuan kedua.
        $this->updateDocument($document, $row['id'])->assertOk()->assertJsonPath('data.status', 'posted');
    }

    public function test_posted_journal_cannot_be_moved_into_a_locked_period(): void
    {
        $this->workflow(['transaction_edit_mode' => 'open']);
        $row = $this->createDocument('journal');
        $this->postDocument('journal', $row['id'])->assertOk();
        $this->setPeriodStatus(2026, 4, 'closed');

        $this->updateDocument('journal', $row['id'], ['journal_date' => '2026-04-10'])
            ->assertStatus(422)->assertJsonPath('code', 'TRANSACTION_PERIOD_LOCKED');
    }

    public function test_date_check_tells_the_form_what_posting_will_say(): void
    {
        $this->setPeriodStatus(2026, 5, 'closed');

        $this->getJson('/api/settings/company/date-check?date=2026-05-20', $this->headers)
            ->assertOk()->assertJsonPath('data.status', 'denied')->assertJsonPath('data.code', 'TRANSACTION_PERIOD_LOCKED');
        $this->getJson('/api/settings/company/date-check?date=2026-06-02', $this->headers)
            ->assertOk()->assertJsonPath('data.status', 'allowed')->assertJsonPath('data.code', null);
        $this->getJson('/api/settings/company/date-check?date=besok', $this->headers)->assertStatus(422);
    }

    public static function approvableDocumentProvider(): array
    {
        return [
            'sales invoice' => ['sales_invoice'],
            'sales return' => ['sales_return'],
            'vendor bill' => ['vendor_bill'],
            'purchase return' => ['purchase_return'],
            'stock adjustment' => ['stock_adjustment'],
            'journal' => ['journal'],
        ];
    }

    public static function documentProvider(): array
    {
        return [
            'sales invoice' => ['sales_invoice'],
            'vendor bill' => ['vendor_bill'],
            'stock adjustment' => ['stock_adjustment'],
            'goods receipt' => ['goods_receipt'],
        ];
    }

    private function createDocument(string $document): array
    {
        return match ($document) {
            'sales_invoice' => $this->postJson('/api/sales/invoices', $this->salesInvoicePayload(), $this->headers)->assertStatus(201)->json('data'),
            'vendor_bill' => $this->postJson('/api/purchase/bills', $this->vendorBillPayload(), $this->headers)->assertStatus(201)->json('data'),
            'stock_adjustment' => $this->postJson('/api/inventory/stock-adjustments', $this->stockAdjustmentPayload(), $this->headers)->assertStatus(201)->json('data'),
            'goods_receipt' => $this->postJson('/api/purchase/goods-receipts', $this->goodsReceiptPayload(), $this->headers)->assertStatus(201)->json('data'),
            'sales_return' => $this->postJson('/api/sales/returns', $this->returnPayload('sales_invoice', 'customer_id'), $this->headers)->assertStatus(201)->json('data'),
            'purchase_return' => $this->postJson('/api/purchase/returns', $this->returnPayload('vendor_bill', 'vendor_id'), $this->headers)->assertStatus(201)->json('data'),
            'journal' => $this->postJson('/api/journals', $this->journalPayload(), $this->headers)->assertStatus(201)->json('data'),
            default => throw new \InvalidArgumentException($document),
        };
    }

    private function updateDocument(string $document, int $id, array $overrides = []): TestResponse
    {
        return match ($document) {
            'sales_invoice' => $this->patchJson('/api/sales/invoices/'.$id, $this->salesInvoicePayload(['notes' => 'Updated', ...$overrides]), $this->headers),
            'vendor_bill' => $this->patchJson('/api/purchase/bills/'.$id, $this->vendorBillPayload(['notes' => 'Updated', ...$overrides]), $this->headers),
            'stock_adjustment' => $this->patchJson('/api/inventory/stock-adjustments/'.$id, ['reason' => 'Updated', ...$overrides], $this->headers),
            'sales_return' => $this->patchJson('/api/sales/returns/'.$id, ['reason' => 'Updated', ...$overrides], $this->headers),
            'purchase_return' => $this->patchJson('/api/purchase/returns/'.$id, ['reason' => 'Updated', ...$overrides], $this->headers),
            'journal' => $this->patchJson('/api/journals/'.$id, $this->journalPayload(['description' => 'Updated', ...$overrides]), $this->headers),
            'goods_receipt' => $this->patchJson('/api/purchase/goods-receipts/'.$id, $this->goodsReceiptPayload(['notes' => 'Updated', ...$overrides]), $this->headers),
            default => throw new \InvalidArgumentException($document),
        };
    }

    private function postDocument(string $document, int $id): TestResponse
    {
        return match ($document) {
            'sales_invoice' => $this->patchJson('/api/sales/invoices/'.$id.'/post', [], $this->headers),
            'vendor_bill' => $this->patchJson('/api/purchase/bills/'.$id.'/post', [], $this->headers),
            'stock_adjustment' => $this->patchJson('/api/inventory/stock-adjustments/'.$id.'/post', [], $this->headers),
            'goods_receipt' => $this->patchJson('/api/purchase/goods-receipts/'.$id.'/receive', [], $this->headers),
            'sales_return' => $this->patchJson('/api/sales/returns/'.$id.'/post', [], $this->headers),
            'purchase_return' => $this->patchJson('/api/purchase/returns/'.$id.'/post', [], $this->headers),
            'journal' => $this->postJson('/api/journals/'.$id.'/post', [], $this->headers),
            default => throw new \InvalidArgumentException($document),
        };
    }

    private function approveDocument(string $document, int $id): TestResponse
    {
        return $document === 'journal'
            ? $this->postJson('/api/journals/'.$id.'/approve', [], $this->headers)
            : $this->patchJson($this->url($document).'/'.$id.'/approve', [], $this->headers);
    }

    private function deleteDocument(string $document, int $id): TestResponse
    {
        return $this->deleteJson($this->url($document).'/'.$id, ['reason' => 'Salah tanggal'], $this->headers);
    }

    private function url(string $document): string
    {
        return '/api/'.match ($document) {
            'sales_invoice' => 'sales/invoices',
            'sales_return' => 'sales/returns',
            'vendor_bill' => 'purchase/bills',
            'purchase_return' => 'purchase/returns',
            'stock_adjustment' => 'inventory/stock-adjustments',
            'journal' => 'journals',
            default => throw new \InvalidArgumentException($document),
        };
    }

    private function dateField(string $document): string
    {
        return match ($document) {
            'sales_invoice' => 'invoice_date',
            'vendor_bill' => 'bill_date',
            'stock_adjustment' => 'adjustment_date',
            'journal' => 'journal_date',
            default => 'return_date',
        };
    }

    /** @param  array<string,mixed>  $settings */
    private function workflow(array $settings): void
    {
        CompanyAccountingSetting::query()->where('company_id', $this->company->id)->update($settings);
    }

    /** Retur dari faktur atau tagihan yang sudah diposting. */
    private function returnPayload(string $source, string $partyField): array
    {
        $row = $this->createDocument($source);
        $this->approveDocument($source, $row['id'])->assertOk();
        $row = $this->postDocument($source, $row['id'])->assertOk()->json('data');

        return [
            'return_date' => '2026-05-20',
            $partyField => $row[$partyField],
            $source.'_id' => $row['id'],
            'lines' => [[
                $source.'_line_id' => $row['lines'][0]['id'],
                'description' => 'Lifecycle return',
                'quantity' => 1,
                'unit_price' => 100,
            ]],
        ];
    }

    private function journalPayload(array $overrides = []): array
    {
        $cash = ChartOfAccount::query()->firstOrCreate(['account_code' => '1000'], ['account_name' => 'Cash', 'account_type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true]);
        $income = ChartOfAccount::query()->firstOrCreate(['account_code' => '4900'], ['account_name' => 'Other Income', 'account_type' => 'revenue', 'normal_balance' => 'credit', 'is_active' => true]);

        return [
            'journal_date' => '2026-05-20',
            'description' => 'Lifecycle journal',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 100],
                ['account_id' => $income->id, 'credit' => 100],
            ],
            ...$overrides,
        ];
    }

    private function voidDocument(string $document, int $id, ?string $reason): TestResponse
    {
        $payload = $reason === null ? [] : ['reason' => $reason];

        return match ($document) {
            'sales_invoice' => $this->patchJson('/api/sales/invoices/'.$id.'/void', $payload, $this->headers),
            'vendor_bill' => $this->patchJson('/api/purchase/bills/'.$id.'/void', $payload, $this->headers),
            'stock_adjustment' => $this->patchJson('/api/inventory/stock-adjustments/'.$id.'/void', $payload, $this->headers),
            'goods_receipt' => $this->patchJson('/api/purchase/goods-receipts/'.$id.'/void', $payload, $this->headers),
            'sales_return' => $this->patchJson('/api/sales/returns/'.$id.'/void', $payload, $this->headers),
            'purchase_return' => $this->patchJson('/api/purchase/returns/'.$id.'/void', $payload, $this->headers),
            'journal' => $this->postJson('/api/journals/'.$id.'/void', $payload, $this->headers),
            default => throw new \InvalidArgumentException($document),
        };
    }

    private function postedStatus(string $document): string
    {
        return $document === 'goods_receipt' ? 'received' : 'posted';
    }

    private function draftVoidStatus(string $document): int
    {
        return match ($document) {
            'sales_invoice', 'vendor_bill', 'stock_adjustment' => 200,
            default => 422,
        };
    }

    private function assertGuardFailure(TestResponse $response): void
    {
        if ($response->exception instanceof ApiException) {
            $this->assertSame(422, $response->exception->status);

            return;
        }

        $response->assertStatus(422);
    }

    private function assertVendorBillDoubleVoidGuard(int $id): void
    {
        try {
            app(VendorBillService::class)->void(VendorBill::query()->findOrFail($id), 'Again');
            $this->fail('Expected vendor bill double void to be rejected.');
        } catch (ApiException $exception) {
            $this->assertSame(422, $exception->status);
            $this->assertSame('VENDOR_BILL_ALREADY_VOID', $exception->codeName);
        }
    }

    private function assertVendorBillVoidWithoutReasonGuard(int $id): void
    {
        try {
            app(VendorBillService::class)->void(VendorBill::query()->findOrFail($id), null);
            $this->fail('Expected vendor bill void without reason to be rejected.');
        } catch (ApiException $exception) {
            $this->assertSame(422, $exception->status);
            $this->assertSame('VALIDATION_ERROR', $exception->codeName);
        }
    }

    private function salesInvoicePayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'customer_id' => $this->customer->id,
            'invoice_date' => '2026-05-20',
            'due_date' => '2026-05-30',
            'is_taxable' => false,
            'tax_included' => false,
            'lines' => [
                ['description' => 'Lifecycle service', 'quantity' => 1, 'unit_price' => 100],
            ],
        ], $overrides);
    }

    private function vendorBillPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'vendor_id' => $this->vendor->id,
            'bill_date' => '2026-05-20',
            'due_date' => '2026-05-30',
            'is_taxable' => false,
            'tax_included' => false,
            'lines' => [
                ['product_id' => $this->product->id, 'description' => 'Lifecycle purchase', 'quantity' => 1, 'unit_price' => 100, 'warehouse_id' => $this->warehouse->id],
            ],
        ], $overrides);
    }

    private function stockAdjustmentPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'adjustment_date' => '2026-05-20',
            'reason' => 'Lifecycle adjustment',
            'lines' => [
                [
                    'product_id' => $this->product->id,
                    'warehouse_id' => $this->warehouse->id,
                    'unit_id' => $this->unit->id,
                    'adjustment_type' => 'increase',
                    'quantity' => 1,
                    'unit_cost' => 100,
                ],
            ],
        ], $overrides);
    }

    private function goodsReceiptPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'vendor_id' => $this->vendor->id,
            'receipt_date' => '2026-05-20',
            'lines' => [
                ['description' => 'Lifecycle receipt', 'quantity' => 1],
            ],
        ], $overrides);
    }

    private function setPeriodStatus(int $year, int $month, string $status): void
    {
        app(FiscalYearService::class)->getOrCreateActiveFiscalYear($this->company, $year);

        AccountingPeriod::query()
            ->where('company_id', $this->company->id)
            ->where('period_year', $year)
            ->where('period_month', $month)
            ->update([
                'status' => $status,
                'closed_at' => $status === 'closed' ? now() : null,
                'closed_by' => $status === 'closed' ? $this->user->id : null,
            ]);
    }

    private function seedMappings(): void
    {
        $this->mapping(AccountMappingKey::SALES_ACCOUNTS_RECEIVABLE, 'sales', $this->account('1100', 'Accounts Receivable', 'asset', 'debit'));
        $this->mapping(AccountMappingKey::SALES_REVENUE, 'sales', $this->account('4100', 'Sales Revenue', 'revenue', 'credit'));
        $this->mapping(AccountMappingKey::SALES_RETURN, 'sales', $this->account('4200', 'Sales Return', 'revenue', 'credit'));
        $this->mapping(AccountMappingKey::SALES_TAX_OUTPUT, 'sales', $this->account('2100', 'Output Tax', 'liability', 'credit'));
        $this->mapping(AccountMappingKey::SALES_CUSTOMER_DEPOSIT, 'sales', $this->account('2200', 'Customer Deposit', 'liability', 'credit'));

        $this->mapping(AccountMappingKey::PURCHASE_ACCOUNTS_PAYABLE, 'purchase', $this->account('2300', 'Accounts Payable', 'liability', 'credit'));
        $this->mapping(AccountMappingKey::PURCHASE_EXPENSE, 'purchase', $this->account('5100', 'Purchase Expense', 'expense', 'debit'));
        $this->mapping(AccountMappingKey::PURCHASE_INVENTORY_INTERIM, 'purchase', $this->account('2400', 'GRNI', 'liability', 'credit'));
        $this->mapping(AccountMappingKey::PURCHASE_TAX_INPUT, 'purchase', $this->account('1300', 'Input Tax', 'asset', 'debit'));
        $this->mapping(AccountMappingKey::PURCHASE_RETURN, 'purchase', $this->account('5200', 'Purchase Return', 'expense', 'debit'));
        $this->mapping(AccountMappingKey::PURCHASE_VENDOR_DEPOSIT, 'purchase', $this->account('1400', 'Vendor Deposit', 'asset', 'debit'));

        $this->mapping(AccountMappingKey::INVENTORY_ASSET, 'inventory', $this->account('1500', 'Inventory', 'asset', 'debit'));
        $this->mapping(AccountMappingKey::INVENTORY_COGS, 'inventory', $this->account('5300', 'COGS', 'expense', 'debit'));
        $this->mapping(AccountMappingKey::INVENTORY_ADJUSTMENT_GAIN, 'inventory', $this->account('4300', 'Adjustment Gain', 'revenue', 'credit'));
        $this->mapping(AccountMappingKey::INVENTORY_ADJUSTMENT_LOSS, 'inventory', $this->account('5400', 'Adjustment Loss', 'expense', 'debit'));
        $this->mapping(AccountMappingKey::OPENING_BALANCE_EQUITY, 'opening_balance', $this->account('3100', 'Opening Equity', 'equity', 'credit'));
    }

    private function account(string $code, string $name, string $type, string $normalBalance): int
    {
        return (int) ChartOfAccount::query()->create([
            'account_code' => $code,
            'account_name' => $name,
            'account_type' => $type,
            'normal_balance' => $normalBalance,
            'is_active' => true,
            'is_system_default' => false,
        ])->id;
    }

    private function mapping(string $key, string $module, int $accountId): void
    {
        AccountMapping::query()->create([
            'mapping_key' => $key,
            'module' => $module,
            'account_id' => $accountId,
            'is_required' => true,
            'is_active' => true,
        ]);
    }
}
