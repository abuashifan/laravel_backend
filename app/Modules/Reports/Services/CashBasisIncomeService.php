<?php

namespace App\Modules\Reports\Services;

use Illuminate\Support\Facades\DB;

/**
 * Pendapatan Basis Kas.
 *
 * Pendapatan dihitung dari uang yang benar-benar masuk, bukan dari faktur.
 * Uang yang masuk dipilah supaya owner tahu isinya:
 *  - pelunasan faktur bulan yang sama atau bulan sebelumnya (tanpa PPN),
 *  - pembayaran di muka untuk faktur bulan berikutnya (tanpa PPN),
 *  - uang muka pelanggan,
 *  - pendapatan lain yang diterima tunai,
 *  - dikurangi pengembalian dana ke pelanggan,
 *  - PPN yang ikut diterima ditampilkan sebagai catatan (titipan, bukan pendapatan).
 *
 * Dua subtotal: "tanpa di muka" (pembayaran di muka dan uang muka tidak ikut)
 * dan "termasuk di muka". Rincian per bulan penerimaan dan per departemen
 * (departemen mengikuti baris faktur).
 */
class CashBasisIncomeService extends CashFlowDepartmentService
{
    public const ROW_LABELS = [
        'receipt_current' => 'Pelunasan faktur bulan ini dan sebelumnya (tanpa PPN)',
        'other_income' => 'Pendapatan lain diterima tunai',
        'refund' => 'Pengembalian dana ke pelanggan',
        'receipt_advance' => 'Dibayar di muka untuk faktur bulan berikutnya (tanpa PPN)',
        'deposit' => 'Uang muka pelanggan diterima',
        'receipt_tax' => 'PPN ikut diterima (titipan, bukan pendapatan)',
    ];

    /** Baris yang membentuk pendapatan tanpa pembayaran di muka. */
    private const CORE = ['receipt_current', 'other_income', 'refund'];

    /** Baris tambahan bila pembayaran di muka dihitung. */
    private const ADVANCE = ['receipt_advance', 'deposit'];

    /**
     * @param  array{start_date:string,end_date:string}  $filters
     * @return array<string,mixed>
     */
    public function getCashBasisReport(array $filters): array
    {
        $start = (string) $filters['start_date'];
        $end = (string) $filters['end_date'];
        $cashAccounts = $this->getCashAccounts();
        $facts = $cashAccounts === [] ? [] : $this->facts(array_map(fn ($a) => (int) $a['account_id'], $cashAccounts), $start, $end);

        return $this->assemble($facts, $start, $end, $cashAccounts === []);
    }

    /**
     * Total tiap baris di periode (dipakai jembatan akrual-ke-kas untuk saling cek).
     *
     * @return array<string,float>
     */
    public function totalsByRow(string $start, string $end): array
    {
        $cashAccounts = $this->getCashAccounts();
        $facts = $cashAccounts === [] ? [] : $this->facts(array_map(fn ($a) => (int) $a['account_id'], $cashAccounts), $start, $end);
        $out = array_fill_keys(array_keys(self::ROW_LABELS), 0.0);
        foreach ($facts as $f) {
            $out[$f['row']] += $f['amount'];
        }

        return array_map(fn ($v) => round($v, 2), $out);
    }

