<?php

namespace App\Modules\Admin\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Services\ClientUserService;
use App\Shared\Api\ApiResponse;
use App\Shared\Company\CompanyPurgeService;
use App\Shared\Models\Plan;
use App\Shared\Models\Subscription;
use App\Shared\Models\User;
use App\Shared\Subscription\SubscriptionService;
use App\Shared\Tenant\TenantRepairService;
use App\Shared\Users\UserRegistrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class ClientUserController extends Controller
{
    use ApiResponse;

    /** Produk selain akuntansi. Langganannya tidak mengunci login. */
    private const OTHER_PRODUCTS = ['pos', 'gudang', 'workspace', 'tax'];

    /** Data kontak client — semuanya opsional, diisi seadanya oleh owner aplikasi. */
    private const PROFILE_RULES = [
        'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
        'company_name' => ['sometimes', 'nullable', 'string', 'max:255'],
        'job_title' => ['sometimes', 'nullable', 'string', 'max:255'],
        'address' => ['sometimes', 'nullable', 'string', 'max:1000'],
        'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
    ];

    /**
     * `company_quota` boleh 0 (mengunci client dari membuat perusahaan baru)
     * dan dibatasi di angka wajar supaya salah ketik tidak menjadi kuota
     * ribuan tenant database.
     */
    private const SUBSCRIPTION_RULES = [
        // `users.plan_id` = paket akuntansi; paket produk lain lewat langganan.
        'plan_id' => ['sometimes', 'nullable', 'integer', 'exists:plans,id,product,accounting'],
        'company_quota' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999'],
        // Minimal 1: perusahaan selalu punya owner, jadi batas nol tidak masuk
        // akal dan hanya akan membuat perusahaan yang ada jadi over-quota.
        'user_quota' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:999'],
        // Add-on berlaku di semua tier, termasuk Custom — angkanya menambah,
        // bukan menggantikan.
        'extra_users' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999'],
    ];

    public function __construct(private readonly ClientUserService $service) {}

    public function index(Request $request): JsonResponse
    {
        $paginator = $this->service->paginate([
            'search' => $request->query('search'),
            'status' => $request->query('status'),
            'plan_id' => $request->query('plan_id'),
            'product' => $request->query('product'),
            'page' => (int) $request->query('page', 1),
            'per_page' => (int) $request->query('per_page', 25),
        ]);

        $paginator->setCollection(
            $paginator->getCollection()->map(fn (User $user) => $this->service->payload($user))
        );

        return $this->listResponse($paginator, $request, 'Clients retrieved successfully');
    }

    public function show(int $id): JsonResponse
    {
        return $this->successResponse(
            $this->service->payload($this->client($id)),
            'Client retrieved successfully'
        );
    }

    public function store(Request $request, UserRegistrationService $registrationService): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            ...self::PROFILE_RULES,
            ...self::SUBSCRIPTION_RULES,
        ]);

        $user = $registrationService->register($data);
        $user->forceFill($this->extraAttributes($data, null))->save();

        return $this->successResponse($this->service->payload($user), 'Client created successfully', 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $user = $this->client($id);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'status' => ['sometimes', 'required', Rule::in(['active', 'inactive', 'suspended'])],
            ...self::PROFILE_RULES,
            ...self::SUBSCRIPTION_RULES,
        ]);

        $user->fill(array_intersect_key($data, array_flip(['name', 'email', 'status'])))->save();
        $user->forceFill($this->extraAttributes($data, $user->plan_id))->save();

        return $this->successResponse($this->service->payload($user->refresh()), 'Client updated successfully');
    }

    /**
     * Penghapusan permanen — titik tanpa kembali, dipakai membersihkan akun
     * test/rusak (bukan alur normal untuk client sungguhan; nonaktifkan lewat
     * `status` kalau cuma perlu menahan akses).
     *
     * Semua perusahaan yang DIMILIKI client ini (`created_by`) ikut dihapus
     * permanen lewat `CompanyPurgeService` — baris pusatnya (company_users,
     * tenant_databases, dst.) beserta file SQLite tenant-nya. Perusahaan
     * tempat client ini cuma staf tidak tersentuh, keanggotaannya saja yang
     * ikut hilang lewat cascade FK saat baris user dihapus.
     *
     * Baris `subscriptions` dihapus eksplisit lebih dulu: kolomnya
     * `restrictOnDelete` terhadap `users`, jadi baris user tidak akan pernah
     * terhapus kalau masih ada langganan yang menunjuknya.
     */
    public function destroy(int $id, Request $request, CompanyPurgeService $purgeService): JsonResponse
    {
        $user = $this->client($id);

        $data = $request->validate([
            'confirm_email' => ['required', 'string'],
        ]);

        if (trim($data['confirm_email']) !== $user->email) {
            return $this->validationErrorResponse(
                ['confirm_email' => ['Email tidak cocok.']],
                'Konfirmasi email tidak cocok.'
            );
        }

        $admin = $request->user();

        foreach ($user->ownedCompanies()->get() as $company) {
            $purgeService->purge($company, $admin);
        }

        Subscription::query()->where('user_id', $user->id)->delete();
        $user->tokens()->delete();
        $user->delete();

        return $this->successResponse(null, 'Client dan seluruh perusahaannya berhasil dihapus permanen.');
    }

    /**
     * Nilai yang perlu diset eksplisit ke null saat dikosongkan, sehingga tidak
     * bisa lewat `fill()` biasa: mengosongkan kuota khusus berarti "kembali
     * ikut paket", bukan "biarkan seperti sebelumnya".
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function extraAttributes(array $data, ?int $currentPlanId): array
    {
        $attributes = [];

        foreach (['phone', 'company_name', 'job_title', 'address', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $data[$field] !== '' ? $data[$field] : null;
            }
        }

        $planId = array_key_exists('plan_id', $data) ? ($data['plan_id'] ?: null) : $currentPlanId;

        if (array_key_exists('plan_id', $data)) {
            $attributes['plan_id'] = $planId;
        }

        foreach (['company_quota', 'user_quota'] as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $data[$field] !== null && $data[$field] !== ''
                    ? (int) $data[$field]
                    : null;
            }
        }

        // Angka kuota hanya bermakna di tier Custom. Untuk tier bertingkat,
        // sisa angka lama dibersihkan supaya data tersimpan tidak menyiratkan
        // batas yang sebenarnya tidak dipakai saat menghitung.
        if (! $this->isCustomPlan($planId)) {
            $attributes['company_quota'] = null;
            $attributes['user_quota'] = null;
        }

        // Sengaja di luar blok di atas: add-on tidak dibersihkan saat paket
        // berubah, karena ia dibeli terpisah dan tetap berlaku lintas tier.
        // Dikosongkan berarti nol — add-on tidak punya keadaan "ikut paket".
        if (array_key_exists('extra_users', $data)) {
            $attributes['extra_users'] = max(0, (int) $data['extra_users']);
        }

        return $attributes;
    }

    private function isCustomPlan(?int $planId): bool
    {
        if ($planId === null) {
            return false;
        }

        return Plan::query()->whereKey($planId)->value('code') === Plan::CUSTOM_CODE;
    }

    /**
     * Mengubah paket hanya menggeser batas pembuatan perusahaan berikutnya.
     * Perusahaan yang sudah ada tidak pernah dicabut — client tidak boleh
     * kehilangan akses ke data yang sudah dia isi hanya karena turun paket.
     */
    public function updatePlan(Request $request, int $id): JsonResponse
    {
        $user = $this->client($id);

        $data = $request->validate([
            'plan_id' => ['present', 'nullable', 'integer', 'exists:plans,id,product,accounting'],
        ]);

        $user->forceFill(['plan_id' => $data['plan_id'] ?: null])->save();

        return $this->successResponse($this->service->payload($user->refresh()), 'Client plan updated successfully');
    }

    public function resetPassword(Request $request, int $id): JsonResponse
    {
        $user = $this->client($id);

        $data = $request->validate([
            'password' => ['required', 'string', 'min:8'],
        ]);

        $user->forceFill(['password' => $data['password']])->save();

        // Semua sesi client dicabut supaya password lama benar-benar mati.
        $user->tokens()->delete();

        return $this->successResponse(null, 'Password client berhasil direset');
    }

    /**
     * Langganan pertama client. Menolak (422) kalau sudah ada yang
     * aktif/tenggang — pakai `renew` untuk memperpanjang itu.
     */
    public function subscribe(Request $request, int $id, SubscriptionService $subscriptions): JsonResponse
    {
        $user = $this->client($id);

        $data = $request->validate([
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'billing_cycle' => ['required', Rule::in(['monthly', 'yearly'])],
        ]);

        try {
            $subscriptions->subscribe($user, Plan::query()->findOrFail($data['plan_id']), $data['billing_cycle']);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }

        return $this->successResponse($this->service->payload($user->refresh()), 'Client subscribed successfully');
    }

    /**
     * Masa coba add-on. Lamanya diisi admin per client karena belum ada lama
     * baku. Paket akuntansi tidak bisa: masa cobanya yang habis akan mengunci login.
     */
    public function startTrial(Request $request, int $id, SubscriptionService $subscriptions): JsonResponse
    {
        $user = $this->client($id);

        $data = $request->validate([
            'product' => ['required', Rule::in(array_keys((array) config('plan_features.addons', [])))],
            'days' => ['required', 'integer', 'min:1', 'max:365'],
        ]);

        $plan = Plan::query()->where('product', $data['product'])->where('status', 'active')->firstOrFail();
        if ($subscriptions->startTrial($user, $plan, (int) $data['days']) === null) {
            return $this->errorResponse('Client ini sudah pernah memakai add-on tersebut. Pakai Perpanjang.', 422);
        }

        return $this->successResponse($this->service->payload($user->refresh()), 'Trial started successfully');
    }

    /**
     * Baris baru yang mulai TEPAT di `ends_at` langganan sebelumnya — bukan
     * hari ini. `plan_id`/`billing_cycle` kosong berarti melanjutkan yang
     * sama dengan langganan sebelumnya.
     */
    public function renew(Request $request, int $id, SubscriptionService $subscriptions): JsonResponse
    {
        $user = $this->client($id);

        $data = $request->validate([
            'plan_id' => ['sometimes', 'nullable', 'integer', 'exists:plans,id'],
            'billing_cycle' => ['sometimes', 'nullable', Rule::in(['monthly', 'yearly'])],
            // Produk yang diperpanjang bila `plan_id` kosong; bawaan akuntansi.
            'product' => ['sometimes', Rule::in([SubscriptionService::PRODUCT_ACCOUNTING, ...self::OTHER_PRODUCTS])],
        ]);

        try {
            $subscriptions->renew(
                $user,
                ! empty($data['plan_id']) ? Plan::query()->findOrFail($data['plan_id']) : null,
                $data['billing_cycle'] ?? null,
                $data['product'] ?? SubscriptionService::PRODUCT_ACCOUNTING,
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }

        return $this->successResponse($this->service->payload($user->refresh()), 'Client subscription renewed successfully');
    }

    /**
     * Jalur pemulihan — bukan perpanjangan penuh. Lihat
     * `SubscriptionService::unlock()`.
     */
    public function unlock(Request $request, int $id, SubscriptionService $subscriptions): JsonResponse
    {
        $user = $this->client($id);
        $product = in_array($request->input('product'), self::OTHER_PRODUCTS, true) ? (string) $request->input('product') : SubscriptionService::PRODUCT_ACCOUNTING;

        try {
            $subscriptions->unlock($user, $product);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }

        return $this->successResponse($this->service->payload($user->refresh()), 'Client unlocked successfully');
    }

    /** Client yang akan jatuh tempo ≤14 hari atau sedang tenggang — untuk dihubungi manual. */
    public function dueSoon(): JsonResponse
    {
        return $this->successResponse($this->service->dueSoon(), 'Clients due soon retrieved successfully');
    }

    /** Pemakaian penyimpanan tiap perusahaan milik client ini (Fase 4, skema tier). */
    public function storage(int $id): JsonResponse
    {
        return $this->successResponse(
            $this->service->companiesWithStorage($this->client($id)),
            'Client storage usage retrieved successfully'
        );
    }

    /**
     * Buat ulang tenant database sebuah company milik client ini — dipakai
     * admin memperbaiki company yang file SQLite tenant-nya hilang (disk
     * ephemeral tanpa persistent disk, lihat `TenantRepairService`). Data
     * lama TIDAK bisa dipulihkan; hasilnya tenant database kosong baru.
     */
    public function repairTenant(int $id, int $companyId, TenantRepairService $repairService): JsonResponse
    {
        $client = $this->client($id);
        $company = $client->ownedCompanies()->find($companyId);

        if (! $company) {
            return $this->errorResponse('Perusahaan tidak ditemukan untuk client ini.', 404);
        }

        $result = $repairService->repair($company);

        if (! ($result['success'] ?? false)) {
            return $this->errorResponse($result['reason'] ?? 'Gagal membuat ulang tenant database.', 422);
        }

        return $this->successResponse(
            $this->service->companiesWithStorage($client),
            'Tenant database berhasil dibuat ulang.'
        );
    }

    /** `?product=pos` untuk paket produk lain; bawaan paket akuntansi. */
    public function plans(Request $request): JsonResponse
    {
        $product = (string) $request->query('product', 'accounting');

        $plans = Plan::query()
            ->where('status', 'active')
            ->where('product', $product)
            // Custom selalu paling bawah: `max_companies` miliknya cuma nilai
            // cadangan, jadi mengurutkannya bersama tier lain menaruhnya di
            // tengah daftar dan membuat urutannya terbaca acak.
            ->orderByRaw('CASE WHEN code = ? THEN 1 ELSE 0 END', [Plan::CUSTOM_CODE])
            ->orderBy('max_companies')
            ->orderBy('max_users')
            ->get()
            ->map(fn (Plan $plan) => [
                'id' => $plan->id,
                'code' => $plan->code,
                'name' => $plan->name,
                'max_companies' => (int) $plan->max_companies,
                'max_users' => (int) $plan->max_users,
                // null = tanpa batas (paket Kasir).
                'max_products' => $plan->max_products,
                'monthly_price' => (string) $plan->monthly_price,
                'yearly_price' => (string) $plan->yearly_price,
                'product' => $plan->productKey(),
                // Menandai tier yang jumlah perusahaannya diisi manual, supaya
                // frontend tidak perlu mencocokkan string kodenya sendiri.
                'is_custom' => $plan->isCustom(),
            ])
            ->values();

        return $this->successResponse($plans, 'Plans retrieved successfully');
    }

    /**
     * Akun admin aplikasi tidak bisa disentuh lewat endpoint ini — termasuk
     * akun admin yang sedang login. Tanpa penjaga ini, admin bisa
     * menonaktifkan dirinya sendiri dan terkunci di luar aplikasi.
     */
    private function client(int $id): User
    {
        return User::query()
            ->where('is_platform_admin', false)
            ->findOrFail($id);
    }
}
