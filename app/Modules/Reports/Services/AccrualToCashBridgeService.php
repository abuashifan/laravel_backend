<?php

namespace App\Modules\Reports\Services;

use App\Modules\Accounting\Support\ControlAccounts;
use App\Modules\MasterData\Models\AccountMapping;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Jembatan Akrual ke Kas (sisi pendapatan).
 *
 * Menjelaskan kenapa pendapatan di Laba Rugi tidak sama dengan uang yang diterima
 * dari pelanggan. Semua angka dibaca dari buku besar (jurnal terposting) dan
 * ujungnya dicocokkan dengan mutasi kas sebenarnya; selisih ditampilkan, tidak
 * disembunyikan.
 *
 *   Pendapatan di Laba Rugi
 *   − pendapatan di luar faktur (jurnal, penerimaan kas langsung)
 *   = pendapatan penjualan bersih dari faktur dan retur
 *   + PPN dan pungutan lain pada faktur
 *   = tagihan bersih
 *   − kenaikan piutang usaha
 *   − diskon pelunasan (bukan kas)
 *   − PPh yang dipotong pelanggan (bukan kas)
 *   − uang muka yang dipakai melunasi faktur (bukan kas)
 *   = kas diterima dari faktur, setelah retur dan pengembalian dana
 *   + uang muka pelanggan diterima (bersih)
 *   + pendapatan lain diterima tunai
 *   = penerimaan kas dari pelanggan
 */
class AccrualToCashBridgeService extends CashFlowDirectService
{
    public function __construct(
        LedgerBalanceCalculator $balanceCalculator,
        private readonly CashBasisIncomeService $cashBasis,
        ?ReportVisibilityService $visibilityService = null,
    ) {
        parent::__construct($balanceCalculator, $visibilityService);
    }

    /**
     * @param  array{start_date:string,end_date:string}  $filters
     * @return array<string,mixed>
     */
    public function getBridge(array $filters): array
    {
        $start = (string) $filters['start_date'];
        $end = (string) $filters['end_date'];

        $cashIds = array_map(fn ($a) => (int) $a['account_id'], $this->getCashAccounts());
        $arIds = $this->receivableAccountIds();
        $revenueIds = DB::connection('tenant')->table('chart_of_accounts')->where('account_type', 'revenue')->pluck('id')->map(fn ($v) => (int) $v)->all();

        $revenue = $this->net($start, $end, $revenueIds, null, 'credit');
        $revenueFromInvoices = $this->net($start, $end, $revenueIds, ['sales_invoice', 'sales_return'], 'credit');
        // Diskon pelunasan yang dibukukan ke akun bertipe pendapatan (mis. Diskon Penjualan) ikut mengurangi laba rugi.
        $revenueFromReceipts = $this->net($start, $end, $revenueIds, ['sales_receipt'], 'credit');
        $otherRevenue = $revenue - $revenueFromInvoices - $revenueFromReceipts;
        $billed = $this->net($start, $end, $arIds, ['sales_invoice', 'sales_return'], 'debit');
        $arChange = $this->net($start, $end, $arIds, null, 'debit');
        $arOpening = $this->openingNet($start, $arIds);

        // Diskon pelunasan: piutang berkurang lebih banyak daripada kas yang masuk.
        $receiptArCredit = $this->net($start, $end, $arIds, ['sales_receipt'], 'credit');
        $receiptCash = $this->net($start, $end, $cashIds, ['sales_receipt'], 'debit');
        $withheld = (float) DB::connection('tenant')->table('sales_receipt_lines as l')->join('sales_receipts as r', 'r.id', '=', 'l.sales_receipt_id')
            ->where('r.status', 'posted')->whereDate('r.receipt_date', '>=', $start)->whereDate('r.receipt_date', '<=', $end)->sum('l.withholding_amount');
        $settlementDiscount = $receiptArCredit - $receiptCash - $withheld;

        $depositUsed = $this->net($start, $end, $arIds, ['customer_deposit_allocation'], 'credit');
        $depositNet = $this->net($start, $end, $cashIds, ['customer_deposit'], 'debit');

        $rows = $this->cashBasis->totalsByRow($start, $end);
        $otherCash = $rows['other_income'];

        // Piutang dari baris Jurnal Umum dan dokumen kas. Bagian yang diterima tunai tetap kas dari faktur.
        $journalCash = $this->cashBasis->invoiceCashViaJournals($start, $end);
        $journalReceivable = $this->net($start, $end, $arIds, ControlAccounts::USER_SOURCES, 'debit') + $journalCash;

        $fromInvoices = $billed + $journalReceivable - $arChange - $settlementDiscount - $withheld - $depositUsed;
        $total = $fromInvoices + $depositNet + $otherCash;

        // Cek independen ke kas: mutasi akun kas dari sumber yang sama.
        $actualCash = $this->net($start, $end, $cashIds, ['sales_receipt', 'sales_return_refund', 'customer_deposit'], 'debit') + $journalCash + $otherCash;
        $difference = $actualCash - $total;

        $lines = [
            $this->line('profit_loss_revenue', 'Pendapatan di Laba Rugi', $revenue),
            $this->line('non_invoice_revenue', 'Dikurangi: pendapatan lain di luar faktur (jurnal, penerimaan kas langsung)', -$otherRevenue),
            $this->line('receipt_discount_revenue', 'Ditambah kembali: diskon pelunasan yang sudah mengurangi pendapatan di Laba Rugi', -$revenueFromReceipts),
            $this->line('invoice_revenue', 'Pendapatan penjualan bersih dari faktur dan retur', $revenueFromInvoices, 'subtotal'),
            $this->line('tax', 'Ditambah: PPN dan pungutan lain pada faktur', $billed - $revenueFromInvoices),
            $this->line('billed', 'Tagihan bersih (faktur dikurangi retur)', $billed, 'subtotal'),
            ...(abs($journalReceivable) < 0.005 ? [] : [$this->line('journal_receivable', 'Ditambah: piutang yang dicatat lewat jurnal (bukan dari faktur, bukan kas)', $journalReceivable)]),
            $this->line('ar_increase', 'Dikurangi: kenaikan piutang usaha (faktur belum tertagih, dikurangi tagihan lama yang tertagih)', -$arChange),
            $this->line('settlement_discount', 'Dikurangi: diskon pelunasan (bukan kas)', -$settlementDiscount),
            $this->line('withheld_tax', 'Dikurangi: PPh yang dipotong pelanggan (bukan kas)', -$withheld),
            $this->line('deposit_used', 'Dikurangi: uang muka yang dipakai melunasi faktur (kasnya sudah diterima lebih dulu)', -$depositUsed),
            $this->line('cash_from_invoices', 'Kas diterima dari faktur, setelah retur dan pengembalian dana', $fromInvoices, 'subtotal'),
            $this->line('deposit_received', 'Ditambah: uang muka pelanggan diterima (bersih dari pengembalian)', $depositNet),
            $this->line('other_cash_income', 'Ditambah: pendapatan lain diterima tunai', $otherCash),
            $this->line('total_cash', 'Penerimaan kas dari pelanggan', $total, 'total'),
        ];

        return [
            'valid' => true,
            'filter' => ['start_date' => $start, 'end_date' => $end],
            'lines' => $lines,
            'receivable' => [
                'opening_balance' => round($arOpening, 2),
                'closing_balance' => round($arOpening + $arChange, 2),
                'change' => round($arChange, 2),
            ],
            'check' => [
                'cash_per_ledger' => round($actualCash, 2),
                'difference' => round($difference, 2),
                'balanced' => abs($difference) < 0.01,
            ],
            'notes' => $cashIds === [] ? ['no_cash_accounts' => true] : [],
        ];
    }

