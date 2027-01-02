<?php

namespace App\Modules\Reports\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Rekap Faktur dan Pelunasan per Pelanggan (penjualan) atau per Pemasok (pembelian).
 *
 * Untuk analisis kredit: dari faktur/tagihan yang tanggalnya jatuh di periode, berapa yang
 * sudah dibayar tunai/transfer, dipakai dari uang muka, dipotong sebagai diskon pelunasan,
 * diretur, dan berapa sisanya, per pelanggan/pemasok dan per faktur. Pembayaran dihitung sampai
 * tanggal `as_of` (default hari ini). Diskon pelunasan adalah potongan saat pelunasan,
 * terpisah dari diskon yang sudah ada di faktur (yang ikut dalam total faktur). PPh yang dipotong
 * pelanggan punya kolom sendiri karena bukan diskon: bisa dikreditkan atau sudah menjadi pajak kita.
 */
class InvoiceSettlementSummaryService
{
    public const TYPE_SALES = 'sales';

    public const TYPE_PURCHASE = 'purchase';

    private const STATUSES = ['posted', 'partially_paid', 'paid', 'returned'];

    private const CONFIG = [
        self::TYPE_SALES => [
            'doc' => 'sales_invoices', 'date' => 'invoice_date', 'number' => 'invoice_number', 'party' => 'customer_id',
            'pay' => 'sales_receipts', 'pay_date' => 'receipt_date', 'pay_fk' => 'sales_receipt_id', 'pay_lines' => 'sales_receipt_lines', 'doc_fk' => 'sales_invoice_id',
            'alloc' => 'customer_deposit_allocations',
            'ret' => 'sales_returns', 'ret_fk' => 'sales_invoice_id', 'ret_date' => 'return_date',
            'refund' => 'sales_return_refunds', 'refund_fk' => 'sales_invoice_id', 'withheld' => true,
        ],
        self::TYPE_PURCHASE => [
            'doc' => 'vendor_bills', 'date' => 'bill_date', 'number' => 'bill_number', 'party' => 'vendor_id',
            'pay' => 'vendor_payments', 'pay_date' => 'payment_date', 'pay_fk' => 'vendor_payment_id', 'pay_lines' => 'vendor_payment_lines', 'doc_fk' => 'vendor_bill_id',
            'alloc' => 'vendor_deposit_allocations',
            'ret' => 'purchase_returns', 'ret_fk' => 'vendor_bill_id', 'ret_date' => 'return_date',
            'refund' => 'purchase_return_refunds', 'refund_fk' => 'vendor_bill_id', 'withheld' => false,
        ],
    ];

