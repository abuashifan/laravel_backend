<?php

namespace App\Modules\Reports\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Reports\Requests\CashFlowDirectRequest;
use App\Modules\Reports\Services\AccrualToCashBridgeService;
use App\Modules\Reports\Services\CashBasisIncomeService;
use App\Shared\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

class CashBasisController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly CashBasisIncomeService $income,
        private readonly AccrualToCashBridgeService $bridge,
    ) {}

    public function income(CashFlowDirectRequest $request): JsonResponse
    {
        return $this->successResponse($this->income->getCashBasisReport($request->validated()), 'Cash-basis income retrieved successfully');
    }

    public function bridge(CashFlowDirectRequest $request): JsonResponse
    {
        return $this->successResponse($this->bridge->getBridge($request->validated()), 'Accrual-to-cash bridge retrieved successfully');
    }
}