    /**
     * @param  int[]  $cashAccountIds
     * @return list<array{row:string,month:string,dept:string,amount:float}>
     */
    private function facts(array $cashAccountIds, string $start, string $end): array
    {
        $cashJes = $this->baseReportableCashLineQuery()
            ->whereIn('jel.account_id', $cashAccountIds)
            ->whereDate('je.journal_date', '>=', $start)
            ->whereDate('je.journal_date', '<=', $end)
            ->selectRaw('je.id as je_id, je.journal_date, je.source_type, je.source_id, SUM(jel.debit) as total_debit, SUM(jel.credit) as total_credit')
            ->groupBy('je.id', 'je.journal_date', 'je.source_type', 'je.source_id')
            ->get();

        $facts = [];
        $receiptIds = [];
        $refundJes = [];
        $otherJes = [];
        foreach ($cashJes as $je) {
            $type = (string) $je->source_type;
            if ($type === 'sales_receipt' && is_numeric($je->source_id)) {
                $receiptIds[(int) $je->source_id][] = $je;
            } elseif ($type === 'customer_deposit') {
                $month = substr((string) $je->journal_date, 0, 7);
                if ((float) $je->total_debit > 0) {
                    $facts[] = ['row' => 'deposit', 'month' => $month, 'dept' => self::NONE, 'amount' => (float) $je->total_debit];
                }
                if ((float) $je->total_credit > 0) {
                    $facts[] = ['row' => 'refund', 'month' => $month, 'dept' => self::NONE, 'amount' => -(float) $je->total_credit];
                }
            } elseif ($type === 'sales_return_refund') {
                $refundJes[] = $je;
            } elseif ((float) $je->total_debit > 0) {
                $otherJes[] = $je;
            }
        }

        $this->receiptFacts($facts, $receiptIds);
        $this->refundFacts($facts, $refundJes);
        $this->otherIncomeFacts($facts, $otherJes, $cashAccountIds);

        return $facts;
    }

    /**
     * @param  list<array<string,mixed>>  $facts
     * @param  array<int,list<object>>  $receiptJes  receipt id => jurnal kas
     */
    private function receiptFacts(array &$facts, array $receiptJes): void
    {
        if ($receiptJes === []) {
            return;
        }
        $splits = $this->receiptSplits(array_keys($receiptJes));

        foreach ($receiptJes as $receiptId => $jes) {
            foreach ($jes as $je) {
                $cash = (float) $je->total_debit - (float) $je->total_credit;
                $month = substr((string) $je->journal_date, 0, 7);
                $parts = $splits[$receiptId] ?? [['dept' => self::NONE, 'invoice_month' => null, 'net' => 1.0, 'tax' => 0.0]];
                foreach ($parts as $p) {
                    $row = ($p['invoice_month'] !== null && $p['invoice_month'] > $month) ? 'receipt_advance' : 'receipt_current';
                    if ($p['net'] > 0) {
                        $facts[] = ['row' => $row, 'month' => $month, 'dept' => $p['dept'], 'amount' => $cash * $p['net']];
                    }
                    if ($p['tax'] > 0) {
                        $facts[] = ['row' => 'receipt_tax', 'month' => $month, 'dept' => $p['dept'], 'amount' => $cash * $p['tax']];
                    }
                }
            }
        }
    }

