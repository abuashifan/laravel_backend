<?php

namespace App\Modules\Purchase\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Purchase\Services\APAgingService;
use App\Modules\Purchase\Services\APReconciliationService;
use App\Modules\Purchase\Services\APSubsidiaryLedgerService;
use App\Modules\Reports\Requests\InvoiceSettlementSummaryRequest;
use App\Modules\Reports\Services\InvoiceSettlementSummaryService;
use App\Shared\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccountsPayableController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly APSubsidiaryLedgerService $ledgerService,
        private readonly APAgingService $agingService,
        private readonly APReconciliationService $reconciliationService,
        private readonly InvoiceSettlementSummaryService $settlementSummaryService,
    ) {}

    public function vendorSummary(Request $request): JsonResponse
    {
        return $this->successResponse($this->ledgerService->vendorSummary($request->query()), 'AP vendor summary retrieved successfully');
    }

    public function vendorLedger(Request $request, int $vendorId): JsonResponse
    {
        return $this->successResponse($this->ledgerService->ledgerByVendor($vendorId, $request->query()), 'AP vendor ledger retrieved successfully');
    }

    public function billLedger(Request $request, int $billId): JsonResponse
    {
        return $this->successResponse($this->ledgerService->ledgerByBill($billId, $request->only(['start_date', 'end_date'])), 'AP bill ledger retrieved successfully');
    }

    public function vendorBillHistory(Request $request, int $vendorId): JsonResponse
    {
        return $this->successResponse($this->ledgerService->billHistoryByVendor($vendorId, $request->only(['start_date', 'end_date'])), 'AP bill history retrieved successfully');
    }

    public function openBills(Request $request): JsonResponse
    {
        return $this->successResponse($this->ledgerService->openBills($request->query()), 'Open vendor bills retrieved successfully');
    }

    public function aging(Request $request): JsonResponse
    {
        return $this->successResponse($this->agingService->aging($request->query()), 'AP aging retrieved successfully');
    }

    public function reconciliation(Request $request): JsonResponse
    {
        return $this->successResponse($this->reconciliationService->compareSubsidiaryToGL($request->query()), 'AP reconciliation retrieved successfully');
    }

    public function settlementSummary(InvoiceSettlementSummaryRequest $request): JsonResponse
    {
        return $this->successResponse(
            $this->settlementSummaryService->getSummary($request->validated() + ['type' => InvoiceSettlementSummaryService::TYPE_PURCHASE]),
            'AP settlement summary retrieved successfully',
        );
    }
}
