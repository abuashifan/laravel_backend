<?php

namespace App\Modules\Purchase\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Purchase\Models\VendorBill;
use App\Modules\Purchase\Models\VendorDeposit;
use App\Modules\Purchase\Requests\AllocateVendorDepositRequest;
use App\Modules\Purchase\Requests\PurchaseRequestActionRequest;
use App\Modules\Purchase\Requests\RefundVendorDepositRequest;
use App\Modules\Purchase\Requests\StoreVendorDepositRequest;
use App\Modules\Purchase\Requests\UpdateVendorDepositRequest;
use App\Modules\Purchase\Services\VendorDepositService;
use App\Shared\Api\ApiErrorCode;
use App\Shared\Api\ApiResponse;
use App\Shared\Api\ResolvesAdjacentRecords;
use App\Shared\Permission\PermissionService;
use App\Shared\TransactionLifecycle\DeleteTransactionRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VendorDepositController extends Controller
{
    use ApiResponse;
    use ResolvesAdjacentRecords;

    public function __construct(private readonly VendorDepositService $service, private readonly PermissionService $permissionService) {}

    public function adjacent(Request $request): JsonResponse
    {
        return $this->adjacentResponse(VendorDeposit::query(), $request, 'deposit_number');
    }

    public function index(Request $request): JsonResponse
    {
        return $this->listResponse($this->service->list($request->query()), $request, 'Vendor deposits retrieved successfully');
    }

    public function store(StoreVendorDepositRequest $request): JsonResponse
    {
        return $this->successResponse($this->service->create($request->validated()), 'Vendor deposit created successfully', 201);
    }

    public function show(int $id): JsonResponse
    {
        return $this->successResponse($this->service->find($id), 'Vendor deposit retrieved successfully');
    }

    public function post(int $id): JsonResponse
    {
        return $this->successResponse($this->service->post(VendorDeposit::query()->findOrFail($id)), 'Vendor deposit posted successfully');
    }

    public function update(UpdateVendorDepositRequest $request, int $id): JsonResponse
    {
        return $this->successResponse($this->service->update(VendorDeposit::query()->findOrFail($id), $request->validated()), 'Vendor deposit updated successfully');
    }

    public function destroy(DeleteTransactionRequest $request, int $id): JsonResponse
    {
        $this->service->delete(VendorDeposit::query()->findOrFail($id), $request->validated('reason'));

        return $this->successResponse(null, 'Vendor deposit deleted successfully');
    }

    public function void(PurchaseRequestActionRequest $request, int $id): JsonResponse
    {
        return $this->successResponse($this->service->void(VendorDeposit::query()->findOrFail($id), $request->validated('reason')), 'Vendor deposit voided successfully');
    }

    public function refund(RefundVendorDepositRequest $request, int $id): JsonResponse
    {
        $data = $request->validated();

        return $this->successResponse($this->service->refund(
            VendorDeposit::query()->findOrFail($id),
            (float) $data['amount'],
            (string) $data['refund_date'],
            isset($data['cash_bank_account_id']) ? (int) $data['cash_bank_account_id'] : null,
            $data['reason'] ?? null,
        ), 'Vendor deposit refunded successfully');
    }

    public function voidRefund(PurchaseRequestActionRequest $request, int $id, int $refundId): JsonResponse
    {
        return $this->successResponse($this->service->voidRefund(VendorDeposit::query()->findOrFail($id), $refundId, $request->validated('reason')), 'Vendor deposit refund voided successfully');
    }

    public function voidAllocation(PurchaseRequestActionRequest $request, int $id, int $allocationId): JsonResponse
    {
        return $this->successResponse($this->service->voidAllocation(VendorDeposit::query()->findOrFail($id), $allocationId, $request->validated('reason')), 'Vendor deposit allocation voided successfully');
    }

    public function available(Request $request): JsonResponse
    {
        if (! $this->canAny(['purchase.deposits.view', 'purchase.payments.view'])) {
            return $this->errorCodeResponse(ApiErrorCode::PERMISSION_DENIED, 'User does not have permission to view available vendor deposits.', [], 403);
        }

        $data = $request->validate([
            'vendor_id' => ['required', 'integer'],
            'purchase_order_id' => ['nullable', 'integer'],
            'vendor_bill_id' => ['nullable', 'integer'],
        ]);

        $payload = ! empty($data['vendor_bill_id'])
            ? $this->service->availableForBill((int) $data['vendor_bill_id'])
            : $this->service->availableForVendor((int) $data['vendor_id'], $data);

        return $this->successResponse($payload, 'Available vendor deposits retrieved successfully');
    }

    public function allocateToBill(AllocateVendorDepositRequest $request, int $id, int $billId): JsonResponse
    {
        $data = $request->validated();

        return $this->successResponse($this->service->allocateToBill(
            VendorDeposit::query()->findOrFail($id),
            VendorBill::query()->findOrFail($billId),
            $request->allocatedAmount(),
            [
                'allocation_date' => $data['allocation_date'] ?? null,
                'source_context' => $data['source_context'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]
        ), 'Vendor deposit allocated successfully');
    }

    private function canAny(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->permissionService->can($permission)) {
                return true;
            }
        }

        return false;
    }
}
