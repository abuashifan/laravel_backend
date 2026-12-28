<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Koreksi data: samakan saldo stok dengan jumlah mutasinya.
 *
 * Dulu dua dokumen barang yang sama yang diposting bersamaan bisa saling menimpa saldo, sehingga
 * mutasi dan jurnalnya lengkap tetapi saldonya hanya memuat salah satu. Hanya saldo yang kuantitasnya
 * berbeda yang diubah; mutasi dan jurnal tidak disentuh. Aman dijalankan berulang.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sum = fn (string $column): string => "COALESCE(SUM(CASE WHEN stock_movement_lines.direction = 'in' THEN {$column} ELSE -{$column} END), 0)";

        $actual = DB::table('stock_movement_lines')
            ->join('stock_movements', 'stock_movements.id', '=', 'stock_movement_lines.stock_movement_id')
            ->where('stock_movements.status', 'posted')
            // Mutasi yang dibatalkan berstatus void, jadi mutasi pembaliknya juga tidak dihitung.
            ->whereNull('stock_movements.reversal_of_id')
            ->groupBy('stock_movement_lines.product_id', 'stock_movement_lines.warehouse_id')
            ->selectRaw('stock_movement_lines.product_id, stock_movement_lines.warehouse_id, '
                .$sum('stock_movement_lines.quantity').' as quantity, '
                .$sum('stock_movement_lines.total_cost').' as value')
            ->get()
            ->keyBy(fn (object $row): string => $row->product_id.':'.$row->warehouse_id);

        foreach (DB::table('stock_balances')->lockForUpdate()->get() as $balance) {
            $row = $actual->get($balance->product_id.':'.$balance->warehouse_id);
            $quantity = round((float) ($row->quantity ?? 0), 4);
            $value = round((float) ($row->value ?? 0), 2);

            if (abs($quantity - (float) $balance->quantity_on_hand) < 0.00005) {
                continue;
            }

            DB::table('stock_balances')->where('id', $balance->id)->update([
                'quantity_on_hand' => $quantity,
                'quantity_available' => $quantity - (float) $balance->quantity_reserved,
                'total_value' => $value,
                'average_cost' => $quantity == 0.0 ? 0 : round($value / $quantity, 6),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Koreksi data; tidak dikembalikan.
    }
};
