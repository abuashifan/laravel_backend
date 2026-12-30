<?php

namespace App\Modules\Reports\Services\Tax;

use App\Modules\Reports\Services\Tax\Concerns\SumsVatRows;

/**
 * Daftar PPN Masukan (Fase 11 T11.2).
 *
 * Sumber: faktur pembelian (vendor_bills) yang taxable & sudah diposting.
 * DPP = subtotal_after_discount, PPN = tax_total, Total = grand_total.
 * `vendor_invoice_number` disertakan sebagai nomor Faktur Pajak vendor.
 * Retur tidak mengubah tagihannya, tetapi menjadi baris minus pada tanggal retur, karena retur mengurangi PPN
 * Masukan di masa pajak saat barang dikembalikan (PMK 81/2024 Pasal 286-287).
 */
class InputVatReportService
{
    use SumsVatRows;

    /**
     * @param  array{start_date?:string|null, end_date?:string|null}  $filters
     * @return array{rows: list<array<string,mixed>>, totals: array<string,mixed>, filter: array<string,mixed>}
     */
    public function getReport(array $filters): array
    {
        $bills = InputVatQuery::build($filters)
            ->get()
            ->map(fn ($r) => [
                'type' => 'bill',
                'id' => (int) $r->id,
                'bill_number' => (string) $r->bill_number,
                'bill_date' => (string) $r->bill_date,
                'vendor_invoice_number' => $r->vendor_invoice_number !== null ? (string) $r->vendor_invoice_number : null,
                'vendor_name' => $r->vendor_name !== null ? (string) $r->vendor_name : null,
                'dpp' => (float) $r->dpp,
                'ppn' => (float) $r->ppn,
                'total' => (float) $r->total,
                'source_bill_number' => null,
            ]);

        $returns = InputVatQuery::returns($filters)
            ->get()
            ->map(fn ($r) => [
                'type' => 'return',
                'id' => (int) $r->id,
                'bill_number' => (string) $r->return_number,
                'bill_date' => (string) $r->return_date,
                'vendor_invoice_number' => $r->vendor_invoice_number !== null ? (string) $r->vendor_invoice_number : null,
                'vendor_name' => $r->vendor_name !== null ? (string) $r->vendor_name : null,
                'dpp' => -(float) $r->dpp,
                'ppn' => -(float) $r->ppn,
                'total' => -(float) $r->total,
                'source_bill_number' => (string) $r->bill_number,
            ]);

        $rows = $bills->concat($returns)->sortBy([['bill_date', 'asc'], ['type', 'asc'], ['bill_number', 'asc']])->values()->all();

        return [
            'rows' => $rows,
            'totals' => [
                'bill_count' => $bills->count(),
                'return_count' => $returns->count(),
                ...$this->sums(collect($rows)),
                'bills' => $this->sums($bills),
                'returns' => $this->sums($returns),
            ],
            'filter' => [
                'start_date' => $filters['start_date'] ?? null,
                'end_date' => $filters['end_date'] ?? null,
            ],
        ];
    }
}
