<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Koreksi data: sambungkan lagi baris dokumen ke baris dokumen asalnya.
 *
 * Dulu menyimpan dokumen hasil "Ambil dari Dokumen" menghapus tautan barisnya, sehingga pesanan, penerimaan, dan
 * pengiriman yang sudah diproses tetap dianggap belum diproses dan bisa ditagih dua kali. Kepala dokumennya masih
 * menyebut asalnya, jadi baris dicocokkan lewat produk. Hanya pasangan yang pasti yang disambung: produknya satu
 * baris di kedua dokumen, dan jumlahnya tidak melebihi sisa. Jurnal, stok, dan nilai tidak disentuh. Aman diulang.
 */
return new class extends Migration
{
    private const BILLED = ['posted', 'partially_paid', 'paid'];

    /** anak, baris anak, kunci baris anak, asal, baris asal, kunci asal, tautan, penghitung, status anak yang sudah dihitung */
    private const LINKS = [
        ['goods_receipts', 'goods_receipt_lines', 'goods_receipt_id', 'purchase_orders', 'purchase_order_lines', 'purchase_order_id', 'purchase_order_line_id', 'received_quantity', ['received', 'partially_billed', 'billed']],
        ['vendor_bills', 'vendor_bill_lines', 'vendor_bill_id', 'purchase_orders', 'purchase_order_lines', 'purchase_order_id', 'purchase_order_line_id', 'billed_quantity', self::BILLED],
        ['vendor_bills', 'vendor_bill_lines', 'vendor_bill_id', 'goods_receipts', 'goods_receipt_lines', 'goods_receipt_id', 'goods_receipt_line_id', 'billed_quantity', self::BILLED],
        ['delivery_orders', 'delivery_order_lines', 'delivery_order_id', 'sales_orders', 'sales_order_lines', 'sales_order_id', 'sales_order_line_id', 'delivered_quantity', ['delivered', 'partially_invoiced', 'invoiced']],
        ['sales_invoices', 'sales_invoice_lines', 'sales_invoice_id', 'sales_orders', 'sales_order_lines', 'sales_order_id', 'sales_order_line_id', 'invoiced_quantity', self::BILLED],
        ['sales_invoices', 'sales_invoice_lines', 'sales_invoice_id', 'delivery_orders', 'delivery_order_lines', 'delivery_order_id', 'delivery_order_line_id', 'invoiced_quantity', self::BILLED],
    ];

    public function up(): void
    {
        foreach (self::LINKS as [$children, $childLines, $childKey, $parents, $parentLines, $parentKey, $link, $counter, $counted]) {
            $touched = [];
            foreach (DB::table($children)->whereNotNull($parentKey)->whereNotIn('status', ['void', 'cancelled'])->orderBy('id')->get(['id', 'status', $parentKey]) as $child) {
                if ($this->relink($childLines, $childKey, (int) $child->id, $parentLines, $parentKey, (int) $child->{$parentKey}, $link, $counter, in_array($child->status, $counted, true))) {
                    $touched[] = (int) $child->{$parentKey};
                }
            }
            foreach (array_unique($touched) as $id) {
                $this->refreshStatus($parents, $parentLines, $parentKey, $id);
            }
        }
    }

    public function down(): void
    {
        // Koreksi data; tidak dikembalikan.
    }

    private function relink(string $childLines, string $childKey, int $childId, string $parentLines, string $parentKey, int $parentId, string $link, string $counter, bool $isCounted): bool
    {
        $lines = DB::table($childLines)->where($childKey, $childId)->whereNotNull('product_id')->get()->groupBy('product_id');
        $sources = DB::table($parentLines)->where($parentKey, $parentId)->whereNotNull('product_id')->get()->groupBy('product_id');
        $changed = false;

        foreach ($lines as $productId => $group) {
            $line = $group->first();
            $source = $sources->get($productId)?->first();
            if ($group->count() !== 1 || $sources->get($productId)?->count() !== 1 || $line->{$link} !== null || $line->unit_id !== $source->unit_id) {
                continue;
            }
            if ((float) $line->quantity > round((float) $source->quantity - (float) $source->{$counter}, 4)) {
                continue;
            }
            DB::table($childLines)->where('id', $line->id)->update([$link => $source->id]);
            if ($isCounted) {
                DB::table($parentLines)->where('id', $source->id)->update([$counter => round((float) $source->{$counter} + (float) $line->quantity, 4)]);
                $changed = true;
            }
        }

        return $changed;
    }

    /** Sama dengan aturan status di layanan pesanan, penerimaan, dan pengiriman. */
    private function refreshStatus(string $table, string $lineTable, string $key, int $id): void
    {
        [$moved, $billed, $amount, $words] = match ($table) {
            'purchase_orders' => ['received_quantity', 'billed_quantity', 'billed_amount', ['received', 'billed']],
            'sales_orders' => ['delivered_quantity', 'invoiced_quantity', 'invoiced_amount', ['delivered', 'invoiced']],
            'goods_receipts' => [null, 'billed_quantity', null, ['received', 'billed']],
            'delivery_orders' => [null, 'invoiced_quantity', null, ['delivered', 'invoiced']],
        };
        $allowed = ['confirmed', $words[0], "partially_{$words[0]}", $words[1], "partially_{$words[1]}"];
        if (! in_array(DB::table($table)->where('id', $id)->value('status'), $allowed, true)) {
            return;
        }

        $lines = DB::table($lineTable)->where($key, $id)->get();
        $total = (float) $lines->sum('quantity');
        $billedTotal = (float) $lines->sum($billed);
        $movedTotal = $moved === null ? $total : (float) $lines->sum($moved);
        $values = ['status' => match (true) {
            $billedTotal > 0 => $billedTotal >= $total ? $words[1] : "partially_{$words[1]}",
            $movedTotal > 0 => $movedTotal >= $total ? $words[0] : "partially_{$words[0]}",
            default => 'confirmed',
        }];
        if ($amount !== null) {
            $values[$amount] = round($lines->sum(fn (object $line): float => min((float) $line->{$billed}, (float) $line->quantity) * (float) $line->unit_price), 2);
        }
        DB::table($table)->where('id', $id)->update($values);
    }
};
