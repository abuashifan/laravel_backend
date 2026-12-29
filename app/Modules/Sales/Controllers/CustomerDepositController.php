<?php

namespace App\Modules\Sales\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Sales\Models\CustomerDeposit;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Requests\AllocateCustomerDepositRequest;
use App\Modules\Sales\Requests\RefundCustomerDepositRequest;
use App\Modules\Sales\Requests\SalesActionRequest;
use App\Modules\Sales\Requests\StoreCustomerDepositRequest;
use App\Modules\Sales\Requests\UpdateCustomerDepositRequest;
use App\Modules\Sales\Services\CustomerDepositService;
use App\Shared\Api\ApiErrorCode;
use App\Shared\Api\ApiResponse;
use App\Shared\Api\ResolvesAdjacentRecords;
use App\Shared\Permission\PermissionService;
use App\Shared\TransactionLifecycle\DeleteTransactionRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerDepositController extends Controller
{
    use ApiResponse;
    use ResolvesAdjacentRecords;

    public function __construct(private readonly CustomerDepositService $service, private readonly PermissionService $permissionService) {}

    public function adjacent(Request $request): JsonResponse
    {
        return $this->adjacentResponse(CustomerDeposit::query(), $request, 'deposit_number');
    }

    public function index(Request $request): JsonResponse
    {
        return $this->listResponse($this->service->list($request->query()), $request, 'Customer deposits retrieved successfully');
    }

    public function store(StoreCustomerDepositRequest $request): JsonResponse
    {
        return $this->successResponse($this->service->create($request->validated()), 'Customer deposit created successfully', 201);
    }

    public function show(int $id): JsonResponse
    {
        return $this->successResponse($this->service->find($id), 'Customer deposit retrieved successfully');
    }

    public function post(int $id): JsonResponse
    {
        return $this->successResponse($this->service->post(CustomerDeposit::query()->findOrFail($id)), 'Customer deposit posted successfully');
    }

    public function update(UpdateCustomerDepositRequest $request, int $id): JsonResponse
    {
        return $this->successResponse($this->service->update(CustomerDeposit::query()->findOrFail($id), $request->validated()), 'Customer deposit updated successfully');
    }

    public function destroy(DeleteTransactionRequest $request, int $id): JsonResponse
    {
        $this->service->delete(CustomerDeposit::query()->findOrFail($id), $request->validated('reason'));

        return $this->successResponse(null, 'Customer deposit deleted successfully');
    }

    public function void(SalesActionRequest $request, int $id): JsonResponse
    {
        return $this->successResponse($this->service->void(CustomerDeposit::query()->findOrFail($id), $request->validated('reason')), 'Customer deposit voided successfully');
    }

    public function refund(RefundCustomerDepositRequest $request, int $id): JsonResponse
    {
        $data = $request->validated();

        return $this->successResponse($this->service->refund(
            CustomerDeposit::query()->findOrFail($id),
            (float) $data['amount'],
            (string) $data['refund_date'],
            isset($data['cash_bank_account_id']) ? (int) $data['cash_bank_account_id'] : null,
            $data['reason'] ?? null,
        ), 'Customer deposit refunded successfully');
    }

    public function voidRefund(SalesActionRequest $request, int $id, int $refundId): JsonResponse
    {
        return $this->successResponse($this->service->voidRefund(CustomerDeposit::query()->findOrFail($id), $refundId, $request->validated('reason')), 'Customer deposit refund voided successfully');
    }

    public function voidAllocation(SalesActionRequest $request, int $id, int $allocationId): JsonResponse
    {
        return $this->successResponse($this->service->voidAllocation(CustomerDeposit::query()->findOrFail($id), $allocationId, $request->validated('reason')), 'Customer deposit allocation voided successfully');
    }

    public function available(Request $request): JsonResponse
    {
        if (! $this->canAny(['sales.deposits.view', 'sales.receipts.view'])) {
            return $this->errorCodeResponse(ApiErrorCode::PERMISSION_DENIED, 'User does not have permission to view available customer deposits.', [], 403);
        }

        $data = $request->validate([
            'customer_id' => ['required', 'integer'],
            'sales_order_id' => ['nullable', 'integer'],
            'sales_invoice_id' => ['nullable', 'integer'],
        ]);

        $payload = ! empty($data['sales_invoice_id'])
            ? $this->service->availableForInvoice((int) $data['sales_invoice_id'])
            : $this->service->availableForCustomer((int) $data['customer_id'], $data);

        return $this->successResponse($payload, 'Available customer deposits retrieved successfully');
    }

    public function allocateToInvoice(AllocateCustomerDepositRequest $request, int $id, int $invoiceId): JsonResponse
    {
        $data = $request->validated();

        return $this->successResponse($this->service->allocateToInvoice(
            CustomerDeposit::query()->findOrFail($id),
            SalesInvoice::query()->findOrFail($invoiceId),
            $request->allocatedAmount(),
            [
                'allocation_date' => $data['allocation_date'] ?? null,
                'source_context' => $data['source_context'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]
        ), 'Customer deposit allocated successfully');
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
