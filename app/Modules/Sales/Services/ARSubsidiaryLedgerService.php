<?php

namespace App\Modules\Sales\Services;

use App\Modules\Accounting\Models\JournalSettlement;
use App\Modules\Sales\Models\CustomerDeposit;
use App\Modules\Sales\Models\CustomerDepositAllocation;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesReceipt;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Sales\Models\SalesReturnRefund;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class ARSubsidiaryLedgerService
{
    public function ledgerByCustomer(int $customerId, array $filters = []): array
    {
        $filters['customer_id'] = $customerId;
        $opening = $this->openingBalance($filters);

        return [
            'customer_id' => $customerId,
            'opening_balance' => $opening,
            'movements' => $this->calculateRunningBalance($this->movements($filters), $opening),
        ];
    }

    public function ledgerByInvoice(int $invoiceId, array $filters = []): array
    {
        $filters = ['invoice_id' => $invoiceId] + $filters;
        $opening = $this->openingBalance($filters);

        $invoice = SalesInvoice::query()->with('customer')->find($invoiceId);

        return [
            'invoice_id' => $invoiceId,
            'invoice_number' => $invoice?->invoice_number,
            'customer_name' => $invoice?->customer?->name,
            'opening_balance' => $opening,
            'movements' => $this->calculateRunningBalance($this->movements($filters), $opening),
        ];
    }

    /**
     * Riwayat piutang satu pelanggan dikelompokkan per faktur. Dengan filter tanggal, tiap faktur
     * membawa saldo awal (sisa sebelum periode) lalu mutasi di dalam periode. Faktur yang sudah
     * lunas sebelum periode dan tidak bergerak di dalamnya tidak ditampilkan.
     */
    public function invoiceHistoryByCustomer(int $customerId, array $filters = []): array
    {
        $start = $filters['start_date'] ?? null;
        $end = $this->endDate($filters);
        $rows = collect($this->movements(array_filter(['customer_id' => $customerId, 'end_date' => $end])));
        $invoices = SalesInvoice::query()
            ->whereIn('id', $rows->pluck('invoice_id')->filter()->unique()->values()->all())
            ->get()
            ->keyBy('id');

        $groups = $rows
            ->groupBy(fn (array $row): int => (int) ($row['invoice_id'] ?? 0))
            ->map(function (Collection $group, int $invoiceId) use ($start, $invoices): ?array {
                $before = $start ? $group->filter(fn (array $row): bool => $row['date'] < $start) : collect();
                $inPeriod = $start ? $group->filter(fn (array $row): bool => $row['date'] >= $start)->values() : $group->values();
                $opening = $this->netAmount($before);
                if ($inPeriod->isEmpty() && abs($opening) < 0.005) {
                    return null;
                }

                $movements = $this->calculateRunningBalance($inPeriod->all(), $opening);
                $payments = $inPeriod->whereIn('document_type', ['sales_receipt', 'customer_deposit_allocation', 'journal_settlement']);
                $invoice = $invoices->get($invoiceId);

                return [
                    'invoice_id' => $invoice?->id,
                    'invoice_number' => $invoice?->invoice_number,
                    'invoice_date' => optional($invoice?->invoice_date)->toDateString(),
                    'due_date' => optional($invoice?->due_date)->toDateString(),
                    'status' => $invoice?->status,
                    'grand_total' => round((float) ($invoice?->grand_total ?? 0), 2),
                    'opening_balance' => $opening,
                    'invoiced_amount' => round((float) $inPeriod->whereIn('document_type', ['sales_invoice', 'journal_invoice'])->sum('debit'), 2),
                    'payment_count' => $payments->count(),
                    'paid_amount' => round((float) $payments->sum('credit'), 2),
                    'returned_amount' => round((float) $inPeriod->where('document_type', 'sales_return')->sum('credit'), 2),
                    'refunded_amount' => round((float) $inPeriod->where('document_type', 'sales_return_refund')->sum('debit'), 2),
                    'closing_balance' => $movements === [] ? $opening : end($movements)['balance'],
                    'last_payment_date' => $payments->max('date'),
                    'movements' => $movements,
                ];
            })
            ->filter()
            ->sortBy(fn (array $row): string => ($row['invoice_id'] === null ? '9' : '0').($row['invoice_date'] ?? '').'-'.str_pad((string) $row['invoice_id'], 12, '0', STR_PAD_LEFT))
            ->values();

        $sum = fn (string $key): float => round((float) $groups->sum($key), 2);

        return [
            'customer_id' => $customerId,
            'customer_name' => $rows->first()['customer_name'] ?? null,
            'start_date' => $start,
            'end_date' => $end,
            'totals' => [
                'invoice_count' => $groups->whereNotNull('invoice_id')->count(),
                'opening_balance' => $sum('opening_balance'),
                'invoiced_amount' => $sum('invoiced_amount'),
                'payment_count' => (int) $groups->sum('payment_count'),
                'paid_amount' => $sum('paid_amount'),
                'returned_amount' => $sum('returned_amount'),
                'refunded_amount' => $sum('refunded_amount'),
                'closing_balance' => $sum('closing_balance'),
            ],
            'invoices' => $groups->all(),
        ];
    }

    public function customerSummary(array $filters = []): array
    {
        $rows = collect($this->movements($filters));
        $unappliedByCustomer = $this->unappliedDepositTotals($rows->pluck('customer_id')->filter()->unique()->map(fn ($id) => (int) $id)->values()->all());

        return $rows
            ->groupBy('customer_id')
            ->map(function (Collection $rows) use ($unappliedByCustomer): array {
                $last = $rows->last();
                $officialBalance = round((float) $rows->sum('debit') - (float) $rows->sum('credit'), 2);
                $unappliedDeposit = round((float) ($unappliedByCustomer[(int) $last['customer_id']] ?? 0), 2);
                $accounts = $rows
                    ->filter(fn (array $row): bool => ! empty($row['ar_account_id']))
                    ->map(fn (array $row): array => [
                        'account_id' => $row['ar_account_id'],
                        'account_code' => $row['ar_account_code'],
                        'account_name' => $row['ar_account_name'],
                    ])
                    ->unique('account_id')
                    ->values()
                    ->all();

                return [
                    'customer_id' => $last['customer_id'],
                    'customer_name' => $last['customer_name'],
                    'debit' => round((float) $rows->sum('debit'), 2),
                    'credit' => round((float) $rows->sum('credit'), 2),
                    'balance' => $officialBalance,
                    'gross_ar_outstanding' => $officialBalance,
                    'official_ar_balance' => $officialBalance,
                    'unapplied_deposit_total' => $unappliedDeposit,
                    'net_customer_exposure' => round($officialBalance - $unappliedDeposit, 2),
                    'ar_accounts' => $accounts,
                ];
            })
            ->values()
            ->all();
    }

    public function openInvoices(array $filters = [], ?CarbonImmutable $asOf = null): array
    {
        $cutoffExclusive = $asOf?->addDay()->toDateString();
        $historicalStatus = null;
        $laterMovements = collect();
        if ($cutoffExclusive !== null) {
            $historicalStatus = $filters['status'] ?? null;
            unset($filters['end_date'], $filters['as_of_date'], $filters['status']);
            $laterFilters = array_intersect_key($filters, array_flip(['customer_id', 'invoice_id']));
            $laterFilters['start_date'] = $cutoffExclusive;
            $laterMovements = collect($this->receiptMovements($laterFilters))
                ->merge($this->depositAllocationMovements($laterFilters))
                ->merge($this->returnMovements($laterFilters))
                ->merge($this->journalSettlementMovements($laterFilters))
                ->groupBy('invoice_id');
        }

        return $this->invoiceBaseQuery($filters)
            ->with('arAccount')
            ->when($cutoffExclusive, fn ($query, $date) => $query->where('invoice_date', '<', $date))
            ->when($asOf === null, fn ($query) => $query->where('balance_due', '>', 0))
            ->orderBy('due_date')
            ->orderBy('invoice_date')
            ->get()
            ->map(fn (SalesInvoice $invoice): array => [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'invoice_date' => optional($invoice->invoice_date)->toDateString(),
                'due_date' => optional($invoice->due_date)->toDateString(),
                'customer_id' => $invoice->customer_id,
                'customer_name' => $invoice->customer?->name,
                'ar_account_id' => $invoice->ar_account_id,
                'ar_account_code' => $invoice->arAccount?->account_code,
                'ar_account_name' => $invoice->arAccount?->account_name,
                'grand_total' => (float) $invoice->grand_total,
                'tax_base' => round((float) $invoice->grand_total - (float) $invoice->tax_total, 2),
                'paid_amount' => (float) $invoice->paid_amount,
                'settlement_discount_amount' => (float) $invoice->settlement_discount_amount,
                'withheld_amount' => (float) $invoice->withheld_amount,
                'returned_amount' => (float) $invoice->returned_amount,
                'balance_due' => (float) $invoice->balance_due,
                'status' => $invoice->status,
            ])
            ->map(function (array $row) use ($laterMovements): array {
                $movements = $laterMovements->get($row['invoice_id']);
                if ($movements === null) {
                    return $row;
                }

                // Rewind later allocations against the stored totals, including balances imported without payment history.
                $payments = $movements->where('document_type', 'sales_receipt');
                $laterDeposits = (float) $movements->where('document_type', 'customer_deposit_allocation')->sum('credit');
                $laterJournals = (float) $movements->where('document_type', 'journal_settlement')->sum('credit');
                $laterReturns = (float) $movements->where('document_type', 'sales_return')->sum('credit');
                $row['paid_amount'] = max(0, round($row['paid_amount'] - $laterDeposits - $laterJournals - (float) $payments->sum('cash_amount'), 2));
                $row['settlement_discount_amount'] = max(0, round($row['settlement_discount_amount'] - (float) $payments->sum('settlement_discount_amount'), 2));
                $row['withheld_amount'] = max(0, round($row['withheld_amount'] - (float) $payments->sum('withheld_amount'), 2));
                $row['returned_amount'] = max(0, round($row['returned_amount'] - $laterReturns, 2));
                $row['balance_due'] = max(0, round($row['grand_total'] - $row['paid_amount'] - $row['settlement_discount_amount'] - $row['withheld_amount'] - $row['returned_amount'], 2));
                if ($row['balance_due'] > 0) {
                    $row['status'] = $row['paid_amount'] > 0 ? 'partially_paid' : 'posted';
                }

                return $row;
            })
            ->filter(fn (array $row) => $row['balance_due'] > 0 && (! $historicalStatus || $row['status'] === $historicalStatus))
            ->values()
            ->all();
    }

    public function movements(array $filters = []): array
    {
        $movements = collect()
            ->merge($this->invoiceMovements($filters))
            ->merge($this->receiptMovements($filters))
            ->merge($this->depositAllocationMovements($filters))
            ->merge($this->returnMovements($filters))
            ->merge($this->journalSettlementMovements($filters))
            ->merge($this->returnRefundMovements($filters));

        return $movements
            ->sortBy(fn (array $row): string => $row['date'].'-'.$this->movementSortOrder($row['document_type']).'-'.str_pad((string) $row['document_id'], 12, '0', STR_PAD_LEFT))
            ->values()
            ->all();
    }

    public function calculateRunningBalance(array $movements, float $openingBalance = 0.0): array
    {
        $balance = round($openingBalance, 2);

        return array_map(function (array $movement) use (&$balance): array {
            $balance = round($balance + (float) $movement['debit'] - (float) $movement['credit'], 2);
            $movement['balance'] = $balance;

            return $movement;
        }, $movements);
    }

    private function invoiceMovements(array $filters): array
    {
        return $this->invoiceBaseQuery($filters)
            ->with('arAccount')
            ->get()
            ->map(fn (SalesInvoice $invoice): array => $this->movement(
                optional($invoice->invoice_date)->toDateString(),
                $invoice->customer_id,
                $invoice->customer?->name,
                $invoice->from_journal ? 'journal_invoice' : 'sales_invoice',
                $invoice->id,
                $invoice->invoice_number,
                $invoice->from_journal ? trim('Piutang dari jurnal. '.$invoice->notes) : 'Sales invoice '.$invoice->invoice_number,
                (float) $invoice->grand_total,
                0.0,
                $invoice->from_journal ? (string) $invoice->source_type : 'sales_invoice',
                $invoice->from_journal ? (int) $invoice->source_id : $invoice->id,
                $invoice->ar_account_id,
                $invoice->arAccount?->account_code,
                $invoice->arAccount?->account_name,
            ) + ['invoice_id' => $invoice->id])
            ->all();
    }

    private function receiptMovements(array $filters): array
    {
        $filterId = $filters['invoice_id'] ?? null;

        return SalesReceipt::query()
            ->with('customer', 'salesInvoice.arAccount', 'lines.salesInvoice.arAccount')
            ->where('status', 'posted')
            ->whereNotNull('posted_at')
            ->when($filters['customer_id'] ?? null, fn ($query, $id) => $query->where('customer_id', $id))
            ->when($filterId, fn ($query, $id) => $query->where(fn ($match) => $match
                ->whereHas('lines', fn ($lines) => $lines->where('sales_invoice_id', $id))
                ->orWhere(fn ($legacy) => $legacy->whereDoesntHave('lines')->where('sales_invoice_id', $id))))
            ->when($filters['start_date'] ?? null, fn ($query, $date) => $query->where('receipt_date', '>=', $date))
            ->when($this->endBefore($filters), fn ($query, $date) => $query->where('receipt_date', '<', $date))
            ->get()
            ->flatMap(function (SalesReceipt $receipt) use ($filterId) {
                $allocations = $receipt->lines->isEmpty()
                    ? collect([['document' => $receipt->salesInvoice, 'cash' => (float) $receipt->amount, 'discount' => 0.0, 'withheld' => 0.0]])
                    : $receipt->lines
                        ->filter(fn ($line) => $filterId === null || (int) $line->sales_invoice_id === (int) $filterId)
                        ->groupBy('sales_invoice_id')
                        ->map(fn (Collection $lines) => [
                            'document' => $lines->first()->salesInvoice,
                            'cash' => (float) $lines->sum('amount'),
                            'discount' => (float) $lines->sum('settlement_discount_amount'),
                            'withheld' => (float) $lines->sum('withholding_amount'),
                        ])->values();

                return $allocations->map(function (array $allocation) use ($receipt) {
                    $document = $allocation['document'];
                    $applied = $allocation['cash'] + $allocation['discount'] + $allocation['withheld'];
                    $description = 'Penerimaan '.$receipt->receipt_number;
                    if ($document?->invoice_number) {
                        $description .= ' untuk '.$document->invoice_number;
                    }
                    if ($allocation['discount'] > 0) {
                        $description .= ' (termasuk potongan pelunasan)';
                    }
                    if ($allocation['withheld'] > 0) {
                        $description .= ' (termasuk PPh dipotong pelanggan)';
                    }

                    return $this->movement(
                        optional($receipt->receipt_date)->toDateString(),
                        $receipt->customer_id,
                        $receipt->customer?->name,
                        'sales_receipt',
                        $receipt->id,
                        $receipt->receipt_number,
                        $description,
                        0.0,
                        $applied,
                        'sales_receipt',
                        $receipt->id,
                        $document?->ar_account_id,
                        $document?->arAccount?->account_code,
                        $document?->arAccount?->account_name,
                    ) + [
                        'invoice_id' => $document?->id,
                        'cash_amount' => round($allocation['cash'], 2),
                        'settlement_discount_amount' => round($allocation['discount'], 2),
                        'withheld_amount' => round($allocation['withheld'], 2),
                    ];
                });
            })
            ->all();
    }

    private function depositAllocationMovements(array $filters): array
    {
        return CustomerDepositAllocation::query()
            ->with('salesInvoice.customer', 'salesInvoice.arAccount', 'customerDeposit')
            ->where('status', 'posted')
            ->whereNull('voided_at')
            ->whereHas('salesInvoice', fn ($query) => $query->whereNotIn('status', ['void'])->whereNotNull('posted_at'))
            ->when($filters['customer_id'] ?? null, fn ($query, $customerId) => $query->whereHas('salesInvoice', fn ($invoice) => $invoice->where('customer_id', $customerId)))
            ->when($filters['invoice_id'] ?? null, fn ($query, $invoiceId) => $query->where('sales_invoice_id', $invoiceId))
            ->when($filters['start_date'] ?? null, fn ($query, $date) => $query->where('allocation_date', '>=', $date))
            ->when($this->endBefore($filters), fn ($query, $date) => $query->where('allocation_date', '<', $date))
            ->get()
            ->map(function (CustomerDepositAllocation $allocation): array {
                $invoice = $allocation->salesInvoice;

                return $this->movement(
                    optional($allocation->allocation_date)->toDateString(),
                    $invoice?->customer_id,
                    $invoice?->customer?->name,
                    'customer_deposit_allocation',
                    $allocation->id,
                    // Nomor uang muka, supaya riwayat per faktur menunjukkan faktur dibayar dari uang muka mana.
                    $allocation->customerDeposit?->deposit_number ?? $invoice?->invoice_number,
                    'Customer deposit '.($allocation->customerDeposit?->deposit_number ?? '').' applied to '.$invoice?->invoice_number,
                    0.0,
                    (float) $allocation->allocated_amount,
                    'customer_deposit_allocation',
                    $allocation->id,
                    $invoice?->ar_account_id,
                    $invoice?->arAccount?->account_code,
                    $invoice?->arAccount?->account_name,
                ) + ['invoice_id' => $allocation->sales_invoice_id];
            })
            ->all();
    }

    private function returnMovements(array $filters): array
    {
        return SalesReturn::query()
            ->with('customer', 'salesInvoice.arAccount')
            ->where('status', 'posted')
            ->whereNotNull('posted_at')
            ->when($filters['customer_id'] ?? null, fn ($query, $customerId) => $query->where('customer_id', $customerId))
            ->when($filters['invoice_id'] ?? null, fn ($query, $invoiceId) => $query->where('sales_invoice_id', $invoiceId))
            ->when($filters['start_date'] ?? null, fn ($query, $date) => $query->where('return_date', '>=', $date))
            ->when($this->endBefore($filters), fn ($query, $date) => $query->where('return_date', '<', $date))
            ->get()
            ->map(function (SalesReturn $return): array {
                $invoice = $return->salesInvoice;

                return $this->movement(
                    optional($return->return_date)->toDateString(),
                    $return->customer_id,
                    $return->customer?->name,
                    'sales_return',
                    $return->id,
                    $return->return_number,
                    'Sales return '.$return->return_number,
                    0.0,
                    (float) $return->grand_total,
                    'sales_return',
                    $return->id,
                    $invoice?->ar_account_id,
                    $invoice?->arAccount?->account_code,
                    $invoice?->arAccount?->account_name,
                ) + ['invoice_id' => $return->sales_invoice_id];
            })
            ->all();
    }

    /**
     * Uang yang dikembalikan ke pelanggan atas retur dari faktur yang sudah dibayar: menutup saldo kredit
     * pelanggan yang timbul karena nilai retur melebihi sisa faktur.
     */
    private function returnRefundMovements(array $filters): array
    {
        return SalesReturnRefund::query()
            ->with('customer', 'salesReturn', 'salesInvoice.arAccount')
            ->where('status', 'posted')
            ->when($filters['customer_id'] ?? null, fn ($query, $customerId) => $query->where('customer_id', $customerId))
            ->when($filters['invoice_id'] ?? null, fn ($query, $invoiceId) => $query->where('sales_invoice_id', $invoiceId))
            ->when($filters['start_date'] ?? null, fn ($query, $date) => $query->where('refund_date', '>=', $date))
            ->when($this->endBefore($filters), fn ($query, $date) => $query->where('refund_date', '<', $date))
            ->get()
            ->map(function (SalesReturnRefund $refund): array {
                $invoice = $refund->salesInvoice;

                return $this->movement(
                    optional($refund->refund_date)->toDateString(),
                    $refund->customer_id,
                    $refund->customer?->name,
                    'sales_return_refund',
                    $refund->id,
                    $refund->salesReturn?->return_number,
                    'Pengembalian dana retur '.$refund->salesReturn?->return_number,
                    (float) $refund->amount,
                    0.0,
                    'sales_return_refund',
                    $refund->id,
                    $invoice?->ar_account_id,
                    $invoice?->arAccount?->account_code,
                    $invoice?->arAccount?->account_name,
                ) + ['invoice_id' => $refund->sales_invoice_id];
            })
            ->all();
    }

    /** Piutang yang dikurangi lewat Jurnal Umum atau dokumen kas. */
    private function journalSettlementMovements(array $filters): array
    {
        return JournalSettlement::query()
            ->with('contact', 'account', 'salesInvoice')
            ->where('status', 'posted')
            ->whereNotNull('sales_invoice_id')
            ->when($filters['customer_id'] ?? null, fn ($query, $id) => $query->where('contact_id', $id))
            ->when($filters['invoice_id'] ?? null, fn ($query, $id) => $query->where('sales_invoice_id', $id))
            ->when($filters['start_date'] ?? null, fn ($query, $date) => $query->where('settlement_date', '>=', $date))
            ->when($this->endBefore($filters), fn ($query, $date) => $query->where('settlement_date', '<', $date))
            ->get()
            ->map(fn (JournalSettlement $row): array => $this->movement(
                $row->settlement_date->toDateString(),
                (int) $row->contact_id,
                $row->contact?->name,
                'journal_settlement',
                $row->id,
                $row->source_number,
                trim('Pengurangan '.$row->salesInvoice?->invoice_number.'. '.$row->description),
                0.0,
                (float) $row->amount,
                $row->source_type,
                (int) $row->source_id,
                (int) $row->account_id,
                $row->account?->account_code,
                $row->account?->account_name,
            ) + ['invoice_id' => $row->sales_invoice_id])
            ->all();
    }

    private function invoiceBaseQuery(array $filters)
    {
        return SalesInvoice::query()
            ->with('customer')
            ->whereNotIn('status', ['draft', 'approved', 'void'])
            ->whereNotNull('posted_at')
            ->when($filters['customer_id'] ?? null, fn ($query, $customerId) => $query->where('customer_id', $customerId))
            ->when($filters['invoice_id'] ?? null, fn ($query, $invoiceId) => $query->where('id', $invoiceId))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['salesperson_id'] ?? null, fn ($query, $salespersonId) => $query->where('salesperson_id', $salespersonId))
            ->when($filters['start_date'] ?? null, fn ($query, $date) => $query->where('invoice_date', '>=', $date))
            ->when($this->endBefore($filters), fn ($query, $date) => $query->where('invoice_date', '<', $date));
    }

    private function movement(?string $date, ?int $customerId, ?string $customerName, string $documentType, int $documentId, ?string $documentNumber, string $description, float $debit, float $credit, string $sourceType, int $sourceId, int|string|null $arAccountId = null, ?string $arAccountCode = null, ?string $arAccountName = null): array
    {
        return [
            'date' => $date,
            'customer_id' => $customerId,
            'customer_name' => $customerName,
            'document_type' => $documentType,
            'document_id' => $documentId,
            'document_number' => $documentNumber,
            'description' => $description,
            'debit' => round($debit, 2),
            'credit' => round($credit, 2),
            'balance' => 0.0,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'ar_account_id' => $arAccountId === null ? null : (int) $arAccountId,
            'ar_account_code' => $arAccountCode,
            'ar_account_name' => $arAccountName,
        ];
    }

    /**
     * Sisa piutang sebelum tanggal awal filter, supaya saldo berjalan dalam periode tetap benar.
     */
    private function openingBalance(array $filters): float
    {
        $start = $filters['start_date'] ?? null;
        if (! $start) {
            return 0.0;
        }

        $before = $filters;
        unset($before['start_date'], $before['as_of_date']);
        $before['end_date'] = CarbonImmutable::parse($start)->subDay()->toDateString();

        return $this->netAmount(collect($this->movements($before)));
    }

    private function netAmount(Collection $rows): float
    {
        return round((float) $rows->sum(fn (array $row): float => (float) $row['debit'] - (float) $row['credit']), 2);
    }

    /**
     * Batas akhir eksklusif (hari setelah end_date). Kolom tanggal di SQLite tersimpan sebagai
     * "Y-m-d 00:00:00", jadi "<= Y-m-d" akan membuang transaksi pada hari terakhir itu.
     */
    private function endBefore(array $filters): ?string
    {
        $end = $this->endDate($filters);

        return $end ? CarbonImmutable::parse($end)->addDay()->toDateString() : null;
    }

    private function endDate(array $filters): ?string
    {
        return $filters['end_date'] ?? $filters['as_of_date'] ?? null;
    }

    private function movementSortOrder(string $type): int
    {
        return match ($type) {
            'sales_invoice', 'journal_invoice' => 10,
            'sales_receipt' => 20,
            'customer_deposit_allocation' => 30,
            'sales_return' => 40,
            'sales_return_refund' => 50,
            'journal_settlement' => 35,
            default => 99,
        };
    }

    /**
     * @param  array<int,int>  $customerIds
     * @return array<int,float>
     */
    private function unappliedDepositTotals(array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        return CustomerDeposit::query()
            ->whereIn('customer_id', $customerIds)
            ->whereIn('status', ['posted', 'partially_allocated'])
            ->where('remaining_amount', '>', 0)
            ->selectRaw('customer_id, sum(remaining_amount) as total')
            ->groupBy('customer_id')
            ->pluck('total', 'customer_id')
            ->map(fn ($amount) => round((float) $amount, 2))
            ->all();
    }
}