    /**
     * @param  array{type:string,start_date:string,end_date:string,as_of?:string|null}  $filters
     * @return array<string,mixed>
     */
    public function getSummary(array $filters): array
    {
        $type = (string) $filters['type'];
        $c = self::CONFIG[$type];
        $start = (string) $filters['start_date'];
        $end = (string) $filters['end_date'];
        $asOf = ! empty($filters['as_of']) ? (string) $filters['as_of'] : Carbon::today()->toDateString();
        $db = DB::connection('tenant');

        $docs = $db->table($c['doc'])
            ->whereIn('status', self::STATUSES)
            ->whereDate($c['date'], '>=', $start)->whereDate($c['date'], '<=', $end)
            ->get(['id', $c['number'].' as number', $c['date'].' as date', 'due_date', $c['party'].' as party_id', 'grand_total']);

        $ids = $docs->pluck('id')->map(fn ($v) => (int) $v)->all();
        $paid = $ids === [] ? [] : $this->payments($c, $ids, $asOf);
        $alloc = $ids === [] ? [] : $this->grouped($db->table($c['alloc'])->where('status', 'posted')->whereDate('allocation_date', '<=', $asOf)->whereIn($c['doc_fk'], $ids), $c['doc_fk'], 'SUM(allocated_amount) as amount, MAX(allocation_date) as last');
        $returns = $ids === [] ? [] : $this->grouped($db->table($c['ret'])->where('status', 'posted')->whereDate($c['ret_date'], '<=', $asOf)->whereIn($c['ret_fk'], $ids), $c['ret_fk'], 'SUM(grand_total) as amount, MAX('.$c['ret_date'].') as last');
        $refunds = $ids === [] ? [] : $this->grouped($db->table($c['refund'])->where('status', 'posted')->whereDate('refund_date', '<=', $asOf)->whereIn($c['refund_fk'], $ids), $c['refund_fk'], 'SUM(amount) as amount, MAX(refund_date) as last');

        $journals = $ids === [] ? [] : $this->grouped($db->table('journal_settlements')->where('status', 'posted')->whereDate('settlement_date', '<=', $asOf)->whereIn($c['doc_fk'], $ids), $c['doc_fk'], 'SUM(amount) as amount, MAX(settlement_date) as last');

        $names = $docs->isEmpty() ? collect() : $db->table('contacts')->whereIn('id', $docs->pluck('party_id')->unique()->all())->pluck('name', 'id');

        $parties = [];
        foreach ($docs as $d) {
            $id = (int) $d->id;
            $grand = (float) $d->grand_total;
            $cash = (float) ($paid[$id]['cash'] ?? 0);
            $discount = (float) ($paid[$id]['discount'] ?? 0);
            $withheld = (float) ($paid[$id]['withheld'] ?? 0);
            $deposit = (float) ($alloc[$id]['amount'] ?? 0);
            $returned = (float) ($returns[$id]['amount'] ?? 0);
            $refunded = (float) ($refunds[$id]['amount'] ?? 0);
            $viaJournal = (float) ($journals[$id]['amount'] ?? 0);
            $outstanding = round($grand - $cash - $discount - $withheld - $deposit - $viaJournal - $returned + $refunded, 2);
            $lastPayment = collect([$paid[$id]['last'] ?? null, $alloc[$id]['last'] ?? null, $journals[$id]['last'] ?? null])->filter()->map(fn ($x) => substr((string) $x, 0, 10))->max();
            $date = substr((string) $d->date, 0, 10);
            $due = $d->due_date ? substr((string) $d->due_date, 0, 10) : null;
            $settled = $outstanding <= 0.005;
            $daysToPay = $settled && $lastPayment !== null ? max(0, Carbon::parse($date)->diffInDays(Carbon::parse($lastPayment))) : null;

            $row = [
                'document_id' => $id,
                'number' => (string) $d->number,
                'date' => $date,
                'due_date' => $due,
                'grand_total' => round($grand, 2),
                'cash_paid' => round($cash, 2),
                'deposit_used' => round($deposit, 2),
                'via_journal' => round($viaJournal, 2),
                'settlement_discount' => round($discount, 2),
                'withheld' => round($withheld, 2),
                'returned' => round($returned, 2),
                'refunded' => round($refunded, 2),
                'outstanding' => $outstanding,
                'overdue' => ! $settled && $due !== null && $due < $asOf ? $outstanding : 0.0,
                'last_payment_date' => $lastPayment,
                'days_to_pay' => $daysToPay,
            ];

            $pid = (int) $d->party_id;
            $parties[$pid] ??= ['party_id' => $pid, 'party_name' => (string) ($names[$pid] ?? '-'), 'documents' => []];
            $parties[$pid]['documents'][] = $row;
        }

        $out = [];
        foreach ($parties as $p) {
            usort($p['documents'], fn ($a, $b) => [$a['date'], $a['number']] <=> [$b['date'], $b['number']]);
            $out[] = ['party_id' => $p['party_id'], 'party_name' => $p['party_name'], ...$this->totals($p['documents']), 'documents' => $p['documents']];
        }
        usort($out, fn ($a, $b) => $b['outstanding'] <=> $a['outstanding'] ?: strcmp($a['party_name'], $b['party_name']));

        $allDocs = array_merge(...array_map(fn ($p) => $p['documents'], $out ?: [['documents' => []]]));

        return [
            'valid' => true,
            'filter' => ['type' => $type, 'start_date' => $start, 'end_date' => $end, 'as_of' => $asOf],
            'totals' => $this->totals($allDocs),
            'parties' => $out,
        ];
    }

