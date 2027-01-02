<?php

namespace App\Modules\Reports\Services\Tax;

use App\Modules\Reports\Services\ReportQueryService;
use App\Shared\Models\CompanyModuleSetting;
use App\Shared\Tenant\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Selisih Omzet dan PPN.
 *
 * Kantor pajak membandingkan pendapatan di laporan PPh dengan dasar PPN (DPP) di laporan PPN. Laporan ini
 * menjelaskan selisihnya, dari pendapatan di Laba Rugi sampai DPP di laporan PPN Keluaran:
 *
 *   Pendapatan di Laba Rugi
 *   − pendapatan di luar faktur, dan penjualan Kasir
 *   + retur dan diskon pelunasan (mengurangi pendapatan, tidak mengurangi laporan PPN Keluaran)
 *   − faktur tanpa PPN, faktur kena PPN yang diretur penuh
 *   − bagian faktur kena PPN yang bukan dasar PPN (LPG 3 kg, barang tanpa PPN)
 *   = DPP di laporan PPN Keluaran
 *
 * Sisi pendapatan dibaca dari buku besar dan sisi faktur dari dokumennya, jadi keduanya saling memeriksa.
 * Sisa yang tidak terjelaskan ditampilkan sebagai baris sendiri.
 */
class IncomeVatDifferenceService
{
    private const OTHER_INCOME = 'other_income';

    private const POS = 'pos_sales';

    private const RETURNS = 'sales_returns';

    private const SETTLEMENT_DISCOUNT = 'settlement_discount';

    private const UNTAXED_WITH_REASON = 'untaxed_with_reason';

    private const UNTAXED_WITHOUT_REASON = 'untaxed_without_reason';

    private const LPG_MARGIN = 'lpg_margin';

    private const UNTAXED_GOODS = 'untaxed_goods';

    public const LINES_WITH_DOCUMENTS = [
        self::OTHER_INCOME, self::POS, self::RETURNS, self::SETTLEMENT_DISCOUNT,
        self::UNTAXED_WITH_REASON, self::UNTAXED_WITHOUT_REASON, self::LPG_MARGIN, self::UNTAXED_GOODS,
    ];

    /** Jurnal yang punya baris sendiri di laporan ini; selain itu dihitung sebagai pendapatan di luar faktur. */
    private const LEDGER_SOURCES = [
        self::POS => 'pos_shift',
        self::RETURNS => 'sales_return',
        self::SETTLEMENT_DISCOUNT => 'sales_receipt',
    ];

