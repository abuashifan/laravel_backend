<?php

namespace App\Modules\Reports\Services\Tax;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Tagihan pembelian dengan PPN yang bisa dikreditkan, dipakai laporan PPN Masukan dan ekspor e-Faktur.
 * PPN yang tidak bisa dikreditkan sudah menjadi harga pokok, jadi barisnya dikeluarkan dari DPP.
 * Tagihan yang diretur seluruhnya tetap ikut, karena faktur pajaknya tetap ada; returnya ada di `returns()`.
 */
class InputVatQuery
{
    /** Status tagihan yang dianggap final/terposting (punya jurnal). */
    private const POSTED_STATUSES = ['posted', 'partially_paid', 'paid', 'returned'];

    /** @param  array{start_date?:string|null, end_date?:string|null}  $filters */
    public static function build(array $filters): Builder
    {
        $db = DB::connection('tenant');
        $lines = $db->table('vendor_bill_lines')
            ->groupBy('vendor_bill_id')
            ->selectRaw('vendor_bill_id, SUM(subtotal_after_discount) as line_total, SUM(CASE WHEN non_creditable_tax_amount > 0 THEN subtotal_after_discount ELSE 0 END) as excluded');
        $dpp = 'ROUND(CASE WHEN COALESCE(l.excluded, 0) > 0 THEN vb.subtotal_after_discount * (l.line_total - l.excluded) / l.line_total ELSE vb.subtotal_after_discount END, 2)';

        return $db->table('vendor_bills as vb')
            ->leftJoin('contacts as c', 'c.id', '=', 'vb.vendor_id')
            ->leftJoinSub($lines, 'l', 'l.vendor_bill_id', '=', 'vb.id')
            ->where(self::hasInputVat(...))
            ->whereIn('vb.status', self::POSTED_STATUSES)
            ->when($filters['start_date'] ?? null, fn ($q, $v) => $q->whereDate('vb.bill_date', '>=', $v))
            ->when($filters['end_date'] ?? null, fn ($q, $v) => $q->whereDate('vb.bill_date', '<=', $v))
            ->orderBy('vb.bill_date')
            ->orderBy('vb.bill_number')
            ->select(['vb.id', 'vb.bill_number', 'vb.bill_date', 'vb.vendor_invoice_number', 'c.tax_number as npwp', 'c.name as vendor_name', 'vb.tax_total as ppn'])
            ->selectRaw($dpp.' as dpp')
            ->selectRaw($dpp.' + vb.tax_total as total');
    }

    /**
     * Retur terposting dari tagihan di atas, angka positif. Barang yang PPN-nya sudah menjadi harga pokok tidak
     * ikut, karena PPN-nya tidak pernah masuk PPN Masukan.
     *
     * @param  array{start_date?:string|null, end_date?:string|null}  $filters
     */
    public static function returns(array $filters): Builder
    {
        return DB::connection('tenant')->table('purchase_returns as pr')
            ->join('vendor_bills as vb', 'vb.id', '=', 'pr.vendor_bill_id')
            ->join('purchase_return_lines as rl', 'rl.purchase_return_id', '=', 'pr.id')
            ->join('vendor_bill_lines as bl', 'bl.id', '=', 'rl.vendor_bill_line_id')
            ->leftJoin('contacts as c', 'c.id', '=', 'pr.vendor_id')
            ->where(self::hasInputVat(...))
            ->where('bl.non_creditable_tax_amount', '=', 0)
            ->where('pr.status', 'posted')
            ->when($filters['start_date'] ?? null, fn ($q, $v) => $q->whereDate('pr.return_date', '>=', $v))
            ->when($filters['end_date'] ?? null, fn ($q, $v) => $q->whereDate('pr.return_date', '<=', $v))
            ->groupBy('pr.id', 'pr.return_number', 'pr.return_date', 'vb.bill_number', 'vb.vendor_invoice_number', 'c.name')
            ->orderBy('pr.return_date')->orderBy('pr.id')
            ->select(['pr.id', 'pr.return_number', 'pr.return_date', 'vb.bill_number', 'vb.vendor_invoice_number', 'c.name as vendor_name'])
            ->selectRaw('ROUND(SUM(rl.line_total - rl.tax_amount), 2) as dpp, ROUND(SUM(rl.tax_amount), 2) as ppn, ROUND(SUM(rl.line_total), 2) as total');
    }

    /** PPN yang diisi manual tidak ditandai is_taxable, tetapi tetap masuk akun PPN. */
    private static function hasInputVat(Builder $query): void
    {
        $query->where('vb.tax_total', '>', 0)
            ->orWhere(fn ($q) => $q->where('vb.is_taxable', '=', 1)->where('vb.non_creditable_tax_total', '=', 0));
    }
}
