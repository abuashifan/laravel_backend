<?php

namespace App\Modules\Reports\Services;

use Illuminate\Support\Facades\DB;

/**
 * Aturan bersama ketiga laporan arus kas (ringkas, langsung, per departemen):
 * ke seksi mana kas sebuah jurnal masuk. Dipakai bersama supaya total seksinya
 * selalu sama di ketiganya.
 *
 * Seksi biasanya mengikuti akun lawan. Dua kasus tidak cukup dilihat dari situ:
 *  - Pembayaran tagihan: akun lawannya selalu hutang usaha, padahal tagihannya
 *    bisa berisi aset tetap. Kasnya mengikuti BARIS tagihan yang dilunasi
 *    (PPN ikut barisnya): baris aset tetap -> investasi, sisanya -> operasi.
 *    Pengembalian dana retur pembelian mengikuti baris returnya.
 *  - Pelepasan aset tetap: seluruh hasilnya investasi, termasuk bagian laba,
 *    yang akun lawannya bertipe pendapatan.
 */
final class CashFlowAllocation
{
    public const NO_DEPARTMENT = 'none';

    /**
     * Porsi kas tiap akun lawan dalam satu jurnal.
     *
     * Kas masuk dibagi hanya ke akun lawan yang berada di sisi kredit (sumber kas), kas keluar hanya ke
     * akun lawan di sisi debit (tujuan kas). Akun lawan di sisi sebaliknya (mis. diskon pelunasan, yang
     * bukan kas) tidak menyerap kas: nilainya sudah mengurangi akun di sisi yang sama, sehingga
     * "Piutang Usaha" tampil sebesar uang yang benar-benar diterima, bukan terpotong oleh diskon.
     * Bila tidak ada akun di sisi itu, porsi dibagi menurut bobot.
     *
     * @param  list<object>  $contras
     * @return array<int,float> indeks akun lawan => porsi (total 1)
     */
    public static function directionalShares(array $contras, string $direction): array
    {
        $values = [];
        foreach ($contras as $i => $c) {
            $net = $direction === 'in'
                ? (float) $c->credit_sum - (float) $c->debit_sum
                : (float) $c->debit_sum - (float) $c->credit_sum;
            $values[$i] = max(0.0, $net);
        }

        $total = array_sum($values);
        if ($total > 0) {
            return array_map(fn (float $v): float => $v / $total, $values);
        }

        $weights = array_map(fn ($c): float => (float) $c->weight, $contras);
        $weightTotal = array_sum($weights);
        $count = count($contras);

        return array_map(fn (float $w): float => $weightTotal > 0 ? $w / $weightTotal : 1.0 / max(1, $count), $weights);
    }

    /**
     * Seksi tujuan kas sebuah akun lawan, dengan porsinya (total 1).
     *
     * @param  list<array{asset:bool,department:string,share:float}>  $purchaseRows  hasil `purchaseRows()` untuk jurnal ini
     * @return array<string,float>
     */
    public static function sections(?string $sourceType, string $section, array $purchaseRows): array
    {
        if ($sourceType === 'fixed_asset_disposal') {
            return ['investing' => 1.0];
        }

        $assetShare = (float) array_sum(array_column(array_filter($purchaseRows, fn (array $r): bool => $r['asset']), 'share'));
        if ($section !== 'operating' || $assetShare <= 0) {
            return [$section => 1.0];
        }

        return array_filter(['operating' => max(0.0, 1.0 - $assetShare), 'investing' => $assetShare], fn (float $v): bool => $v > 0.0000001);
    }

    /**
     * Porsi departemen dari bagian pembelian yang masuk seksi tertentu.
     *
     * @param  list<array{asset:bool,department:string,share:float}>  $purchaseRows
     * @return array<string,float> kunci departemen => porsi (total 1)
     */
    public static function departments(array $purchaseRows, string $section): array
    {
        $hasAsset = array_filter($purchaseRows, fn (array $r): bool => $r['asset']) !== [];
        $weights = [];
        foreach ($purchaseRows as $row) {
            if ($hasAsset && $row['asset'] !== ($section === 'investing')) {
                continue;
            }
            $weights[$row['department']] = ($weights[$row['department']] ?? 0.0) + $row['share'];
        }
        $total = array_sum($weights);

        return $total > 0 ? array_map(fn (float $w): float => $w / $total, $weights) : [self::NO_DEPARTMENT => 1.0];
    }

    /**
     * Isi pembelian di balik tiap jurnal kas: porsi per departemen, dipisah baris
     * aset tetap dan bukan. Hanya untuk pembayaran tagihan dan pengembalian dana
     * retur pembelian; jurnal lain tidak muncul di hasilnya.
     *
     * @param  iterable<object>  $cashJes  punya je_id, source_type, source_id
     * @return array<int,list<array{asset:bool,department:string,share:float}>>
     */
    public static function purchaseRows(iterable $cashJes): array
    {
        $jeIds = ['vendor_payment' => [], 'purchase_return_refund' => []];
        foreach ($cashJes as $je) {
            if (isset($jeIds[(string) $je->source_type]) && is_numeric($je->source_id)) {
                $jeIds[(string) $je->source_type][(int) $je->source_id][] = (int) $je->je_id;
            }
        }

        $out = [];
        foreach ([
            'vendor_payment' => self::paymentRows(array_keys($jeIds['vendor_payment'])),
            'purchase_return_refund' => self::refundRows(array_keys($jeIds['purchase_return_refund'])),
        ] as $type => $byDocument) {
            foreach ($byDocument as $documentId => $rows) {
                foreach ($rows === [] ? [] : $jeIds[$type][$documentId] as $jeId) {
                    $out[$jeId] = $rows;
                }
            }
        }

        return $out;
    }

