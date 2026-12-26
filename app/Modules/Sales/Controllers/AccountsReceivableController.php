<?php

namespace App\Modules\Sales\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Reports\Requests\InvoiceSettlementSummaryRequest;
use App\Modules\Reports\Services\InvoiceSettlementSummaryService;
use App\Modules\Sales\Services\ARAgingService;
use App\Modules\Sales\Services\ARReconciliationService;
use App\Modules\Sales\Services\ARSubsidiaryLedgerService;
use App\Shared\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccountsReceivableController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly ARSubsidiaryLedgerService $ledgerService,
        private readonly ARAgingService $agingService,
        private readonly ARReconciliationService $reconciliationService,
        private readonly InvoiceSettlementSummaryService $settlementSummaryService,
    ) {}

    public function customerSummary(Request $request): JsonResponse
    {
        return $this->successResponse($this->ledgerService->customerSummary($request->query()), 'AR customer summary retrieved successfully');
    }

    public function customerLedger(Request $request, int $customerId): JsonResponse
    {
        return $this->successResponse($this->ledgerService->ledgerByCustomer($customerId, $request->query()), 'AR customer ledger retrieved successfully');
    }

    public function invoiceLedger(int $invoiceId): JsonResponse
    {
        return $this->successResponse($this->ledgerService->ledgerByInvoice($invoiceId, request()->only(['start_date', 'end_date'])), 'AR invoice ledger retrieved successfully');
    }

    public function customerInvoiceHistory(Request $request, int $customerId): JsonResponse
    {
        return $this->successResponse($this->ledgerService->invoiceHistoryByCustomer($customerId, $request->only(['start_date', 'end_date'])), 'AR invoice history retrieved successfully');
    }

    public function openInvoices(Request $request): JsonResponse
    {
        return $this->successResponse($this->ledgerService->openInvoices($request->query()), 'Open invoices retrieved successfully');
    }

    public function aging(Request $request): JsonResponse
    {
        return $this->successResponse($this->agingService->aging($request->query()), 'AR aging retrieved successfully');
    }

    public function reconciliation(Request $request): JsonResponse
    {
        return $this->successResponse($this->reconciliationService->compareSubsidiaryToGL($request->query()), 'AR reconciliation retrieved successfully');
    }

    public function settlementSummary(InvoiceSettlementSummaryRequest $request): JsonResponse
    {
        return $this->successResponse(
            $this->settlementSummaryService->getSummary($request->validated() + ['type' => InvoiceSettlementSummaryService::TYPE_SALES]),
            'AR settlement summary retrieved successfully',
        );
    }
}
