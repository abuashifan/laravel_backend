<?php

namespace App\Shared\TransactionLifecycle;

use App\Shared\Exceptions\ApiException;
use App\Shared\Permission\PermissionService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Satu formulir hanya bisa diedit satu orang pada satu waktu.
 *
 * Yang membuka formulir lebih dulu memegang kuncinya; pengguna lain hanya bisa
 * membaca sampai formulir itu ditutup. Browser memperpanjang kunci selama tab
 * formulirnya terbuka, sehingga browser yang mati mendadak melepas kuncinya
 * sendiri setelah `TTL_SECONDS`.
 *
 * Ini kunci antar-pengguna yang hidup beberapa menit. Kunci baris selama satu
 * transaksi database ada di `DocumentLock`.
 */
class DocumentEditLockService
{
    /** Browser menahan timer tab tersembunyi sampai 60 detik, jadi harus jauh lebih lama dari itu. */
    private const TTL_SECONDS = 150;

    public const HEADER = 'X-Edit-Lock';

    /** Alamat API dokumen => [tabel, izin edit]. Izinnya sama dengan rute PATCH/PUT-nya. */
    public const RESOURCES = [
        'journals' => ['journal_entries', 'accounting.journals.edit'],
        'sales/quotations' => ['sales_quotations', 'sales.quotations.edit'],
        'sales/orders' => ['sales_orders', 'sales.orders.edit'],
        'sales/delivery-orders' => ['delivery_orders', 'sales.delivery_orders.edit'],
        'sales/proformas' => ['proforma_invoices', 'sales.proformas.edit'],
        'sales/invoices' => ['sales_invoices', 'sales.invoices.edit'],
        'sales/customer-deposits' => ['customer_deposits', 'sales.deposits.edit'],
        'sales/receipts' => ['sales_receipts', 'sales.receipts.edit'],
        'sales/returns' => ['sales_returns', 'sales.returns.edit'],
        'purchase/requests' => ['purchase_requests', 'purchase.requests.edit'],
        'purchase/orders' => ['purchase_orders', 'purchase.orders.edit'],
        'purchase/goods-receipts' => ['goods_receipts', 'purchase.goods_receipts.edit'],
        'purchase/bills' => ['vendor_bills', 'purchase.bills.edit'],
        'purchase/vendor-deposits' => ['vendor_deposits', 'purchase.deposits.edit'],
        'purchase/payments' => ['vendor_payments', 'purchase.payments.edit'],
        'purchase/returns' => ['purchase_returns', 'purchase.returns.edit'],
        'cash-bank/cash-receipts' => ['cash_receipts', 'cash_bank.receipts.edit'],
        'cash-bank/cash-payments' => ['cash_payments', 'cash_bank.payments.edit'],
        'cash-bank/bank-transfers' => ['bank_transfers', 'cash_bank.transfers.edit'],
        'cash-bank/bank-reconciliations' => ['bank_reconciliations', 'cash_bank.reconciliations.edit'],
        'inventory/stock-movements' => ['stock_movements', 'inventory.movements.edit'],
        'inventory/stock-adjustments' => ['stock_adjustments', 'inventory.adjustments.edit'],
        'inventory/stock-opnames' => ['stock_opnames', 'inventory.opname.edit'],
        'fixed-assets' => ['fixed_assets', 'fixed_assets.assets.edit'],
        'budget-submissions' => ['budget_submissions', 'budget.submissions.edit'],
        'master-data/chart-of-accounts' => ['chart_of_accounts', 'master_data.coa.edit'],
        'master-data/contacts' => ['contacts', 'master_data.contacts.edit'],
        'master-data/products' => ['products', 'master_data.products.edit'],
        'master-data/projects' => ['projects', 'master_data.projects.edit'],
    ];

    public function __construct(private readonly PermissionService $permissions) {}

