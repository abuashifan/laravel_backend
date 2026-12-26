<?php

namespace App\Modules\Reports\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Reports\Requests\InvoiceSettlementSummaryRequest;
use App\Modules\Reports\Services\InvoiceSettlementSummaryService;
use App\Shared\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

class InvoiceSettlementSummaryController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly InvoiceSettlementSummaryService $service) {}

    public function sales(InvoiceSettlementSummaryRequest $request): JsonResponse
    {
        return $this->successResponse(
            $this->service->getSummary($request->validated() + ['type' => InvoiceSettlementSummaryService::TYPE_SALES]),
            'AR settlement summary retrieved successfully',
        );
    }

    public function purchase(InvoiceSettlementSummaryRequest $request): JsonResponse
    {
        return $this->successResponse(
            $this->service->getSummary($request->validated() + ['type' => InvoiceSettlementSummaryService::TYPE_PURCHASE]),
            'AP settlement summary retrieved successfully',
        );
    }
}
