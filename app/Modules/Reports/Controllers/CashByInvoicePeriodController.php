<?php

namespace App\Modules\Reports\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Reports\Requests\CashByInvoicePeriodRequest;
use App\Modules\Reports\Services\CashByInvoicePeriodService;
use App\Shared\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

class CashByInvoicePeriodController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly CashByInvoicePeriodService $service) {}

    public function index(CashByInvoicePeriodRequest $request): JsonResponse
    {
        return $this->successResponse($this->service->getReport($request->validated()), 'Cash by invoice period retrieved successfully');
    }
}