    /**
     * Ambil atau perpanjang kunci.
     *
     * `$opening` = formulir baru saja dibuka. Pengguna yang sama boleh mengambil
     * alih dari perangkat lamanya (mis. browser sebelumnya mati); perangkat lama
     * itu lalu menjadi baca-saja karena tokennya tidak berlaku lagi.
     *
     * @return array{held: bool, token: string|null, version: string|null, holder: array{name: string, is_self: bool}|null}
     */
    public function acquire(string $resource, int $id, int $userId, string $userName, ?string $token, bool $opening): array
    {
        [$table, $permission] = self::RESOURCES[$resource];
        $document = DB::connection('tenant')->table($table)->where('id', $id)->first(['updated_at']);
        if ($document === null) {
            throw ApiException::make('DOCUMENT_NOT_FOUND', 'Dokumen tidak ditemukan.', 404);
        }

        $mayEdit = $this->permissions->can($permission);
        $row = $this->row($resource, $id);

        // Penonton tidak mengunci siapa pun, tapi tetap perlu tahu ada yang mengedit.
        if (! $mayEdit) {
            return $this->state(false, null, $document->updated_at, $this->isActive($row) ? $row : null, $userId);
        }

        return DB::connection('tenant')->transaction(function () use ($resource, $id, $userId, $userName, $token, $opening, $document): array {
            $now = now();
            $expiresAt = $now->copy()->addSeconds(self::TTL_SECONDS);
            $newToken = (string) Str::uuid();
            $created = DB::connection('tenant')->table('document_edit_locks')->insertOrIgnore([
                'resource' => $resource, 'document_id' => $id, 'user_id' => $userId, 'user_name' => $userName,
                'token' => $newToken, 'expires_at' => $expiresAt, 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($created === 1) {
                return $this->state(true, $newToken, $document->updated_at, null, $userId);
            }

            $row = $this->query($resource, $id)->lockForUpdate()->first();
            if ($row === null) {
                // Dilepas tepat di antara dua langkah di atas; percobaan berikutnya mendapatkannya.
                return $this->state(false, null, $document->updated_at, null, $userId);
            }

            $isOwn = $token !== null && hash_equals($row->token, $token);
            $takesOver = $opening && (int) $row->user_id === $userId;
            if (! $isOwn && ! $takesOver && $this->isActive($row)) {
                return $this->state(false, null, $document->updated_at, $row, $userId);
            }

            $keptToken = $isOwn ? $row->token : $newToken;
            $this->query($resource, $id)->update([
                'user_id' => $userId, 'user_name' => $userName, 'token' => $keptToken,
                'expires_at' => $expiresAt, 'updated_at' => $now,
            ]);

            return $this->state(true, $keptToken, $document->updated_at, null, $userId);
        });
    }

    public function release(string $resource, int $id, string $token): void
    {
        $this->query($resource, $id)->where('token', $token)->delete();
    }

    /**
     * Tolak perubahan pada dokumen yang formulirnya sedang dibuka orang lain.
     *
     * Token dikirim browser yang membuka formulirnya. Token yang tidak berlaku
     * lagi berarti kuncinya sempat berpindah (mis. laptop tertidur), jadi isian
     * di browser itu bisa lebih lama dari data yang tersimpan.
     */
    public function assertWritable(Request $request): void
    {
        if ($request->isMethodSafe() || preg_match('#^api/(.+?)/(\d+)(?:/|$)#', $request->path(), $matches) !== 1) {
            return;
        }
        [, $resource, $id] = $matches;
        if (! isset(self::RESOURCES[$resource])) {
            return;
        }

        $row = $this->row($resource, (int) $id);
        $token = $request->header(self::HEADER);

        if (is_string($token) && $token !== '') {
            if ($row !== null && hash_equals($row->token, $token)) {
                return;
            }
            if (! $this->isActive($row)) {
                throw ApiException::make('EDIT_LOCK_LOST', 'Formulir ini terlalu lama tidak aktif dan mungkin sudah diubah pengguna lain. Tutup lalu buka lagi sebelum menyimpan.', 409);
            }
        } elseif (! $this->isActive($row) || (int) $row->user_id === (int) $request->user()?->id) {
            return;
        }

        $who = (int) $row->user_id === (int) $request->user()?->id ? 'Anda di perangkat atau tab lain' : $row->user_name;
        throw ApiException::make('DOCUMENT_BEING_EDITED', "Dokumen ini sedang dibuka oleh {$who}. Tunggu sampai formulirnya ditutup.", 409);
    }

    private function query(string $resource, int $id): Builder
    {
        return DB::connection('tenant')->table('document_edit_locks')->where('resource', $resource)->where('document_id', $id);
    }

    private function row(string $resource, int $id): ?object
    {
        return $this->query($resource, $id)->first();
    }

    private function isActive(?object $row): bool
    {
        return $row !== null && now()->lessThan($row->expires_at);
    }

    /** @return array{held: bool, token: string|null, version: string|null, holder: array{name: string, is_self: bool}|null} */
    private function state(bool $held, ?string $token, ?string $version, ?object $holder, int $userId): array
    {
        return [
            'held' => $held,
            'token' => $token,
            'version' => $version,
            'holder' => $holder === null ? null : ['name' => (string) $holder->user_name, 'is_self' => (int) $holder->user_id === $userId],
        ];
    }
}