    /**
     * Pecahan tiap penerimaan menurut faktur yang dilunasi: departemen, bulan faktur,
     * bagian pendapatan dan bagian PPN (total pecahan = 1).
     *
     * @param  int[]  $receiptIds
     * @return array<int,list<array{dept:string,invoice_month:?string,net:float,tax:float}>>
     */
    private function receiptSplits(array $receiptIds): array
    {
        $db = DB::connection('tenant');
        $alloc = [];
        $withheld = [];
        foreach ($db->table('sales_receipt_lines')->whereIn('sales_receipt_id', $receiptIds)->whereNotNull('sales_invoice_id')->get(['sales_receipt_id', 'sales_invoice_id', 'amount', 'withholding_amount']) as $l) {
            $withheld[(int) $l->sales_receipt_id][(int) $l->sales_invoice_id] = ($withheld[(int) $l->sales_receipt_id][(int) $l->sales_invoice_id] ?? 0.0) + (float) $l->withholding_amount;
            $alloc[(int) $l->sales_receipt_id][(int) $l->sales_invoice_id] = ($alloc[(int) $l->sales_receipt_id][(int) $l->sales_invoice_id] ?? 0.0) + (float) $l->amount;
        }
        foreach ($db->table('sales_receipts')->whereIn('id', $receiptIds)->whereNotNull('sales_invoice_id')->get(['id', 'sales_invoice_id', 'amount']) as $r) {
            if (! isset($alloc[(int) $r->id])) {
                $alloc[(int) $r->id][(int) $r->sales_invoice_id] = (float) $r->amount;
            }
        }

        $invoiceIds = [];
        foreach ($alloc as $perInvoice) {
            foreach (array_keys($perInvoice) as $id) {
                $invoiceIds[$id] = true;
            }
        }
        $invoiceIds = array_keys($invoiceIds);
        $months = $invoiceIds === [] ? collect() : $db->table('sales_invoices')->whereIn('id', $invoiceIds)->pluck('invoice_date', 'id');

        $weights = []; // invoice => dept => [total, tax]
        if ($invoiceIds !== []) {
            foreach ($db->table('sales_invoice_lines')->whereIn('sales_invoice_id', $invoiceIds)
                ->selectRaw('sales_invoice_id, department_id, SUM(line_total) as lt, SUM(tax_amount) as tx')
                ->groupBy('sales_invoice_id', 'department_id')->get() as $w) {
                $key = $w->department_id === null ? self::NONE : (string) (int) $w->department_id;
                $weights[(int) $w->sales_invoice_id][$key] = ['lt' => (float) $w->lt, 'tx' => (float) $w->tx];
            }
        }

        $out = [];
        foreach ($alloc as $receiptId => $perInvoice) {
            $total = array_sum($perInvoice);
            $parts = [];
            foreach ($perInvoice as $invoiceId => $amount) {
                $share = $total > 0 ? $amount / $total : 0.0;
                // PPh yang dipotong pelanggan mengurangi bagian pendapatan, bukan PPN: PPN tetap diterima penuh.
                $grossUp = $amount > 0 ? 1 + ($withheld[$receiptId][$invoiceId] ?? 0.0) / $amount : 1.0;
                $invoiceMonth = isset($months[$invoiceId]) ? substr((string) $months[$invoiceId], 0, 7) : null;
                $w = $weights[$invoiceId] ?? [];
                $sumLt = array_sum(array_column($w, 'lt'));
                if ($sumLt <= 0) {
                    $parts[] = ['dept' => self::NONE, 'invoice_month' => $invoiceMonth, 'net' => $share, 'tax' => 0.0];

                    continue;
                }
                foreach ($w as $dept => $v) {
                    $deptShare = $share * $v['lt'] / $sumLt;
                    $taxFrac = $v['lt'] > 0 ? min(1.0, max(0.0, $v['tx'] / $v['lt'] * $grossUp)) : 0.0;
                    $parts[] = ['dept' => (string) $dept, 'invoice_month' => $invoiceMonth, 'net' => $deptShare * (1 - $taxFrac), 'tax' => $deptShare * $taxFrac];
                }
            }
            $out[$receiptId] = $parts;
        }

        return $out;
    }

    /**
     * @param  list<array<string,mixed>>  $facts
     * @param  list<object>  $refundJes
     */
    private function refundFacts(array &$facts, array $refundJes): void
    {
        if ($refundJes === []) {
            return;
        }
        $shares = $this->lookThroughShares($refundJes);
        foreach ($refundJes as $je) {
            $cash = (float) $je->total_credit - (float) $je->total_debit;
            $month = substr((string) $je->journal_date, 0, 7);
            foreach ($shares[(int) $je->je_id] ?? [self::NONE => 1.0] as $dept => $share) {
                $facts[] = ['row' => 'refund', 'month' => $month, 'dept' => (string) $dept, 'amount' => -$cash * $share];
            }
        }
    }

