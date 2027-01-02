<?php

namespace Tests\Feature\Sales;

use App\Modules\CashBank\Models\CashPayment;
use App\Modules\CashBank\Models\CashReceipt;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesReceipt;
use PHPUnit\Framework\Attributes\DataProvider;

/** Nomor bukti asli di Faktur Penjualan, Penerimaan Penjualan, Penerimaan Lainnya, dan Pembayaran Lainnya. */
class ExternalReferenceTest extends SalesTestCase
{
    /** @return array<string,array{0:string,1:class-string,2:string,3:string,4:string}> */
    public static function documents(): array
    {
        // [uri, model, kolom nomor, kolom tanggal, kolom kontak]
        return [
            'faktur penjualan' => ['/api/sales/invoices', SalesInvoice::class, 'invoice_number', 'invoice_date', 'customer_id'],
            'penerimaan penjualan' => ['/api/sales/receipts', SalesReceipt::class, 'receipt_number', 'receipt_date', 'customer_id'],
            'penerimaan lainnya' => ['/api/cash-bank/cash-receipts', CashReceipt::class, 'receipt_number', 'receipt_date', 'contact_id'],
            'pembayaran lainnya' => ['/api/cash-bank/cash-payments', CashPayment::class, 'payment_number', 'payment_date', 'contact_id'],
        ];
    }

    /** @param  class-string  $model */
    #[DataProvider('documents')]
    public function test_same_reference_for_same_contact_asks_for_confirmation(string $uri, string $model, string $number, string $date, string $contact): void
    {
        ['headers' => $headers] = $this->setUpTenant();
        $customer = $this->createCustomer();
        $payload = [$contact => $customer, 'external_reference' => ' INV/MP/001 '] + $this->payload($uri, $date);

        $first = $this->postJson($uri, $payload, $headers)->assertCreated()->assertJsonPath('data.external_reference', 'INV/MP/001')->json('data');

        $this->postJson($uri, ['external_reference' => 'inv/mp/001'] + $payload, $headers)
            ->assertStatus(409)
            ->assertJsonPath('code', 'EXTERNAL_REFERENCE_DUPLICATE')
            ->assertJsonPath('requires_confirmation', true)
            ->assertJsonPath('meta.confirm_with', 'confirm_duplicate_reference')
            ->assertJsonPath('meta.duplicate.number', $first[$number]);
        $this->assertSame(1, $model::query()->count());

        $this->postJson($uri, ['confirm_duplicate_reference' => true] + $payload, $headers)->assertCreated();

        // Kontak lain boleh memakai nomor yang sama tanpa peringatan.
        $this->postJson($uri, [$contact => $this->createCustomer(['name' => 'Customer B'])] + $payload, $headers)->assertCreated();
        $this->assertSame(3, $model::query()->count());
    }

    /** @param  class-string  $model */
    #[DataProvider('documents')]
    public function test_editing_warns_only_when_the_reference_or_contact_changes(string $uri, string $model, string $number, string $date, string $contact): void
    {
        ['headers' => $headers] = $this->setUpTenant();
        $payload = [$contact => $this->createCustomer()] + $this->payload($uri, $date);

        $this->postJson($uri, ['external_reference' => 'A-1'] + $payload, $headers)->assertCreated();
        $second = (int) $this->postJson($uri, ['external_reference' => 'A-2'] + $payload, $headers)->assertCreated()->json('data.id');

        $this->patchJson("{$uri}/{$second}", ['external_reference' => 'A-2'] + $payload, $headers)->assertOk();
        $this->patchJson("{$uri}/{$second}", ['external_reference' => 'A-1'] + $payload, $headers)->assertStatus(409);
        $this->assertSame('A-2', $model::query()->findOrFail($second)->external_reference);

        $this->patchJson("{$uri}/{$second}", ['external_reference' => 'A-1', 'confirm_duplicate_reference' => true] + $payload, $headers)->assertOk();
        $this->assertSame('A-1', $model::query()->findOrFail($second)->external_reference);

        // Sudah dikonfirmasi sebelumnya: menyimpan lagi tanpa mengubah nomornya tidak bertanya lagi.
        $this->patchJson("{$uri}/{$second}", ['external_reference' => 'A-1'] + $payload, $headers)->assertOk();
        $this->patchJson("{$uri}/{$second}", ['external_reference' => ''] + $payload, $headers)->assertOk();
        $this->assertNull($model::query()->findOrFail($second)->external_reference);
    }

    /** @param  class-string  $model */
    #[DataProvider('documents')]
    public function test_void_document_is_ignored_and_reference_is_searchable(string $uri, string $model, string $number, string $date, string $contact): void
    {
        ['headers' => $headers] = $this->setUpTenant();
        $payload = [$contact => $this->createCustomer(), 'external_reference' => 'NOTA-77'] + $this->payload($uri, $date);

        $first = $this->postJson($uri, $payload, $headers)->assertCreated()->json('data');
        $model::query()->whereKey($first['id'])->update(['status' => 'void']);
        $this->postJson($uri, $payload, $headers)->assertCreated();
        $this->postJson($uri, ['external_reference' => null] + $payload, $headers)->assertCreated();

        $this->getJson("{$uri}?page=1&per_page=25&search=nota-77", $headers)->assertOk()->assertJsonPath('data.total', 2);
    }

    /** @return array<string,mixed> */
    private function payload(string $uri, string $dateColumn): array
    {
        $common = [$dateColumn => '2026-05-20'];
        if ($uri === '/api/sales/invoices') {
            return $common + ['lines' => [['description' => 'Jasa', 'quantity' => 1, 'unit_price' => 100]]];
        }

        $account = fn (string $code, string $type, bool $cash): int => (int) ChartOfAccount::query()->create([
            'account_code' => $code, 'account_name' => "Akun {$code}", 'account_type' => $type,
            'normal_balance' => $type === 'revenue' ? 'credit' : 'debit', 'is_cash_bank' => $cash, 'is_active' => true,
        ])->id;
        $common += ['cash_bank_account_id' => $account('1000', 'asset', true), 'amount' => 100];

        return $uri === '/api/sales/receipts' ? $common : $common + ['lines' => [['account_id' => $account('6000', 'expense', false), 'amount' => 100]]];
    }
}
