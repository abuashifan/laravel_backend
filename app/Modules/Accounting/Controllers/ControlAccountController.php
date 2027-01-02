<?php

namespace App\Modules\Accounting\Controllers;

use App\Modules\Accounting\Support\ControlAccounts;
use App\Modules\Purchase\Models\VendorBill;
use App\Modules\Sales\Models\SalesInvoice;
use App\Shared\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Bahan isian kolom pemasok/pelanggan dan fakturnya di Jurnal Umum, Pembayaran Lainnya, dan Penerimaan Lainnya. */
class ControlAccountController extends Controller
{
    use ApiResponse;

    public function index(): JsonResponse
    {
        return $this->successResponse([
            'payable' => ControlAccounts::ids(ControlAccounts::PAYABLE),
            'receivable' => ControlAccounts::ids(ControlAccounts::RECEIVABLE),
        ]);
    }

    /** Tagihan atau faktur yang masih bersisa untuk satu kontak, terlama dulu. */
    public function openDocuments(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:payable,receivable'],
            'contact_id' => ['required', 'integer'],
            'account_id' => ['nullable', 'integer'],
        ]);
        [$model, $party, $account, $number, $date] = $data['type'] === ControlAccounts::PAYABLE
            ? [VendorBill::class, 'vendor_id', 'ap_account_id', 'bill_number', 'bill_date']
            : [SalesInvoice::class, 'customer_id', 'ar_account_id', 'invoice_number', 'invoice_date'];

        $rows = $model::query()
            ->whereIn('status', ['posted', 'partially_paid'])
            ->where($party, (int) $data['contact_id'])
            ->where('balance_due', '>', 0)
            ->when($data['account_id'] ?? null, fn ($query, $id) => $query->where(fn ($match) => $match->whereNull($account)->orWhere($account, (int) $id)))
            ->orderBy($date)->orderBy('id')
            ->get(['id', $number, $date, 'due_date', 'balance_due'])
            ->map(fn ($row): array => [
                'id' => (int) $row->id, 'number' => $row->{$number}, 'date' => $row->{$date}?->toDateString(),
                'due_date' => $row->due_date?->toDateString(), 'balance_due' => (float) $row->balance_due,
            ]);

        return $this->successResponse($rows->all());
    }
}