    /**
     * Penerimaan kas langsung / jurnal manual yang lawannya akun pendapatan.
     *
     * @param  list<array<string,mixed>>  $facts
     * @param  list<object>  $otherJes
     * @param  int[]  $cashAccountIds
     */
    private function otherIncomeFacts(array &$facts, array $otherJes, array $cashAccountIds): void
    {
        if ($otherJes === []) {
            return;
        }
        $rows = DB::connection('tenant')->table('journal_entry_lines as jel')
            ->join('chart_of_accounts as coa', 'coa.id', '=', 'jel.account_id')
            ->whereIn('jel.journal_entry_id', array_map(fn ($j) => (int) $j->je_id, $otherJes))
            ->whereNotIn('jel.account_id', $cashAccountIds)
            ->selectRaw('jel.journal_entry_id as je_id, jel.department_id, coa.account_type, SUM(jel.debit + jel.credit) as weight')
            ->groupBy('jel.journal_entry_id', 'jel.department_id', 'coa.account_type')
            ->get();

        $byJe = [];
        foreach ($rows as $r) {
            $byJe[(int) $r->je_id][] = $r;
        }

        foreach ($otherJes as $je) {
            $contras = $byJe[(int) $je->je_id] ?? [];
            $total = (float) array_sum(array_map(fn ($c) => (float) $c->weight, $contras));
            if ($total <= 0) {
                continue;
            }
            $cashIn = (float) $je->total_debit;
            $month = substr((string) $je->journal_date, 0, 7);
            foreach ($contras as $c) {
                if ($c->account_type !== 'revenue') {
                    continue;
                }
                $facts[] = [
                    'row' => 'other_income',
                    'month' => $month,
                    'dept' => $c->department_id === null ? self::NONE : (string) (int) $c->department_id,
                    'amount' => $cashIn * ((float) $c->weight) / $total,
                ];
            }
        }
    }

    /**
     * @param  list<array{row:string,month:string,dept:string,amount:float}>  $facts
     * @return array<string,mixed>
     */
    private function assemble(array $facts, string $start, string $end, bool $noCash): array
    {
        $months = [];
        $deptKeys = [];
        foreach ($facts as $f) {
            $months[$f['month']] = true;
            $deptKeys[$f['dept']] = true;
        }
        ksort($months);
        $monthKeys = array_keys($months);

        $series = fn () => ['total' => 0.0, 'by_month' => array_fill_keys($monthKeys, 0.0), 'by_department' => []];

        $rows = [];
        foreach (self::ROW_LABELS as $key => $label) {
            $rows[$key] = ['key' => $key, 'label' => $label, ...$series()];
        }
        $core = $series();
        $withAdvance = $series();

        $add = function (array &$s, array $f): void {
            $s['total'] += $f['amount'];
            $s['by_month'][$f['month']] += $f['amount'];
            $s['by_department'][$f['dept']] = ($s['by_department'][$f['dept']] ?? 0.0) + $f['amount'];
        };

        foreach ($facts as $f) {
            $add($rows[$f['row']], $f);
            if (in_array($f['row'], self::CORE, true)) {
                $add($core, $f);
                $add($withAdvance, $f);
            } elseif (in_array($f['row'], self::ADVANCE, true)) {
                $add($withAdvance, $f);
            }
        }

        $round = function (array $s): array {
            $s['total'] = round($s['total'], 2);
            $s['by_month'] = array_map(fn ($v) => round($v, 2), $s['by_month']);
            $s['by_department'] = array_map(fn ($v) => round($v, 2), $s['by_department']);

            return $s;
        };

        return [
            'valid' => true,
            'filter' => ['start_date' => $start, 'end_date' => $end],
            'months' => $monthKeys,
            'departments' => $this->departmentColumns(array_keys($deptKeys)),
            'rows' => array_map($round, array_values($rows)),
            'income_without_advance' => ['label' => 'Pendapatan basis kas (tanpa pembayaran di muka)', ...$round($core)],
            'income_with_advance' => ['label' => 'Total termasuk pembayaran di muka dan uang muka', ...$round($withAdvance)],
            'notes' => $noCash ? ['no_cash_accounts' => true] : [],
        ];
    }
}
