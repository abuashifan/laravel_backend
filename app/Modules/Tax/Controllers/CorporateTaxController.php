<?php

namespace App\Modules\Tax\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Tax\Models\TaxPayment;
use App\Modules\Tax\Requests\SaveCorporateTaxRequest;
use App\Modules\Tax\Services\Corporate\CorporateTaxExportService;
use App\Modules\Tax\Services\Corporate\CorporateTaxService;
use App\Shared\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CorporateTaxController extends Controller
{
    use ApiResponse;

    private const PAYMENT_DEFAULTS = ['billing_code' => null, 'ntpn' => null, 'note' => null];

    public function __construct(private readonly CorporateTaxService $service) {}

    public function year(int $year): JsonResponse
    {
        return $this->successResponse($this->service->year($year), 'Corporate income tax retrieved successfully');
    }

    public function export(CorporateTaxExportService $export, int $year): StreamedResponse
    {
        return $export->download($year);
    }

    public function saveYear(SaveCorporateTaxRequest $request, int $year): JsonResponse
    {
        $this->service->saveYear($year, $request->validated() + ['note' => null]);

        return $this->year($year);
    }

    public function saveAccounts(SaveCorporateTaxRequest $request, int $year): JsonResponse
    {
        $this->service->saveAccounts($request->validated('accounts'));

        return $this->year($year);
    }

    public function saveAssets(SaveCorporateTaxRequest $request, int $year): JsonResponse
    {
        $this->service->saveAssets($request->validated('assets'));

        return $this->year($year);
    }

    public function saveLosses(SaveCorporateTaxRequest $request, int $year): JsonResponse
    {
        $this->service->saveLosses($request->validated('losses'));

        return $this->year($year);
    }

    public function saveEntry(SaveCorporateTaxRequest $request, int $year, ?int $entry = null): JsonResponse
    {
        $this->service->saveEntry($year, $request->validated() + ['account_id' => null, 'proof_number' => null], $entry);

        return $this->year($year);
    }

    public function deleteEntry(int $year, int $entry): JsonResponse
    {
        $this->service->deleteEntry($year, $entry);

        return $this->year($year);
    }

    public function post(int $year): JsonResponse
    {
        $this->service->post($year);

        return $this->year($year);
    }

    public function recalculate(int $year): JsonResponse
    {
        $this->service->recalculate($year);

        return $this->year($year);
    }

    public function void(SaveCorporateTaxRequest $request, int $year): JsonResponse
    {
        $this->service->void($year, $request->validated('reason'));

        return $this->year($year);
    }

    public function pay(SaveCorporateTaxRequest $request, int $year): JsonResponse
    {
        $this->service->pay(TaxPayment::PPH_29, "{$year}-12", $request->validated() + self::PAYMENT_DEFAULTS);

        return $this->year($year);
    }

    public function payInstallment(SaveCorporateTaxRequest $request, string $period): JsonResponse
    {
        $this->service->pay(TaxPayment::PPH_25, $period, $request->validated() + self::PAYMENT_DEFAULTS);

        return $this->year((int) substr($period, 0, 4));
    }

    public function voidPayment(SaveCorporateTaxRequest $request, int $payment): JsonResponse
    {
        return $this->year($this->service->voidPayment($payment, $request->validated('reason')));
    }
}