    public function __construct(
        private readonly ReportQueryService $queries,
        private readonly OutputVatReportService $outputVat,
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * @param  array{start_date:string,end_date:string}  $filters
     * @return array<string,mixed>
     */
    public function getReport(array $filters): array
    {
        [$start, $end] = [(string) $filters['start_date'], (string) $filters['end_date']];
        $isTaxableCompany = $this->isTaxableCompany();
        $revenue = $this->net($this->revenueLines($start, $end));
        $vatBase = (float) $this->outputVat->getReport($filters)['totals']['dpp'];
        $invoices = $this->invoices($start, $end)->groupBy('line');

        $lines = [];
        $explained = 0.0;
        foreach ($this->definitions($isTaxableCompany) as $key => $definition) {
            if ($definition['source'] === 'invoice') {
                $rows = $invoices->get($key, collect());
                [$amount, $count] = [-(float) $rows->sum('amount'), $rows->count()];
            } elseif ($definition['source'] === 'return') {
                $rows = $this->returnRows($start, $end);
                [$amount, $count] = [(float) $rows->sum('amount'), $rows->count()];
            } else {
                $query = $this->ledgerLines($key, $start, $end);
                $amount = -$this->net(clone $query);
                $count = $query->distinct()->count('je.id');
            }
            $amount = round($amount, 2) + 0.0;
            $explained += $amount;
            if ($count > 0 && ($amount !== 0.0 || $definition['source'] === 'invoice')) {
                $lines[] = ['key' => $key, 'label' => $definition['label'], 'amount' => $amount, 'needs_check' => $definition['needs_check'], 'explanation' => $definition['explanation'], 'document_count' => $count];
            }
        }

        $unexplained = round($vatBase - $revenue - $explained, 2) + 0.0;

        return [
            'filter' => ['start_date' => $start, 'end_date' => $end],
            'is_taxable_company' => $isTaxableCompany,
            'revenue' => round($revenue, 2) + 0.0,
            'vat_base' => round($vatBase, 2),
            'difference' => round($revenue - $vatBase, 2) + 0.0,
            'lines' => $lines,
            'unexplained' => abs($unexplained) < 0.01 ? 0.0 : $unexplained,
            'notes' => $this->notes($start, $end),
        ];
    }

    /**
     * Transaksi yang membentuk satu baris laporan. Jumlahnya selalu sama dengan angka di baris itu.
     *
     * @param  array{start_date:string,end_date:string,line:string}  $filters
     * @return array{line:string,label:string,rows:list<array<string,mixed>>,total:float}
     */
    public function getDocuments(array $filters): array
    {
        [$start, $end, $key] = [(string) $filters['start_date'], (string) $filters['end_date'], (string) $filters['line']];
        $definition = $this->definitions($this->isTaxableCompany())[$key];

        $rows = match ($definition['source']) {
            'invoice' => $this->invoices($start, $end)->where('line', $key)->map(fn (array $row): array => [
                'type' => 'invoice', 'id' => $row['id'], 'number' => $row['number'], 'date' => $row['date'],
                'description' => $row['customer_name'], 'untaxed_reason' => $row['untaxed_reason'], 'amount' => round(-$row['amount'], 2) + 0.0,
            ]),
            'return' => $this->returnRows($start, $end),
            default => $this->journalRows($key, $start, $end)->map(fn (object $row): array => [
                'type' => 'journal', 'id' => (int) $row->id, 'number' => (string) ($row->source_number ?? $row->journal_number), 'date' => substr((string) $row->journal_date, 0, 10),
                'description' => $row->description, 'untaxed_reason' => null, 'amount' => round((float) $row->amount, 2) + 0.0,
            ]),
        };
        $rows = $rows->values()->all();

        return ['line' => $key, 'label' => $definition['label'], 'rows' => $rows, 'total' => round(array_sum(array_column($rows, 'amount')), 2) + 0.0];
    }

    /**
     * Urutan, sebutan, dan penjelasan tiap penyebab. `needs_check` bukan berarti salah, hanya perlu dilihat lagi.
     *
     * @return array<string,array{source:string,label:string,needs_check:bool,explanation:string}>
     */
    private function definitions(bool $isTaxableCompany): array
    {
        $line = fn (string $source, string $label, bool $needsCheck, string $explanation): array => ['source' => $source, 'label' => $label, 'needs_check' => $needsCheck, 'explanation' => $explanation];

        return [
            self::OTHER_INCOME => $line('ledger', 'Pendapatan di luar faktur', $isTaxableCompany, 'Dicatat lewat jurnal atau penerimaan kas, misalnya bunga bank. Lihat isinya: penjualan yang kena PPN sebaiknya dibuat lewat faktur supaya PPN-nya ikut dihitung.'),
            self::POS => $line('ledger', 'Penjualan Kasir', $isTaxableCompany, 'Rekap Kasir masuk ke pendapatan, tetapi tidak masuk ke laporan PPN Keluaran. Bila Kasir memungut PPN, PPN itu perlu ditambahkan sendiri saat lapor.'),
            self::RETURNS => $line('return', 'Retur yang tidak mengurangi dasar PPN', false, 'Barang yang diretur berasal dari faktur tanpa PPN atau LPG 3 kg, jadi pendapatannya berkurang lebih banyak daripada dasar PPN-nya. Bisa juga karena akun Retur Penjualan bertipe beban. Retur barang kena PPN biasa sudah mengurangi keduanya dan tidak tampil di sini.'),
            self::SETTLEMENT_DISCOUNT => $line('ledger', 'Diskon saat pelunasan', false, 'Potongan yang diberikan waktu pelanggan membayar mengurangi pendapatan, tetapi tidak mengubah PPN di fakturnya.'),
            self::UNTAXED_WITH_REASON => $line('invoice', 'Faktur tanpa PPN, alasan sudah diisi', false, 'Tidak masuk laporan PPN Keluaran. Alasan yang tertulis membantu menjelaskan selisih ini bila ditanya.'),
            self::UNTAXED_WITHOUT_REASON => $line('invoice', $isTaxableCompany ? 'Faktur tanpa PPN, belum ada alasan' : 'Faktur tanpa PPN', $isTaxableCompany, $isTaxableCompany
                ? 'Bila barang atau jasanya kena PPN, kantor pajak bisa menagih PPN-nya ditambah denda 1% dari nilai jual. Bila memang tidak kena PPN, isi alasannya supaya mudah dijelaskan.'
                : 'Perusahaan ini bukan PKP, jadi penjualan tanpa PPN memang seharusnya begitu.'),
            self::LPG_MARGIN => $line('invoice', 'LPG 3 kg: PPN hanya dari selisih harga', false, 'Dasar PPN LPG 3 kg hanya selisih harga jual di atas HJE (harga jual eceran yang ditetapkan pemerintah), bukan seluruh harga jual.'),
            self::UNTAXED_GOODS => $line('invoice', 'Barang tanpa PPN di dalam faktur kena PPN', $isTaxableCompany, 'Pajak% baris barangnya 0, jadi nilainya tidak masuk dasar PPN. Pastikan barang itu memang tidak kena PPN.'),
        ];
    }

    /**
     * Hal yang tidak mengubah selisih di atas, tetapi bisa membuat laporan ke kantor pajak berbeda.
     *
     * @return list<array{key:string,label:string,amount:float,explanation:string}>
     */
    private function notes(string $start, string $end): array
    {
        $db = DB::connection('tenant');
        $deposits = (float) $db->table('customer_deposits')->whereNotIn('status', ['draft', 'approved', 'void', 'refunded'])
            ->whereDate('deposit_date', '>=', $start)->whereDate('deposit_date', '<=', $end)->sum('amount');
        $discount = (float) $this->invoiceQuery($start, $end)->sum(DB::raw('si.subtotal_before_discount - si.subtotal_after_discount'));

        $returned = (float) $this->outputVat->taxedReturns(['start_date' => $start, 'end_date' => $end])->sum('dpp');

        return array_values(array_filter([
            ['key' => 'taxed_returns', 'label' => 'Retur yang mengurangi dasar PPN', 'amount' => round($returned, 2), 'explanation' => 'Sudah dikurangkan di atas. Retur mengurangi PPN di bulan barang dikembalikan, asalkan pembeli membuat nota retur di Coretax. Cocokkan sebelum lapor.'],
            ['key' => 'customer_deposits', 'label' => 'Uang muka pelanggan diterima di periode ini', 'amount' => round($deposits, 2), 'explanation' => 'Untuk penjualan yang kena PPN, faktur pajak dibuat saat uang muka diterima, bukan menunggu barang dikirim. Finlite menghitung PPN saat faktur dibuat, jadi bulan lapornya bisa berbeda.'],
            ['key' => 'invoice_discount', 'label' => 'Diskon di faktur', 'amount' => round($discount, 2), 'explanation' => 'Sudah mengurangi dasar PPN. Bila perusahaan memakai PPh final UMKM 0,5%, omzetnya dihitung sebelum diskon, jadi angka omzet PPh lebih besar.'],
        ], fn (array $note): bool => $note['amount'] > 0));
    }

    /**
     * Faktur yang sebagian atau seluruh nilainya tidak masuk dasar PPN, dengan nama baris laporannya.
     *
     * @return Collection<int,array{id:int,number:string,date:string,customer_name:?string,untaxed_reason:?string,line:string,amount:float}>
     */
    private function invoices(string $start, string $end): Collection
    {
        $marginInvoices = DB::connection('tenant')->table('sales_invoice_lines')->whereNotNull('tax_reference_price')->select('sales_invoice_id')->distinct();

        return $this->invoiceQuery($start, $end)
            ->leftJoin('contacts as c', 'c.id', '=', 'si.customer_id')
            ->leftJoinSub($marginInvoices, 'm', 'm.sales_invoice_id', '=', 'si.id')
            ->orderBy('si.invoice_date')->orderBy('si.id')
            ->get(['si.id', 'si.invoice_number', 'si.invoice_date', 'si.is_taxable', 'si.tax_total', 'si.tax_base_total', 'si.subtotal_after_discount', 'si.untaxed_reason', 'c.name as customer_name', 'm.sales_invoice_id as margin_id'])
            ->map(function (object $invoice): ?array {
                $net = (float) $invoice->subtotal_after_discount;
                $amount = $net;
                if (! $invoice->is_taxable && (float) $invoice->tax_total <= 0) {
                    $line = $invoice->untaxed_reason !== null ? self::UNTAXED_WITH_REASON : self::UNTAXED_WITHOUT_REASON;
                } else {
                    $line = $invoice->margin_id !== null ? self::LPG_MARGIN : self::UNTAXED_GOODS;
                    $amount = $invoice->tax_base_total === null ? 0.0 : $net - (float) $invoice->tax_base_total;
                }

                return abs($amount) < 0.005 ? null : [
                    'id' => (int) $invoice->id, 'number' => (string) $invoice->invoice_number, 'date' => substr((string) $invoice->invoice_date, 0, 10),
                    'customer_name' => $invoice->customer_name, 'untaxed_reason' => $invoice->untaxed_reason, 'line' => $line, 'amount' => round($amount, 2),
                ];
            })
            ->filter()
            ->values();
    }

    private function invoiceQuery(string $start, string $end): Builder
    {
        return DB::connection('tenant')->table('sales_invoices as si')
            ->where('si.from_journal', false)
            ->whereIn('si.status', OutputVatReportService::POSTED_STATUSES)
            ->whereDate('si.invoice_date', '>=', $start)->whereDate('si.invoice_date', '<=', $end);
    }

    /** @return Collection<int,object> */
    private function journalRows(string $key, string $start, string $end): Collection
    {
        return $this->ledgerLines($key, $start, $end)
            ->groupBy('je.id', 'je.journal_number', 'je.source_number', 'je.journal_date', 'je.description')
            ->orderBy('je.journal_date')->orderBy('je.id')
            ->selectRaw('je.id, je.journal_number, je.source_number, je.journal_date, je.description, SUM(jel.debit) - SUM(jel.credit) as amount')
            ->get();
    }

    /**
     * Retur yang mengurangi pendapatan dan dasar PPN dengan jumlah berbeda; yang sama besar tidak ikut.
     *
     * @return Collection<int,array<string,mixed>>
     */
    private function returnRows(string $start, string $end): Collection
    {
        $journals = $this->journalRows(self::RETURNS, $start, $end)->keyBy('id');
        $taxed = $this->outputVat->taxedReturns(['start_date' => $start, 'end_date' => $end])->keyBy('journal_entry_id');

        return $journals->keys()->merge($taxed->keys())->unique()->map(function (int $journalId) use ($journals, $taxed): array {
            [$journal, $return] = [$journals->get($journalId), $taxed->get($journalId)];

            return [
                'type' => 'journal', 'id' => $journalId,
                'number' => (string) ($return->return_number ?? $journal->source_number ?? $journal->journal_number),
                'date' => substr((string) ($return->return_date ?? $journal->journal_date), 0, 10),
                'description' => $return->customer_name ?? $journal->description ?? null, 'untaxed_reason' => null,
                'amount' => round((float) ($journal->amount ?? 0) - (float) ($return->dpp ?? 0), 2) + 0.0,
            ];
        })->filter(fn (array $row): bool => $row['amount'] !== 0.0)->sortBy([['date', 'asc'], ['id', 'asc']])->values();
    }

    private function ledgerLines(string $key, string $start, string $end): Builder
    {
        $query = $this->revenueLines($start, $end);

        return $key === self::OTHER_INCOME
            ? $query->where(fn (Builder $q) => $q->whereNull('je.source_type')->orWhereNotIn('je.source_type', ['sales_invoice', ...array_values(self::LEDGER_SOURCES)]))
            : $query->where('je.source_type', self::LEDGER_SOURCES[$key]);
    }

    private function revenueLines(string $start, string $end): Builder
    {
        return $this->queries->reportableJournalLinesQuery()
            ->join('chart_of_accounts as coa', 'coa.id', '=', 'jel.account_id')
            ->where('coa.account_type', 'revenue')
            ->whereDate('je.journal_date', '>=', $start)->whereDate('je.journal_date', '<=', $end);
    }

    private function net(Builder $lines): float
    {
        $row = $lines->selectRaw('COALESCE(SUM(jel.credit), 0) - COALESCE(SUM(jel.debit), 0) as amount')->first();

        return (float) ($row->amount ?? 0);
    }

    private function isTaxableCompany(): bool
    {
        return (bool) CompanyModuleSetting::query()->where('company_id', $this->tenantContext->company()?->id)->value('tax_enabled');
    }
}
