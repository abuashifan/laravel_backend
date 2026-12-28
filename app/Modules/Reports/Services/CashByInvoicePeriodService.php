<?php

namespace App\Modules\Reports\Services;

use Illuminate\Support\Facades\DB;

/**
 * Uang masuk/keluar menurut periode faktur (penjualan) atau tagihan (pembelian).
 *
 * Menjawab "uang yang saya terima bulan ini untuk faktur tanggal berapa?":
 * tiap penerimaan (atau pembayaran ke pemasok) dipecah per faktur yang dilunasi,
 * lalu dikelompokkan terhadap bulan penerimaannya:
 *  - faktur bulan yang sama dengan penerimaan,
 *  - faktur bulan-bulan sebelumnya (piutang/utang lama, dirinci per bulan),
 *  - faktur bulan berikutnya (dibayar di muka),
 *  - uang muka: dialokasikan ke faktur (ditampilkan per bulan faktur tujuan),
 *    belum dialokasikan, atau sudah dikembalikan.
 *
 * Hanya kas aktual: diskon pelunasan tidak ikut, dan alokasi uang muka tidak
 * dihitung sebagai kas masuk lagi (kasnya sudah dihitung saat uang muka diterima).
 */
class CashByInvoicePeriodService
{
    public const TYPE_SALES = 'sales';

    public const TYPE_PURCHASE = 'purchase';

    private const CONFIG = [
        self::TYPE_SALES => [
            'doc_table' => 'sales_receipts', 'doc_date' => 'receipt_date', 'doc_number' => 'receipt_number', 'party' => 'customer_id',
            'line_table' => 'sales_receipt_lines', 'line_fk' => 'sales_receipt_id', 'target' => 'sales_invoice_id',
            'target_table' => 'sales_invoices', 'target_date' => 'invoice_date', 'target_number' => 'invoice_number',
            'dep_table' => 'customer_deposits', 'dep_alloc_table' => 'customer_deposit_allocations', 'dep_fk' => 'customer_deposit_id',
        ],
        self::TYPE_PURCHASE => [
            'doc_table' => 'vendor_payments', 'doc_date' => 'payment_date', 'doc_number' => 'payment_number', 'party' => 'vendor_id',
            'line_table' => 'vendor_payment_lines', 'line_fk' => 'vendor_payment_id', 'target' => 'vendor_bill_id',
            'target_table' => 'vendor_bills', 'target_date' => 'bill_date', 'target_number' => 'bill_number',
            'dep_table' => 'vendor_deposits', 'dep_alloc_table' => 'vendor_deposit_allocations', 'dep_fk' => 'vendor_deposit_id',
        ],
    ];

    private const DEPOSIT_STATUSES = ['posted', 'partially_allocated', 'fully_allocated', 'refunded'];

