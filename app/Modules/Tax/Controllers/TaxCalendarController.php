<?php

namespace App\Modules\Tax\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Tax\Services\TaxCalendarService;
use App\Shared\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaxCalendarController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly TaxCalendarService $service) {}

    public function year(int $year): JsonResponse
    {
        return $this->successResponse($this->service->year($year), 'Tax calendar retrieved successfully');
    }

    public function reminders(): JsonResponse
    {
        return $this->successResponse($this->service->reminders(), 'Tax reminders retrieved successfully');
    }

    public function saveFiling(Request $request, string $kind, string $period): JsonResponse
    {
        $data = $request->validate([
            'filed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'receipt_number' => ['present', 'nullable', 'string', 'max:60'],
            'note' => ['present', 'nullable', 'string', 'max:500'],
        ], [], ['filed_on' => 'tanggal lapor', 'receipt_number' => 'nomor bukti lapor', 'note' => 'catatan']);

        return $this->year($this->service->saveFiling($kind, $period, $data));
    }

    public function removeFiling(string $kind, string $period): JsonResponse
    {
        return $this->year($this->service->removeFiling($kind, $period));
    }
}
