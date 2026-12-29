<?php

namespace App\Modules\Settings\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Settings\Models\Tax;
use App\Modules\Settings\Requests\StoreTaxRateRequest;
use App\Modules\Settings\Requests\StoreTaxRequest;
use App\Modules\Settings\Requests\UpdateTaxRequest;
use App\Modules\Settings\Services\CompanySettingService;
use App\Modules\Settings\Services\TaxService;
use App\Shared\Api\ApiResponse;
use App\Shared\Audit\AuditAction;
use App\Shared\Audit\AuditEvent;
use App\Shared\Audit\AuditLogService;
use App\Shared\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Throwable;

class TaxController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly TaxService $service,
        private readonly CompanySettingService $settings,
        private readonly TenantContext $tenantContext,
        private readonly AuditLogService $auditLogService,
    ) {}

    /** Dibaca semua pengguna perusahaan: form transaksi butuh tarif dan status PKP. */
    public function index(): JsonResponse
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            return $this->errorResponse('Active company context not found.', 422);
        }

        return $this->successResponse([
            'is_taxable_company' => (bool) $this->settings->getOrCreateModuleSetting($company)->tax_enabled,
            'taxes' => $this->service->list(),
            'products' => $this->service->productTaxes(),
        ], 'Taxes retrieved successfully');
    }

    public function store(StoreTaxRequest $request): JsonResponse
    {
        $tax = $this->service->create($request->validated());
        $this->audit(AuditAction::CREATE, $tax, null);

        return $this->successResponse($tax, 'Tax created successfully', 201);
    }

    public function update(UpdateTaxRequest $request, int $id): JsonResponse
    {
        return $this->change($id, fn (Tax $tax): Tax => $this->service->update($tax, $request->validated()));
    }

    public function storeRate(StoreTaxRateRequest $request, int $id): JsonResponse
    {
        return $this->change($id, fn (Tax $tax): Tax => $this->service->addRate($tax, (float) $request->validated('rate'), (string) $request->validated('effective_from')));
    }

    public function destroyRate(int $id, int $rateId): JsonResponse
    {
        return $this->change($id, fn (Tax $tax): Tax => $this->service->deleteRate($tax, $rateId));
    }

    /** @param  callable(Tax): Tax  $action */
    private function change(int $id, callable $action): JsonResponse
    {
        $tax = Tax::query()->with('rates')->findOrFail($id);
        $old = $tax->toArray();
        $tax = $action($tax);
        $this->audit(AuditAction::UPDATE, $tax, $old);

        return $this->successResponse($tax, 'Tax updated successfully');
    }

    /** @param  array<string,mixed>|null  $old */
    private function audit(string $action, Tax $tax, ?array $old): void
    {
        try {
            $this->auditLogService->logCentral([
                'event' => AuditEvent::SETTINGS_COMPANY_UPDATED,
                'action' => $action,
                'module' => 'settings',
                'record_type' => 'tax',
                'record_id' => (string) $tax->id,
                'message' => 'Tax list updated.',
                'old_values' => $old,
                'new_values' => $tax->toArray(),
            ]);
        } catch (Throwable) {
            // Kegagalan mencatat audit tidak membatalkan perubahan.
        }
    }
}