    /**
     * @return array{key:string,label:string,amount:float,type:string}
     */
    private function line(string $key, string $label, float $amount, string $type = 'item'): array
    {
        return ['key' => $key, 'label' => $label, 'amount' => round($amount, 2) + 0.0, 'type' => $type];
    }

    /**
     * Akun piutang: pemetaan akun dan akun piutang yang tersimpan di faktur.
     *
     * @return int[]
     */
    private function receivableAccountIds(): array
    {
        $fromMapping = AccountMapping::query()->whereIn('mapping_key', ['sales.accounts_receivable', 'accounts_receivable'])->pluck('account_id')->all();
        $fromInvoices = DB::connection('tenant')->table('sales_invoices')->whereNotNull('ar_account_id')->distinct()->pluck('ar_account_id')->all();

        return array_values(array_unique(array_map('intval', array_merge($fromMapping, $fromInvoices))));
    }

    /**
     * Mutasi bersih akun dalam periode: debit−kredit ('debit') atau kredit−debit ('credit').
     *
     * @param  int[]  $accountIds
     * @param  list<string>|null  $sourceTypes
     */
    private function net(string $start, string $end, array $accountIds, ?array $sourceTypes, string $positive): float
    {
        if ($accountIds === []) {
            return 0.0;
        }
        $q = $this->lines($accountIds, $sourceTypes)
            ->whereDate('je.journal_date', '>=', $start)->whereDate('je.journal_date', '<=', $end);

        return $this->sum($q, $positive);
    }

    /**
     * @param  int[]  $accountIds
     */
    private function openingNet(string $start, array $accountIds): float
    {
        if ($accountIds === []) {
            return 0.0;
        }

        return $this->sum($this->lines($accountIds, null)->whereDate('je.journal_date', '<', $start), 'debit');
    }

    /**
     * @param  int[]  $accountIds
     * @param  list<string>|null  $sourceTypes
     */
    private function lines(array $accountIds, ?array $sourceTypes): Builder
    {
        $q = $this->baseReportableCashLineQuery()->whereIn('jel.account_id', $accountIds);
        if ($sourceTypes !== null) {
            $q->whereIn('je.source_type', $sourceTypes);
        }

        return $q;
    }

    private function sum(Builder $q, string $positive): float
    {
        $row = $q->selectRaw('COALESCE(SUM(jel.debit), 0) as d, COALESCE(SUM(jel.credit), 0) as c')->first();
        $d = (float) ($row->d ?? 0);
        $c = (float) ($row->c ?? 0);

        return $positive === 'debit' ? $d - $c : $c - $d;
    }
}
