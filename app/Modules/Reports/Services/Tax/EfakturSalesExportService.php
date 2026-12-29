<?php

namespace App\Modules\Reports\Services\Tax;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Ekspor E-Faktur Keluaran / Penjualan — CSV format DJP (Fase 12 T12.1).
 *
 * Skema flat "header-per-faktur" (satu baris per faktur penjualan taxable yang
 * sudah diposting). Sumber & definisi angka sama dengan {@see OutputVatReportService}:
 * DPP = subtotal_after_discount (selisih harga untuk LPG 3 kg), PPN = tax_total, Total = grand_total.
 *
 * Catatan format:
 * - NOMOR_FAKTUR_PAJAK dikosongkan — ERP belum menyimpan NSFP 16-digit; diisi
 *   manual di aplikasi e-Faktur. REFERENSI memakai nomor faktur komersial.
 * - MASA_PAJAK / TAHUN_PAJAK diturunkan dari tanggal faktur.
 * - KODE_TRANSAKSI hanya diisi untuk LPG 3 kg (05). Satu faktur pajak hanya boleh punya satu kode, jadi
 *   faktur yang mencampur LPG 3 kg dengan barang lain menjadi dua baris dengan REFERENSI yang sama.
 * - Nilai rupiah dibulatkan ke bilangan bulat (DJP tanpa desimal / pemisah ribuan).
 */
class EfakturSalesExportService
{
    /** Status faktur yang dianggap final/terposting (punya jurnal). */
    private const POSTED_STATUSES = ['posted', 'partially_paid', 'paid'];

    /** Kolom CSV baku (urutan tetap). */
    public const HEADERS = [
        'NPWP',
        'NAMA',
        'NOMOR_FAKTUR_PAJAK',
        'TANGGAL_FAKTUR',
        'MASA_PAJAK',
        'TAHUN_PAJAK',
        'DPP',
        'PPN',
        'TOTAL',
        'REFERENSI',
        'KODE_TRANSAKSI',
    ];

    /** PPN besaran tertentu, mis. LPG 3 kg (PMK 62/2022, lampiran huruf C). */
    private const FIXED_AMOUNT_CODE = '05';

    /**
     * @param  array{start_date?:string|null, end_date?:string|null}  $filters
     * @return array{filename:string, headers:list<string>, rows:list<list<string>>}
     */
    public function export(array $filters): array
    {
        $records = DB::connection('tenant')->table('sales_invoices as si')
            ->leftJoin('contacts as c', 'c.id', '=', 'si.customer_id')
            // PPN yang diisi manual tidak ditandai is_taxable, tetapi tetap masuk akun PPN.
            ->where(fn ($q) => $q->where('si.is_taxable', '=', 1)->orWhere('si.tax_total', '>', 0))
            ->whereIn('si.status', self::POSTED_STATUSES)
            ->when($filters['start_date'] ?? null, fn ($q, $v) => $q->whereDate('si.invoice_date', '>=', $v))
            ->when($filters['end_date'] ?? null, fn ($q, $v) => $q->whereDate('si.invoice_date', '<=', $v))
            ->orderBy('si.invoice_date')
            ->orderBy('si.invoice_number')
            ->leftJoinSub($this->lineTotals(), 'l', 'l.sales_invoice_id', '=', 'si.id')
            ->select([
                'si.invoice_number',
                'si.invoice_date',
                'c.tax_number as npwp',
                'c.name as customer_name',
                'si.subtotal_after_discount',
                'si.tax_base_total',
                'si.header_discount_amount',
                'si.tax_total as ppn',
                'si.grand_total as total',
                'l.margin_dpp',
                'l.margin_ppn',
                'l.margin_total',
                'l.other_total',
            ])
            ->get();

        $rows = $records->flatMap(fn ($r) => array_map(fn (array $part): array => [
            $r->npwp !== null ? (string) $r->npwp : '',
            $r->customer_name !== null ? (string) $r->customer_name : '',
            '', // NOMOR_FAKTUR_PAJAK — NSFP tidak tersimpan
            (string) $r->invoice_date,
            substr((string) $r->invoice_date, 5, 2),
            substr((string) $r->invoice_date, 0, 4),
            (string) (int) round($part['dpp']),
            (string) (int) round($part['ppn']),
            (string) (int) round($part['total']),
            (string) $r->invoice_number,
            $part['code'],
        ], $this->parts($r)))->values()->all();

        return [
            'filename' => $this->filename($filters),
            'headers' => self::HEADERS,
            'rows' => $rows,
        ];
    }

    private function lineTotals(): Builder
    {
        $isMargin = 'tax_reference_price IS NOT NULL';

        return DB::connection('tenant')->table('sales_invoice_lines')
            ->groupBy('sales_invoice_id')
            ->selectRaw("sales_invoice_id,
                SUM(CASE WHEN {$isMargin} THEN tax_base_amount ELSE 0 END) as margin_dpp,
                SUM(CASE WHEN {$isMargin} THEN tax_amount ELSE 0 END) as margin_ppn,
                SUM(CASE WHEN {$isMargin} THEN line_total ELSE 0 END) as margin_total,
                SUM(CASE WHEN {$isMargin} THEN 0 ELSE subtotal_after_discount END) as other_total");
    }

    /**
     * Pecah satu faktur menurut kode transaksinya. Bagian tanpa PPN (harga jual LPG sama dengan HJE) tidak
     * dibuatkan faktur pajak.
     *
     * @return list<array{dpp:float,ppn:float,total:float,code:string}>
     */
    private function parts(object $invoice): array
    {
        if ($invoice->tax_base_total === null) {
            return [['dpp' => (float) $invoice->subtotal_after_discount, 'ppn' => (float) $invoice->ppn, 'total' => (float) $invoice->total, 'code' => '']];
        }

        $beforeHeaderDiscount = (float) $invoice->margin_total + (float) $invoice->other_total;
        $discountFactor = $beforeHeaderDiscount > 0 ? 1 - (float) $invoice->header_discount_amount / $beforeHeaderDiscount : 0.0;
        $margin = ['dpp' => (float) $invoice->margin_dpp, 'ppn' => (float) $invoice->margin_ppn, 'total' => (float) $invoice->margin_total * $discountFactor, 'code' => self::FIXED_AMOUNT_CODE];
        $other = [
            'dpp' => (float) $invoice->tax_base_total - $margin['dpp'],
            'ppn' => (float) $invoice->ppn - $margin['ppn'],
            'total' => (float) $invoice->total - $margin['total'],
            'code' => '',
        ];

        return array_values(array_filter([$other, $margin], fn (array $part): bool => $part['ppn'] > 0.004));
    }

    /**
     * @param  array{start_date?:string|null, end_date?:string|null}  $filters
     */
    private function filename(array $filters): string
    {
        $start = $filters['start_date'] ?? null;
        $end = $filters['end_date'] ?? null;
        $suffix = ($start || $end)
            ? str_replace('-', '', (string) ($start ?? 'awal')).'-'.str_replace('-', '', (string) ($end ?? 'akhir'))
            : 'semua';

        return "efaktur-keluaran-{$suffix}.csv";
    }
}
