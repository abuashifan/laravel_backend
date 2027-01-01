<?php

namespace App\Modules\Tax\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Tax\Requests\SavePayrollRequest;
use App\Modules\Tax\Services\Payroll\PayrollEmployeeService;
use App\Modules\Tax\Services\Payroll\PayrollService;
use App\Modules\Tax\Services\Payroll\PayrollSpreadsheetService;
use App\Shared\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PayrollTaxController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly PayrollService $service) {}

    public function year(int $year): JsonResponse
    {
        return $this->successResponse($this->service->year($year), 'Payroll tax retrieved successfully');
    }

    public function export(PayrollSpreadsheetService $sheets, int $year): StreamedResponse
    {
        return $sheets->year($year);
    }

    public function saveEmployee(SavePayrollRequest $request, PayrollEmployeeService $employees, int $year, ?int $employee = null): JsonResponse
    {
        $employees->save($year, $request->validated() + ['name' => null], $employee);

        return $this->year($year);
    }

    public function deleteEmployee(PayrollEmployeeService $employees, int $year, int $employee): JsonResponse
    {
        $employees->delete($employee);

        return $this->year($year);
    }

    public function month(string $period): JsonResponse
    {
        return $this->successResponse($this->service->month($period), 'Payroll tax month retrieved successfully');
    }

    public function template(PayrollSpreadsheetService $sheets, string $period): StreamedResponse
    {
        return $sheets->template($period);
    }

    public function import(SavePayrollRequest $request, PayrollSpreadsheetService $sheets, string $period): JsonResponse
    {
        $this->service->importLines($period, $sheets->read($period, $request->file('file')));

        return $this->month($period);
    }

    public function copy(string $period): JsonResponse
    {
        $this->service->copyPrevious($period);

        return $this->month($period);
    }

    public function saveLine(SavePayrollRequest $request, string $period, int $employee): JsonResponse
    {
        $this->service->saveLine($period, $employee, $request->validated());

        return $this->month($period);
    }

    public function deleteLine(string $period, int $employee): JsonResponse
    {
        $this->service->deleteLine($period, $employee);

        return $this->month($period);
    }

    public function post(SavePayrollRequest $request, string $period): JsonResponse
    {
        $this->service->post($period, $request->validated() + ['credit_account_id' => null, 'journal_date' => null]);

        return $this->month($period);
    }

    public function void(SavePayrollRequest $request, string $period): JsonResponse
    {
        $this->service->void($period, $request->validated('reason'));

        return $this->month($period);
    }

    public function pay(SavePayrollRequest $request, string $period): JsonResponse
    {
        $this->service->pay($period, $request->validated() + ['billing_code' => null, 'ntpn' => null, 'note' => null]);

        return $this->month($period);
    }

    public function voidPayment(SavePayrollRequest $request, int $payment): JsonResponse
    {
        return $this->month($this->service->voidPayment($payment, $request->validated('reason')));
    }
}
