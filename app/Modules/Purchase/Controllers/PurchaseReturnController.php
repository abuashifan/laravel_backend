<?php

namespace App\Modules\Purchase\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Purchase\Models\GoodsReceipt;
use App\Modules\Purchase\Models\PurchaseReturn;
use App\Modules\Purchase\Models\VendorBill;
use App\Modules\Purchase\Requests\PurchaseRequestActionRequest;
use App\Modules\Purchase\Requests\RefundPurchaseReturnRequest;
use App\Modules\Purchase\Requests\StorePurchaseReturnRequest;
use App\Modules\Purchase\Requests\UpdatePurchaseReturnRequest;
use App\Modules\Purchase\Services\PurchaseReturnService;
use App\Shared\Api\ApiResponse;
use App\Shared\Api\ResolvesAdjacentRecords;
use App\Shared\TransactionLifecycle\DeleteTransactionRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PurchaseReturnController extends Controller
{
    use ApiResponse;
    use ResolvesAdjacentRecords;

    public function __construct(private readonly PurchaseReturnService $service) {}

    public function adjacent(Request $request): JsonResponse
    {
        return $this->adjacentResponse(PurchaseReturn::query(), $request, 'return_number');
    }

    public function index(Request $request): JsonResponse
    {
        return $this->listResponse($this->service->list($request->query()), $request, 'Purchase returns retrieved successfully');
    }

    public function store(StorePurchaseReturnRequest $request): JsonResponse
    {
        return $this->successResponse($this->service->create($request->validated()), 'Purchase return created successfully', 201);
    }

    public function show(int $id): JsonResponse
    {
        return $this->successResponse($this->service->find($id), 'Purchase return retrieved successfully');
    }

    public function update(UpdatePurchaseReturnRequest $request, int $id): JsonResponse
    {
        return $this->successResponse($this->service->update(PurchaseReturn::query()->findOrFail($id), $request->validated()), 'Purchase return updated successfully');
    }

    public function createFromVendorBill(Request $request, int $billId): JsonResponse
    {
        return $this->successResponse($this->service->createFromVendorBill(VendorBill::query()->findOrFail($billId), $request->all()), 'Purchase return created from vendor bill successfully', 201);
    }

    public function createFromGoodsReceipt(Request $request, int $goodsReceiptId): JsonResponse
    {
        return $this->successResponse($this->service->createFromGoodsReceipt(GoodsReceipt::query()->findOrFail($goodsReceiptId), $request->all()), 'Purchase return created from goods receipt successfully', 201);
    }

    public function approve(int $id): JsonResponse
    {
        return $this->successResponse($this->service->approve(PurchaseReturn::query()->findOrFail($id)), 'Purchase return approved successfully');
    }

    public function post(int $id): JsonResponse
    {
        return $this->successResponse($this->service->post(PurchaseReturn::query()->findOrFail($id)), 'Purchase return posted successfully');
    }

    public function destroy(DeleteTransactionRequest $request, int $id): JsonResponse
    {
        $this->service->delete(PurchaseReturn::query()->findOrFail($id), $request->validated('reason'));

        return $this->successResponse(null, 'Purchase return deleted successfully');
    }

    public function void(PurchaseRequestActionRequest $request, int $id): JsonResponse
    {
        return $this->successResponse($this->service->void(PurchaseReturn::query()->findOrFail($id), $request->validated('reason')), 'Purchase return voided successfully');
    }

    public function refund(RefundPurchaseReturnRequest $request, int $id): JsonResponse
    {
        return $this->successResponse($this->service->refund(PurchaseReturn::query()->findOrFail($id), $request->validated()), 'Purchase return refund recorded successfully', 201);
    }

    public function voidRefund(PurchaseRequestActionRequest $request, int $id, int $refundId): JsonResponse
    {
        return $this->successResponse($this->service->voidRefund(PurchaseReturn::query()->findOrFail($id), $refundId, $request->validated('reason')), 'Purchase return refund voided successfully');
    }
}