    /**
     * @param  array{type:string,start_date:string,end_date:string}  $filters
     * @return array<string,mixed>
     */
    public function getReport(array $filters): array
    {
        $type = (string) $filters['type'];
        $cfg = self::CONFIG[$type];
        $start = (string) $filters['start_date'];
        $end = (string) $filters['end_date'];

        $rows = array_merge(
            $this->documentRows($cfg, $start, $end),
            $this->depositRows($cfg, $start, $end),
        );

        $this->attachNames($rows);
        usort($rows, fn ($a, $b) => [$a['payment_date'], $a['document_number'], (string) $a['invoice_date']] <=> [$b['payment_date'], $b['document_number'], (string) $b['invoice_date']]);

        return [
            'valid' => true,
            'filter' => ['type' => $type, 'start_date' => $start, 'end_date' => $end],
            'summary' => $this->summarise($rows),
            'months' => $this->byPaymentMonth($rows),
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string,string>  $cfg
     * @return list<array<string,mixed>>
     */
    private function documentRows(array $cfg, string $start, string $end): array
    {
        $db = DB::connection('tenant');
        $docs = $db->table($cfg['doc_table'])
            ->where('status', 'posted')
            ->whereDate($cfg['doc_date'], '>=', $start)->whereDate($cfg['doc_date'], '<=', $end)
            ->get(['id', $cfg['doc_date'].' as date', $cfg['doc_number'].' as number', $cfg['party'].' as party_id', $cfg['target'].' as header_target', 'amount']);

        if ($docs->isEmpty()) {
            return [];
        }

        $lines = [];
        foreach ($db->table($cfg['line_table'])->whereIn($cfg['line_fk'], $docs->pluck('id')->all())->get([$cfg['line_fk'].' as doc_id', $cfg['target'].' as target_id', 'amount']) as $l) {
            $lines[(int) $l->doc_id][] = ['target_id' => $l->target_id === null ? null : (int) $l->target_id, 'amount' => (float) $l->amount];
        }

        $perDoc = [];
        $targetIds = [];
        foreach ($docs as $d) {
            $items = $lines[(int) $d->id] ?? [['target_id' => $d->header_target === null ? null : (int) $d->header_target, 'amount' => (float) $d->amount]];
            // Gabung baris dengan faktur yang sama.
            $merged = [];
            foreach ($items as $it) {
                $k = $it['target_id'] ?? 0;
                $merged[$k] = ($merged[$k] ?? 0.0) + $it['amount'];
            }
            $perDoc[(int) $d->id] = $merged;
            foreach (array_keys($merged) as $t) {
                if ($t) {
                    $targetIds[$t] = true;
                }
            }
        }
        $targets = $this->targets($cfg, array_keys($targetIds));

        $rows = [];
        foreach ($docs as $d) {
            foreach ($perDoc[(int) $d->id] as $targetId => $amount) {
                if (abs($amount) < 0.005) {
                    continue;
                }
                $t = $targetId ? ($targets[$targetId] ?? null) : null;
                $rows[] = $this->row(
                    'invoice', 'payment', (int) $d->id, (string) $d->number, substr((string) $d->date, 0, 10), (int) $d->party_id,
                    $targetId ?: null, $t['number'] ?? null, $t['date'] ?? null, $amount,
                );
            }
        }

        return $rows;
    }

    /**
     * @param  array<string,string>  $cfg
     * @return list<array<string,mixed>>
     */
    private function depositRows(array $cfg, string $start, string $end): array
    {
        $db = DB::connection('tenant');
        $deposits = $db->table($cfg['dep_table'])
            ->whereIn('status', self::DEPOSIT_STATUSES)
            ->whereDate('deposit_date', '>=', $start)->whereDate('deposit_date', '<=', $end)
            ->get(['id', 'deposit_date', 'deposit_number', $cfg['party'].' as party_id', 'amount', 'remaining_amount']);

        if ($deposits->isEmpty()) {
            return [];
        }

        $allocs = [];
        $targetIds = [];
        foreach ($db->table($cfg['dep_alloc_table'])->where('status', 'posted')->whereIn($cfg['dep_fk'], $deposits->pluck('id')->all())->get([$cfg['dep_fk'].' as dep_id', $cfg['target'].' as target_id', 'allocated_amount']) as $a) {
            $allocs[(int) $a->dep_id][(int) $a->target_id] = ($allocs[(int) $a->dep_id][(int) $a->target_id] ?? 0.0) + (float) $a->allocated_amount;
            $targetIds[(int) $a->target_id] = true;
        }
        $targets = $this->targets($cfg, array_keys($targetIds));

        $rows = [];
        foreach ($deposits as $d) {
            $date = substr((string) $d->deposit_date, 0, 10);
            $allocated = 0.0;
            foreach ($allocs[(int) $d->id] ?? [] as $targetId => $amount) {
                $allocated += $amount;
                $t = $targets[$targetId] ?? null;
                $rows[] = $this->row('deposit_allocated', 'deposit', (int) $d->id, (string) $d->deposit_number, $date, (int) $d->party_id, $targetId, $t['number'] ?? null, $t['date'] ?? null, $amount);
            }
            $remaining = max(0.0, (float) $d->remaining_amount);
            $refunded = round((float) $d->amount - $allocated - $remaining, 2);
            if ($remaining >= 0.005) {
                $rows[] = $this->row('deposit_unallocated', 'deposit', (int) $d->id, (string) $d->deposit_number, $date, (int) $d->party_id, null, null, null, $remaining);
            }
            if ($refunded >= 0.005) {
                $rows[] = $this->row('deposit_refunded', 'deposit', (int) $d->id, (string) $d->deposit_number, $date, (int) $d->party_id, null, null, null, $refunded);
            }
        }

        return $rows;
    }

    /**
     * @param  array<string,string>  $cfg
     * @param  int[]  $ids
     * @return array<int,array{number:string,date:string}>
     */
    private function targets(array $cfg, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::connection('tenant')->table($cfg['target_table'])->whereIn('id', $ids)->get(['id', $cfg['target_number'].' as number', $cfg['target_date'].' as date']) as $t) {
            $out[(int) $t->id] = ['number' => (string) $t->number, 'date' => substr((string) $t->date, 0, 10)];
        }

        return $out;
    }

    /**
     * @return array<string,mixed>
     */
    private function row(string $kind, string $docType, int $docId, string $docNumber, string $paymentDate, int $partyId, ?int $invoiceId, ?string $invoiceNumber, ?string $invoiceDate, float $amount): array
    {
        $paymentMonth = substr($paymentDate, 0, 7);
        $invoiceMonth = $invoiceDate !== null ? substr($invoiceDate, 0, 7) : null;
        $timing = null;
        if ($invoiceMonth !== null) {
            $timing = $invoiceMonth === $paymentMonth ? 'same_month' : ($invoiceMonth < $paymentMonth ? 'earlier' : 'later');
        }

        return [
            'kind' => $kind,
            'document_type' => $docType,
            'document_id' => $docId,
            'document_number' => $docNumber,
            'payment_date' => $paymentDate,
            'payment_month' => $paymentMonth,
            'party_id' => $partyId,
            'party_name' => null,
            'invoice_id' => $invoiceId,
            'invoice_number' => $invoiceNumber,
            'invoice_date' => $invoiceDate,
            'invoice_month' => $invoiceMonth,
            'timing' => $timing,
            'amount' => round($amount, 2),
        ];
    }

    /**
     * @param  list<array<string,mixed>>  $rows
     */
    private function attachNames(array &$rows): void
    {
        $ids = array_values(array_unique(array_column($rows, 'party_id')));
        if ($ids === []) {
            return;
        }
        $names = DB::connection('tenant')->table('contacts')->whereIn('id', $ids)->pluck('name', 'id');
        foreach ($rows as &$r) {
            $r['party_name'] = (string) ($names[$r['party_id']] ?? '-');
        }
    }

    /**
     * @param  list<array<string,mixed>>  $rows
     * @return array<string,float>
     */
    private function summarise(array $rows): array
    {
        $s = [
            'total' => 0.0,
            'invoice_same_month' => 0.0,
            'invoice_earlier' => 0.0,
            'invoice_later' => 0.0,
            'deposit_allocated' => 0.0,
            'deposit_unallocated' => 0.0,
            'deposit_refunded' => 0.0,
        ];
        foreach ($rows as $r) {
            $s['total'] += $r['amount'];
            $key = $r['kind'] === 'invoice' ? 'invoice_'.($r['timing'] ?? 'same_month') : $r['kind'];
            $s[$key] += $r['amount'];
        }

        return array_map(fn ($v) => round($v, 2), $s);
    }

    /**
     * Ringkasan per bulan penerimaan, dengan rincian per bulan faktur.
     *
     * @param  list<array<string,mixed>>  $rows
     * @return list<array<string,mixed>>
     */
    private function byPaymentMonth(array $rows): array
    {
        $months = [];
        foreach ($rows as $r) {
            $m = $r['payment_month'];
            $months[$m] ??= ['month' => $m, 'by_invoice_month' => []];
            $months[$m]['_rows'][] = $r;
            if ($r['invoice_month'] !== null) {
                $im = $r['invoice_month'];
                $months[$m]['by_invoice_month'][$im] ??= ['invoice_month' => $im, 'timing' => $r['timing'], 'invoice_amount' => 0.0, 'deposit_amount' => 0.0];
                $field = $r['kind'] === 'invoice' ? 'invoice_amount' : 'deposit_amount';
                $months[$m]['by_invoice_month'][$im][$field] += $r['amount'];
            }
        }
        ksort($months);

        $out = [];
        foreach ($months as $m) {
            $byInvoice = $m['by_invoice_month'];
            ksort($byInvoice);
            $out[] = [
                'month' => $m['month'],
                ...$this->summarise($m['_rows']),
                'by_invoice_month' => array_values(array_map(fn ($v) => [
                    'invoice_month' => $v['invoice_month'],
                    'timing' => $v['timing'],
                    'invoice_amount' => round($v['invoice_amount'], 2),
                    'deposit_amount' => round($v['deposit_amount'], 2),
                ], $byInvoice)),
            ];
        }

        return $out;
    }
}
