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

        $invoices = $this->invoiceParts(array_merge([], ...array_map('array_keys', array_values($alloc))));

        $out = [];
        foreach ($alloc as $receiptId => $perInvoice) {
            $total = array_sum($perInvoice);
            $parts = [];
            foreach ($perInvoice as $invoiceId => $amount) {
                $share = $total > 0 ? $amount / $total : 0.0;
                // PPh yang dipotong pelanggan mengurangi bagian pendapatan, bukan PPN: PPN tetap diterima penuh.
                $grossUp = $amount > 0 ? 1 + ($withheld[$receiptId][$invoiceId] ?? 0.0) / $amount : 1.0;
                foreach ($invoices[$invoiceId] ?? [] as $part) {
                    $tax = min(1.0, $part['tax'] * $grossUp);
                    $parts[] = ['dept' => $part['dept'], 'invoice_month' => $part['invoice_month'], 'net' => $share * $part['share'] * (1 - $tax), 'tax' => $share * $part['share'] * $tax];
                }
            }
            $out[$receiptId] = $parts;
        }

        return $out;
    }

    /**
     * Isi tiap faktur: porsi per departemen, bulan faktur, dan bagian PPN. Piutang yang dicatat lewat jurnal dipecah
     * menurut akun lawannya; hanya bagian yang lawannya akun pendapatan yang dihitung sebagai pendapatan.
     *
     * @param  int[]  $invoiceIds
     * @return array<int,list<array{dept:string,invoice_month:?string,share:float,tax:float}>>
     */
    private function invoiceParts(array $invoiceIds): array
    {
        $invoiceIds = array_values(array_unique($invoiceIds));
        if ($invoiceIds === []) {
            return [];
        }
        $db = DB::connection('tenant');
        $invoices = $db->table('sales_invoices')->whereIn('id', $invoiceIds)->get(['id', 'invoice_date', 'from_journal', 'journal_entry_id']);
        $lines = $db->table('sales_invoice_lines')->whereIn('sales_invoice_id', $invoiceIds)
            ->selectRaw('sales_invoice_id, department_id, SUM(line_total) as lt, SUM(tax_amount) as tx')
            ->groupBy('sales_invoice_id', 'department_id')->get()->groupBy('sales_invoice_id');
        $contras = $db->table('journal_entry_lines as jel')->join('chart_of_accounts as coa', 'coa.id', '=', 'jel.account_id')
            ->whereIn('jel.journal_entry_id', $invoices->where('from_journal', true)->pluck('journal_entry_id')->filter()->all())
            ->where('jel.credit', '>', 0)
            ->selectRaw('jel.journal_entry_id, jel.department_id, coa.account_type, SUM(jel.credit) as amount')
            ->groupBy('jel.journal_entry_id', 'jel.department_id', 'coa.account_type')->get()->groupBy('journal_entry_id');

        $out = [];
        foreach ($invoices as $invoice) {
            $id = (int) $invoice->id;
            $month = substr((string) $invoice->invoice_date, 0, 7);
            $out[$id] = [];
            $dept = fn (object $row): string => $row->department_id === null ? self::NONE : (string) (int) $row->department_id;
            if ($invoice->from_journal) {
                $rows = $contras->get($invoice->journal_entry_id, collect());
                $total = (float) $rows->sum('amount');
                foreach ($rows->where('account_type', 'revenue') as $row) {
                    $out[$id][] = ['dept' => $dept($row), 'invoice_month' => $month, 'share' => (float) $row->amount / $total, 'tax' => 0.0];
                }

                continue;
            }
            $rows = $lines->get($id, collect());
            $total = (float) $rows->sum('lt');
            if ($total <= 0) {
                $out[$id][] = ['dept' => self::NONE, 'invoice_month' => $month, 'share' => 1.0, 'tax' => 0.0];

                continue;
            }
            foreach ($rows as $row) {
                $out[$id][] = [
                    'dept' => $dept($row), 'invoice_month' => $month, 'share' => (float) $row->lt / $total,
                    'tax' => (float) $row->lt > 0 ? max(0.0, (float) $row->tx / (float) $row->lt) : 0.0,
                ];
            }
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

        $settled = $this->settledInvoices(array_map(fn ($j) => (int) $j->je_id, $otherJes));
        $invoices = $this->invoiceParts(array_merge([], ...array_map('array_keys', array_values($settled))));

        foreach ($otherJes as $je) {
            $contras = $byJe[(int) $je->je_id] ?? [];
            $total = (float) array_sum(array_map(fn ($c) => (float) $c->weight, $contras));
            if ($total <= 0) {
                continue;
            }
            $cashIn = (float) $je->total_debit;
            $month = substr((string) $je->journal_date, 0, 7);
            foreach ($settled[(int) $je->je_id] ?? [] as $invoiceId => $amount) {
                foreach ($invoices[$invoiceId] ?? [] as $part) {
                    $row = $part['invoice_month'] > $month ? 'receipt_advance' : 'receipt_current';
                    $cash = $cashIn * $amount / $total * $part['share'];
                    $facts[] = ['row' => $row, 'month' => $month, 'dept' => $part['dept'], 'amount' => $cash * (1 - $part['tax'])];
                    if ($part['tax'] > 0) {
                        $facts[] = ['row' => 'receipt_tax', 'month' => $month, 'dept' => $part['dept'], 'amount' => $cash * $part['tax']];
                    }
                }
            }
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
     * Faktur yang dilunasi lewat Jurnal Umum atau dokumen kas.
     *
     * @param  int[]  $journalIds
     * @return array<int,array<int,float>> jurnal => faktur => jumlah
     */
    private function settledInvoices(array $journalIds): array
    {
        $out = [];
        foreach (DB::connection('tenant')->table('journal_settlements')->where('status', 'posted')->whereNotNull('sales_invoice_id')->whereIn('journal_entry_id', $journalIds)->get(['journal_entry_id', 'sales_invoice_id', 'amount']) as $row) {
            $out[(int) $row->journal_entry_id][(int) $row->sales_invoice_id] = ($out[(int) $row->journal_entry_id][(int) $row->sales_invoice_id] ?? 0.0) + (float) $row->amount;
        }

        return $out;
    }

    /**
     * Kas masuk untuk faktur yang dicatat lewat Jurnal Umum atau dokumen kas, bukan lewat Penerimaan Penjualan.
     */
    public function invoiceCashViaJournals(string $start, string $end): float
    {
        $cashIds = array_map(fn ($a) => (int) $a['account_id'], $this->getCashAccounts());
        $journals = DB::connection('tenant')->table('journal_settlements')->where('status', 'posted')->whereNotNull('sales_invoice_id')
            ->whereDate('settlement_date', '>=', $start)->whereDate('settlement_date', '<=', $end)
            ->groupBy('journal_entry_id')->selectRaw('journal_entry_id, SUM(amount) as amount')->pluck('amount', 'journal_entry_id');
        if ($journals->isEmpty() || $cashIds === []) {
            return 0.0;
        }

        return round((float) $this->baseReportableCashLineQuery()->whereIn('je.id', $journals->keys()->all())
            ->groupBy('je.id')
            ->selectRaw('je.id, SUM(CASE WHEN jel.account_id IN ('.implode(',', $cashIds).') THEN jel.debit ELSE 0 END) as cash, SUM(CASE WHEN jel.account_id IN ('.implode(',', $cashIds).') THEN 0 ELSE jel.debit + jel.credit END) as contra')
            ->get()
            ->sum(fn (object $row): float => (float) $row->contra > 0 ? (float) $row->cash * (float) $journals[$row->id] / (float) $row->contra : 0.0), 2);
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