    /**
     * @param  int[]  $paymentIds
     * @return array<int,list<array{asset:bool,department:string,share:float}>>
     */
    private static function paymentRows(array $paymentIds): array
    {
        if ($paymentIds === []) {
            return [];
        }
        $db = DB::connection('tenant');
        $paid = []; // pembayaran => [tagihan => nilai]
        foreach ($db->table('vendor_payment_lines')->whereIn('vendor_payment_id', $paymentIds)->whereNotNull('vendor_bill_id')->get(['vendor_payment_id', 'vendor_bill_id', 'amount']) as $row) {
            $paid[(int) $row->vendor_payment_id][(int) $row->vendor_bill_id] = ($paid[(int) $row->vendor_payment_id][(int) $row->vendor_bill_id] ?? 0.0) + (float) $row->amount;
        }
        // Dokumen lama tanpa baris: pakai tagihan di header.
        foreach ($db->table('vendor_payments')->whereIn('id', $paymentIds)->whereNotNull('vendor_bill_id')->get(['id', 'vendor_bill_id', 'amount']) as $row) {
            $paid[(int) $row->id] ??= [(int) $row->vendor_bill_id => (float) $row->amount];
        }

        $bills = self::billRows(array_values(array_unique(array_merge(...array_map('array_keys', array_values($paid) ?: [[]])))));
        $out = [];
        foreach ($paid as $paymentId => $amounts) {
            $rows = [];
            foreach ($amounts as $billId => $amount) {
                foreach ($bills[$billId] ?? [] as $row) {
                    $rows[] = [...$row, 'share' => $row['share'] * $amount];
                }
            }
            $out[$paymentId] = self::normalise($rows);
        }

        return $out;
    }

    /**
     * @param  int[]  $refundIds
     * @return array<int,list<array{asset:bool,department:string,share:float}>>
     */
    private static function refundRows(array $refundIds): array
    {
        if ($refundIds === []) {
            return [];
        }
        $db = DB::connection('tenant');
        $refunds = $db->table('purchase_return_refunds')->whereIn('id', $refundIds)->get(['id', 'purchase_return_id', 'vendor_bill_id']);
        $returns = self::group($db->table('purchase_return_lines as l')
            ->leftJoin('vendor_bill_lines as b', 'b.id', '=', 'l.vendor_bill_line_id')
            ->whereIn('l.purchase_return_id', $refunds->pluck('purchase_return_id')->filter()->unique()->all())
            ->selectRaw("l.purchase_return_id as owner_id, l.department_id, CASE WHEN b.line_classification = 'fixed_asset' THEN 1 ELSE 0 END as is_asset, SUM(l.line_total) as w")
            ->groupBy('l.purchase_return_id', 'l.department_id', 'is_asset')->get());
        $bills = self::billRows($refunds->pluck('vendor_bill_id')->filter()->unique()->all());

        $out = [];
        foreach ($refunds as $refund) {
            $out[(int) $refund->id] = ($returns[(int) $refund->purchase_return_id] ?? []) ?: ($bills[(int) $refund->vendor_bill_id] ?? []);
        }

        return $out;
    }

    /**
     * @param  int[]  $billIds
     * @return array<int,list<array{asset:bool,department:string,share:float}>>
     */
    private static function billRows(array $billIds): array
    {
        if ($billIds === []) {
            return [];
        }

        return self::group(DB::connection('tenant')->table('vendor_bill_lines')
            ->whereIn('vendor_bill_id', $billIds)
            ->selectRaw("vendor_bill_id as owner_id, department_id, CASE WHEN line_classification = 'fixed_asset' THEN 1 ELSE 0 END as is_asset, SUM(line_total) as w")
            ->groupBy('vendor_bill_id', 'department_id', 'is_asset')->get());
    }

    /**
     * @param  iterable<object>  $rows
     * @return array<int,list<array{asset:bool,department:string,share:float}>>
     */
    private static function group(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->owner_id][] = [
                'asset' => (int) $row->is_asset === 1,
                'department' => $row->department_id === null ? self::NO_DEPARTMENT : (string) (int) $row->department_id,
                'share' => (float) $row->w,
            ];
        }

        return array_map(self::normalise(...), $out);
    }

    /**
     * @param  list<array{asset:bool,department:string,share:float}>  $rows
     * @return list<array{asset:bool,department:string,share:float}> total porsi 1, atau kosong bila tidak bernilai
     */
    private static function normalise(array $rows): array
    {
        $rows = array_values(array_filter($rows, fn (array $r): bool => $r['share'] > 0));
        $total = array_sum(array_column($rows, 'share'));

        return array_map(fn (array $r): array => [...$r, 'share' => $r['share'] / $total], $rows);
    }
}
