<?php

namespace App\Modules\Tax\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Tax\Requests\SaveUmkmRequest;
use App\Modules\Tax\Services\UmkmTaxService;
use App\Modules\Tax\Services\UmkmTurnoverService;
use App\Shared\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UmkmTaxController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly UmkmTaxService $service) {}

    public function year(int $year): JsonResponse
    {
        return $this->successResponse($this->service->year($year), 'UMKM income tax retrieved successfully');
    }

    public function saveYear(SaveUmkmRequest $request, int $year): JsonResponse
    {
        $this->service->saveYear($year, $request->validated());

        return $this->year($year);
    }

    public function saveAccounts(SaveUmkmRequest $request): JsonResponse
    {
        $this->service->saveAccounts($request->validated('accounts'));

        return $this->successResponse(null, 'Revenue account treatment saved successfully');
    }

    public function settle(SaveUmkmRequest $request, int $year): JsonResponse
    {
        $this->service->settle($year, $request->validated('months'));

        return $this->year($year);
    }

    public function month(string $period): JsonResponse
    {
        return $this->successResponse($this->service->month($period), 'UMKM income tax retrieved successfully');
    }

    public function transactions(Request $request, UmkmTurnoverService $turnover, string $period): JsonResponse
    {
        $data = $request->validate(['line' => ['required', Rule::in(UmkmTurnoverService::LINES)], 'account_id' => ['required', 'integer']]);

        return $this->successResponse($turnover->transactions($period, $data['line'], (int) $data['account_id']), 'Transactions retrieved successfully');
    }

    public function saveMonth(SaveUmkmRequest $request, string $period): JsonResponse
    {
        $this->service->saveMonth($period, $request->validated() + ['note' => null]);

        return $this->month($period);
    }

    public function post(string $period): JsonResponse
    {
        $this->service->post($period);

        return $this->month($period);
    }

    public function recalculate(string $period): JsonResponse
    {
        $this->service->recalculate($period);

        return $this->month($period);
    }

    public function void(SaveUmkmRequest $request, string $period): JsonResponse
    {
        $this->service->void($period, $request->validated('reason'));

        return $this->month($period);
    }

    public function pay(SaveUmkmRequest $request, string $period): JsonResponse
    {
        $this->service->pay($period, $request->validated() + ['billing_code' => null, 'ntpn' => null, 'note' => null]);

        return $this->month($period);
    }

    public function voidPayment(SaveUmkmRequest $request, int $payment): JsonResponse
    {
        return $this->month($this->service->voidPayment($payment, $request->validated('reason')));
    }
}
