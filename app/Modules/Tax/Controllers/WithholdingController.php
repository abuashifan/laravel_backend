<?php

namespace App\Modules\Tax\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Tax\Requests\SaveWithholdingRequest;
use App\Modules\Tax\Services\CoretaxSlipExportService;
use App\Modules\Tax\Services\WithholdingReportService;
use App\Modules\Tax\Services\WithholdingService;
use App\Shared\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WithholdingController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly WithholdingReportService $service) {}

    public function options(Request $request, WithholdingService $withholdings): JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'contact_id' => ['nullable', 'integer']]);

        return $this->successResponse($withholdings->options($data['date'], isset($data['contact_id']) ? (int) $data['contact_id'] : null), 'Withholding options retrieved successfully');
    }

    public function year(int $year): JsonResponse
    {
        return $this->successResponse($this->service->year($year), 'Withholding slips retrieved successfully');
    }

    public function coretax(CoretaxSlipExportService $export, string $period): JsonResponse
    {
        return $this->successResponse($export->month($period), 'Coretax withholding file prepared successfully');
    }

    public function saveObject(SaveWithholdingRequest $request, CoretaxSlipExportService $export, int $withholding): JsonResponse
    {
        return $this->coretax($export, $export->saveObject($withholding, $request->validated('tax_object_code')));
    }

    public function saveProof(SaveWithholdingRequest $request, int $withholding): JsonResponse
    {
        return $this->year($this->service->saveProof($withholding, $request->validated()));
    }

    public function pay(SaveWithholdingRequest $request, string $period, string $type): JsonResponse
    {
        $this->service->pay($period, $type, $request->validated() + ['billing_code' => null, 'ntpn' => null, 'note' => null]);

        return $this->year((int) substr($period, 0, 4));
    }

    public function voidPayment(SaveWithholdingRequest $request, int $payment): JsonResponse
    {
        return $this->year($this->service->voidPayment($payment, $request->validated('reason')));
    }
}
