<?php

namespace App\Shared\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    use HasFactory;

    /**
     * Tier yang jumlah perusahaannya ditentukan per client, bukan oleh paket.
     * Hanya tier ini yang membaca `users.company_quota`.
     */
    public const CUSTOM_CODE = 'custom';

    /** Kode paket POS bawaan (dibuat migrasi 2026_11_06_000001). */
    public const POS_CODE = 'pos';

    /** Paket Kasir gratis terbatas yang bisa diambil sendiri dari aplikasi kasir. */
    public const POS_FREE_CODE = 'pos_free';

    /** Paket Finlite Gudang bawaan dan paket gratis terbatasnya (Fase 0 Gudang). */
    public const GUDANG_CODE = 'gudang';

    public const GUDANG_FREE_CODE = 'gudang_free';

    /** Add-on Pajak untuk Finlite Accounting (Fase 0 modul pajak). */
    public const TAX_CODE = 'tax';

    /** Lama masa coba Kasir untuk pendaftaran mandiri (dimulai saat email terverifikasi). */
    public const POS_TRIAL_DAYS = 14;

    protected $fillable = [
        'name',
        'code',
        'product',
        'description',
        'max_users',
        'max_products',
        'max_companies',
        'max_transactions_per_month',
        'storage_quota_mb',
        'import_retention_days',
        'can_use_sales',
        'can_use_purchases',
        'can_use_inventory',
        'can_export_reports',
        'monthly_price',
        'yearly_price',
        'status',
        'features',
    ];

    protected $casts = [
        'max_products' => 'integer',
        'can_use_sales' => 'boolean',
        'can_use_purchases' => 'boolean',
        'can_use_inventory' => 'boolean',
        'can_export_reports' => 'boolean',
        'monthly_price' => 'decimal:2',
        'yearly_price' => 'decimal:2',
        'features' => 'array',
    ];

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** Produk paket ini; baris lama tanpa kolom terisi dianggap akuntansi. */
    public function productKey(): string
    {
        return (string) ($this->product ?: 'accounting');
    }

    public function isCustom(): bool
    {
        return $this->code === self::CUSTOM_CODE;
    }
}
