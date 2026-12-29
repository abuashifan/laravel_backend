<?php

namespace App\Modules\Reports\Services\Tax;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Daftar PPN Keluaran (Fase 11 T11.1).
 *
 * Sumber: faktur penjualan (sales_invoices) yang taxable & sudah diposting.
 * DPP = subtotal_after_discount, atau tax_base_total bila sebagian nilainya bukan dasar PPN (LPG 3 kg, barang tanpa PPN),
 * PPN = tax_total, Total = grand_total.
 * Status posted-family diikutkan: faktur yang sudah dibayar atau diretur seluruhnya tetap wajib muncul di
 * daftar PPN. Retur tidak mengubah fakturnya, tetapi menjadi baris minus pada tanggal retur, karena retur
 * mengurangi PPN di masa pajak saat barang dikembalikan (PMK 81/2024).
 */
class OutputVatReportService
{
    /** Status faktur yang dianggap final/terposting (punya jurnal). */
    public const POSTED_STATUSES = ['posted', 'partially_paid', 'paid', 'returned'];

    /**
     * @param  array{start_date?:string|null, end_date?:string|null}  $filters
     * @return array{rows: list<array<string,mixed>>, totals: array<string,mixed>, filter: array<string,mixed>}
     */
    public function getReport(array $filters): array
    {
        $invoices = DB::connection('tenant')->table('sales_invoices as si')
            ->leftJoin('contacts as c', 'c.id', '=', 'si.customer_id')
            // PPN yang diisi manual tidak ditandai is_taxable, tetapi tetap masuk akun PPN.
            ->where(fn ($q) => $q->where('si.is_taxable', '=', 1)->orWhere('si.tax_total', '>', 0))
            ->whereIn('si.status', self::POSTED_STATUSES)
            ->when($filters['start_date'] ?? null, fn ($q, $v) => $q->whereDate('si.invoice_date', '>=', $v))
            ->when($filters['end_date'] ?? null, fn ($q, $v) => $q->whereDate('si.invoice_date', '<=', $v))
            ->orderBy('si.invoice_date')
            ->orderBy('si.invoice_number')
            ->select([
                'si.id',
                'si.invoice_number',
                'si.invoice_date',
                'c.name as customer_name',
                DB::raw('COALESCE(si.tax_base_total, si.subtotal_after_discount) as dpp'),
                'si.tax_total as ppn',
                'si.grand_total as total',
            ])
            ->get()
            ->map(fn ($r) => [
                'type' => 'invoice',
                'id' => (int) $r->id,
                'invoice_number' => (string) $r->invoice_number,
                'invoice_date' => (string) $r->invoice_date,
                'customer_name' => $r->customer_name !== null ? (string) $r->customer_name : null,
                'dpp' => (float) $r->dpp,
                'ppn' => (float) $r->ppn,
                'total' => (float) $r->total,
                'source_invoice_number' => null,
            ]);

        $returns = $this->taxedReturns($filters)->map(fn (object $r) => [
            'type' => 'return',
            'id' => (int) $r->id,
            'invoice_number' => (string) $r->return_number,
            'invoice_date' => (string) $r->return_date,
            'customer_name' => $r->customer_name !== null ? (string) $r->customer_name : null,
            'dpp' => -(float) $r->dpp,
            'ppn' => -(float) $r->ppn,
            'total' => -(float) $r->total,
            'source_invoice_number' => (string) $r->invoice_number,
        ]);

        $rows = $invoices->concat($returns)->sortBy([['invoice_date', 'asc'], ['type', 'asc'], ['invoice_number', 'asc']])->values()->all();

        return [
            'rows' => $rows,
            'totals' => [
                'invoice_count' => $invoices->count(),
                'return_count' => $returns->count(),
                ...$this->sums(collect($rows)),
                'invoices' => $this->sums($invoices),
                'returns' => $this->sums($returns),
            ],
            'filter' => [
                'start_date' => $filters['start_date'] ?? null,
                'end_date' => $filters['end_date'] ?? null,
            ],
        ];
    }

    /**
     * Retur terposting dari faktur kena PPN, dengan bagian DPP yang ikut dikembalikan (angka positif).
     *
     * @param  array{start_date?:string|null, end_date?:string|null}  $filters
     * @return Collection<int,object>
     */
    public function taxedReturns(array $filters): Collection
    {
        // Sama dengan DPP fakturnya: selisih harga untuk LPG 3 kg, dan nol untuk barang tanpa PPN di faktur campuran.
        $dpp = 'CASE WHEN il.tax_reference_price IS NOT NULL THEN il.tax_base_amount * 1.0 * rl.quantity / NULLIF(il.quantity, 0)
            WHEN si.tax_base_total IS NOT NULL AND COALESCE(il.tax_rate, 0) <= 0 THEN 0
            ELSE rl.line_total - rl.tax_amount END';

        return DB::connection('tenant')->table('sales_returns as sr')
            ->join('sales_invoices as si', 'si.id', '=', 'sr.sales_invoice_id')
            ->join('sales_return_lines as rl', 'rl.sales_return_id', '=', 'sr.id')
            ->join('sales_invoice_lines as il', 'il.id', '=', 'rl.sales_invoice_line_id')
            ->leftJoin('contacts as c', 'c.id', '=', 'sr.customer_id')
            ->where(fn ($q) => $q->where('si.is_taxable', '=', 1)->orWhere('si.tax_total', '>', 0))
            ->where('sr.status', 'posted')
            ->when($filters['start_date'] ?? null, fn ($q, $v) => $q->whereDate('sr.return_date', '>=', $v))
            ->when($filters['end_date'] ?? null, fn ($q, $v) => $q->whereDate('sr.return_date', '<=', $v))
            ->groupBy('sr.id', 'sr.return_number', 'sr.return_date', 'sr.journal_entry_id', 'sr.tax_total', 'sr.grand_total', 'si.invoice_number', 'c.name')
            ->orderBy('sr.return_date')->orderBy('sr.id')
            ->select(['sr.id', 'sr.return_number', 'sr.return_date', 'sr.journal_entry_id', 'sr.tax_total as ppn', 'sr.grand_total as total', 'si.invoice_number', 'c.name as customer_name'])
            ->selectRaw("ROUND(SUM({$dpp}), 2) as dpp")
            ->get();
    }

    /**
     * @param  Collection<int,array<string,mixed>>  $rows
     * @return array{dpp:float,ppn:float,total:float}
     */
    private function sums(Collection $rows): array
    {
        return array_map(fn (string $key): float => round((float) $rows->sum($key), 2) + 0.0, ['dpp' => 'dpp', 'ppn' => 'ppn', 'total' => 'total']);
    }
}
