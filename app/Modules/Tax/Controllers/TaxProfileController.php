<?php

namespace App\Modules\Tax\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Tax\Requests\UpdateTaxProfileRequest;
use App\Modules\Tax\Services\TaxProfileService;
use App\Modules\Tax\Services\TaxRuleCatalog;
use App\Modules\Tax\Services\TaxSetupService;
use App\Shared\Api\ApiResponse;
use App\Shared\Audit\AuditAction;
use App\Shared\Audit\AuditEvent;
use App\Shared\Audit\AuditLogService;
use App\Shared\Models\Company;
use App\Shared\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class TaxProfileController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly TaxProfileService $service,
        private readonly TenantContext $tenantContext,
        private readonly AuditLogService $auditLogService,
    ) {}

    public function show(): JsonResponse
    {
        return $this->successResponse($this->service->payload($this->company()), 'Tax profile retrieved successfully');
    }

    public function update(UpdateTaxProfileRequest $request): JsonResponse
    {
        $old = $this->service->profile()->toArray();
        $profile = $this->service->update($request->validated());

        try {
            $this->auditLogService->logCentral([
                'event' => AuditEvent::SETTINGS_COMPANY_UPDATED,
                'action' => AuditAction::UPDATE,
                'module' => 'tax',
                'record_type' => 'tax_profile',
                'record_id' => (string) $profile->id,
                'message' => 'Tax profile updated.',
                'old_values' => $old,
                'new_values' => $profile->toArray(),
            ]);
        } catch (Throwable) {
            // Kegagalan mencatat audit tidak membatalkan perubahan.
        }

        return $this->successResponse($this->service->payload($this->company()), 'Tax profile updated successfully');
    }

    /** Aturan yang berlaku pada `?date=`, bawaan hari ini. */
    public function rules(Request $request, TaxRuleCatalog $catalog): JsonResponse
    {
        $date = $request->validate(['date' => ['sometimes', 'date_format:Y-m-d']])['date'] ?? now()->toDateString();

        return $this->successResponse($catalog->on($date), 'Tax rules retrieved successfully');
    }

    /** Panduan Mulai: yang perlu diisi supaya pajak setahun penuh bisa dihitung. */
    public function setup(TaxSetupService $setup, ?int $year = null): JsonResponse
    {
        return $this->successResponse($setup->guide($this->company(), $year), 'Tax setup guide retrieved successfully');
    }

    private function company(): Company
    {
        return $this->tenantContext->company() ?? abort(422, 'Active company context not found.');
    }
}
