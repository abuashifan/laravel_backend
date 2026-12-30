<?php

namespace App\Modules\Accounting\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Services\AnnualClosingGateService;
use App\Modules\Accounting\Services\FiscalYearClosingService;
use App\Modules\Accounting\Services\FiscalYearService;
use App\Shared\Api\ApiResponse;
use App\Shared\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;

class FiscalYearStatusController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly FiscalYearService $fiscalYearService,
        private readonly AnnualClosingGateService $annualClosingGateService,
        private readonly FiscalYearClosingService $closingService,
    ) {}

    public function __invoke(): JsonResponse
    {
        $company = $this->tenantContext->company();
        if (! $company) {
            return $this->errorResponse('Active company context not found.', 422);
        }

        $fy = $this->fiscalYearService->getOrCreateActiveFiscalYear($company);

        $lastClosed = $this->fiscalYearService->getLastClosedFiscalYear($company);

        return $this->successResponse([
            'active_fiscal_year' => [
                'id' => $fy->id,
                'year' => $fy->year,
                'start_date' => $fy->start_date?->toDateString(),
                'end_date' => $fy->end_date?->toDateString(),
                'status' => $fy->status,
                'is_active' => $fy->is_active,
            ],
            'last_closed_fiscal_year' => $lastClosed ? [
                'id' => $lastClosed->id,
                'year' => $lastClosed->year,
                'start_date' => $lastClosed->start_date?->toDateString(),
                'end_date' => $lastClosed->end_date?->toDateString(),
                'status' => $lastClosed->status,
                'closed_at' => $lastClosed->closed_at?->toISOString(),
                'closing' => $this->closingService->closingSummary($lastClosed),
            ] : null,
            'closing_required' => $this->annualClosingGateService->closingRequired($company),
            'annual_closing_only' => true,
            'monthly_closing_reminder' => false,
        ], 'Fiscal year status retrieved successfully');
    }
}