    /**
     * @param  list<array<string,mixed>>  $docs
     * @return array<string,mixed>
     */
    private function totals(array $docs): array
    {
        $sum = fn (string $key): float => round(array_sum(array_column($docs, $key)), 2);
        $settled = array_filter($docs, fn ($d) => $d['days_to_pay'] !== null);
        $days = array_column($settled, 'days_to_pay');

        return [
            'document_count' => count($docs),
            'settled_count' => count($settled),
            'grand_total' => $sum('grand_total'),
            'cash_paid' => $sum('cash_paid'),
            'deposit_used' => $sum('deposit_used'),
            'via_journal' => $sum('via_journal'),
            'settlement_discount' => $sum('settlement_discount'),
            'withheld' => $sum('withheld'),
            'returned' => $sum('returned'),
            'refunded' => $sum('refunded'),
            'outstanding' => $sum('outstanding'),
            'overdue' => $sum('overdue'),
            'average_days_to_pay' => $days === [] ? null : round(array_sum($days) / count($days), 1),
        ];
    }

    /**
     * Pembayaran terposting per faktur/tagihan sampai tanggal `as_of`: tunai dan diskon pelunasan.
     *
     * @param  array<string,string|bool>  $c
     * @param  int[]  $ids
     * @return array<int,array{cash:float,discount:float,withheld:float,last:?string}>
     */
    private function payments(array $c, array $ids, string $asOf): array
    {
        $db = DB::connection('tenant');
        $out = [];

        $lines = $db->table($c['pay_lines'].' as l')
            ->join($c['pay'].' as r', 'r.id', '=', 'l.'.$c['pay_fk'])
            ->where('r.status', 'posted')->whereDate('r.'.$c['pay_date'], '<=', $asOf)
            ->whereIn('l.'.$c['doc_fk'], $ids)
            ->selectRaw('l.'.$c['doc_fk'].' as doc, SUM(l.amount) as cash, SUM(COALESCE(l.settlement_discount_amount, 0)) as discount, '.($c['withheld'] ? 'SUM(l.withholding_amount)' : '0').' as withheld, MAX(r.'.$c['pay_date'].') as last')
            ->groupBy('l.'.$c['doc_fk'])->get();
        foreach ($lines as $r) {
            $out[(int) $r->doc] = ['cash' => (float) $r->cash, 'discount' => (float) $r->discount, 'withheld' => (float) $r->withheld, 'last' => $r->last];
        }

        // Dokumen lama tanpa baris: pembayaran di header.
        $headers = $db->table($c['pay'].' as r')
            ->where('r.status', 'posted')->whereDate('r.'.$c['pay_date'], '<=', $asOf)
            ->whereIn('r.'.$c['doc_fk'], $ids)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from($c['pay_lines'].' as l')->whereColumn('l.'.$c['pay_fk'], 'r.id'))
            ->selectRaw('r.'.$c['doc_fk'].' as doc, SUM(r.amount) as cash, MAX(r.'.$c['pay_date'].') as last')
            ->groupBy('r.'.$c['doc_fk'])->get();
        foreach ($headers as $r) {
            $prev = $out[(int) $r->doc] ?? ['cash' => 0.0, 'discount' => 0.0, 'withheld' => 0.0, 'last' => null];
            $out[(int) $r->doc] = ['cash' => $prev['cash'] + (float) $r->cash, 'discount' => $prev['discount'], 'withheld' => $prev['withheld'], 'last' => max((string) $prev['last'], (string) $r->last) ?: null];
        }

        return $out;
    }

    /**
     * @param  Builder  $query
     * @return array<int,array{amount:float,last:?string}>
     */
    private function grouped($query, string $fk, string $select): array
    {
        $out = [];
        foreach ($query->selectRaw($fk.' as doc, '.$select)->groupBy($fk)->get() as $r) {
            $out[(int) $r->doc] = ['amount' => (float) $r->amount, 'last' => $r->last];
        }

        return $out;
    }
}
