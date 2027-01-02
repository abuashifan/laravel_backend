<?php

namespace App\Shared\SourceDocument;

use App\Shared\Exceptions\ApiException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Barang satu pesanan hanya boleh bergerak sekali.
 *
 * Stok bergerak lewat pengiriman/penerimaan, atau lewat faktur yang diambil langsung dari pesanan. Bila keduanya
 * dipakai untuk barang yang sama, stoknya tercatat dua kali. Karena itu pesanan yang sudah punya pengiriman atau
 * penerimaan hanya bisa difaktur dari dokumen itu, dan barang yang sudah difaktur langsung tidak dikirim lagi.
 */
class OrderMovementGuard
{
    public const SALES = 'sales';

    public const PURCHASE = 'purchase';

    private const SIDES = [
        self::SALES => [
            'order_lines' => 'sales_order_lines', 'order_id' => 'sales_order_id', 'order_line_id' => 'sales_order_line_id',
            'movements' => 'delivery_orders', 'movement_lines' => 'delivery_order_lines', 'movement_id' => 'delivery_order_id', 'movement_number' => 'delivery_number',
            'bills' => 'sales_invoices', 'bill_lines' => 'sales_invoice_lines', 'bill_id' => 'sales_invoice_id',
            'movement_label' => 'Pengiriman Barang', 'finish' => 'dikonfirmasi terima', 'moved' => 'dikirim',
        ],
        self::PURCHASE => [
            'order_lines' => 'purchase_order_lines', 'order_id' => 'purchase_order_id', 'order_line_id' => 'purchase_order_line_id',
            'movements' => 'goods_receipts', 'movement_lines' => 'goods_receipt_lines', 'movement_id' => 'goods_receipt_id', 'movement_number' => 'receipt_number',
            'bills' => 'vendor_bills', 'bill_lines' => 'vendor_bill_lines', 'bill_id' => 'vendor_bill_id',
            'movement_label' => 'Penerimaan Barang', 'finish' => 'diterima', 'moved' => 'diterima',
        ],
    ];

    private const CANCELLED = ['void', 'cancelled'];

    /** Pengiriman atau penerimaan yang sudah dibuat tetapi belum menggerakkan stok dan belum terhitung di pesanannya. */
    private const PENDING = ['draft', 'ready', 'shipped'];

    private const UNPOSTED = ['draft', 'approved', 'void', 'cancelled'];

    /** Pengiriman atau penerimaan yang masih berlaku untuk sebuah pesanan, termasuk yang masih draft. */
    public static function movementNumbers(string $side, int $orderId): array
    {
        $s = self::SIDES[$side];

        return self::activeMovements($s)
            ->where(fn (Builder $query) => $query
                ->where("{$s['movements']}.{$s['order_id']}", $orderId)
                ->orWhereExists(fn (Builder $lines) => $lines->selectRaw('1')->from($s['movement_lines'])
                    ->join($s['order_lines'], "{$s['order_lines']}.id", '=', "{$s['movement_lines']}.{$s['order_line_id']}")
                    ->whereColumn("{$s['movement_lines']}.{$s['movement_id']}", "{$s['movements']}.id")
                    ->where("{$s['order_lines']}.{$s['order_id']}", $orderId)))
            ->orderBy("{$s['movements']}.id")
            ->pluck("{$s['movements']}.{$s['movement_number']}")
            ->all();
    }

    /**
     * Tolak faktur baru yang diambil dari pesanan bila pesanannya sudah punya pengiriman atau penerimaan.
     *
     * @param  array<string,mixed>  $data
     */
    public static function assertCanBillFromOrder(string $side, array $data): void
    {
        $s = self::SIDES[$side];
        if (! empty($data[$s['movement_id']])) {
            return;
        }

        $lineIds = collect((array) ($data['lines'] ?? []))->pluck($s['order_line_id'])->filter()->unique()->all();
        $orderIds = self::table($s['order_lines'])->whereIn('id', $lineIds)->pluck($s['order_id'])
            ->push($data[$s['order_id']] ?? null)->filter()->unique();

        foreach ($orderIds as $orderId) {
            $numbers = self::movementNumbers($side, (int) $orderId);
            if ($numbers !== []) {
                throw ApiException::make('ORDER_ALREADY_HAS_MOVEMENT', sprintf(
                    'Pesanan ini sudah punya %1$s (%2$s). Buat fakturnya dari %1$s setelah barangnya %3$s, supaya stok tidak tercatat dua kali.',
                    $s['movement_label'], implode(', ', $numbers), $s['finish'],
                ), 422);
            }
        }
    }

    /**
     * Tolak posting faktur langsung bila barangnya sudah masuk pengiriman atau penerimaan.
     *
     * @param  iterable<int,object>  $lines
     */
    public static function assertNotMoved(string $side, int $billId, iterable $lines): void
    {
        $s = self::SIDES[$side];
        $billed = collect($lines)->filter(fn (object $line): bool => (bool) $line->{$s['order_line_id']})
            ->groupBy($s['order_line_id'])->map(fn ($group): float => (float) $group->sum('quantity'));
        if ($billed->isEmpty()) {
            return;
        }

        $ordered = self::table($s['order_lines'])->whereIn('id', $billed->keys())->pluck('quantity', 'id');
        $moved = self::activeMovements($s)
            ->join($s['movement_lines'], "{$s['movement_lines']}.{$s['movement_id']}", '=', "{$s['movements']}.id")
            ->whereIn("{$s['movement_lines']}.{$s['order_line_id']}", $billed->keys())
            ->groupBy("{$s['movement_lines']}.{$s['order_line_id']}")
            ->selectRaw("{$s['movement_lines']}.{$s['order_line_id']} as line_id, sum({$s['movement_lines']}.quantity) as total")
            ->pluck('total', 'line_id');
        $others = self::directlyBilled($side, $billed->keys()->all(), $billId);

        foreach ($billed as $lineId => $quantity) {
            $onMovement = (float) ($moved[$lineId] ?? 0);
            if ($onMovement > 0 && round($quantity + $onMovement + ($others[$lineId] ?? 0.0) - (float) ($ordered[$lineId] ?? 0), 4) > 0) {
                throw ApiException::make('ORDER_ALREADY_HAS_MOVEMENT', sprintf(
                    'Barang di faktur ini sudah masuk %1$s. Batalkan faktur ini, lalu buat faktur dari %1$s, supaya stok tidak tercatat dua kali.',
                    $s['movement_label'],
                ), 422);
            }
        }
    }

    /**
     * Jumlah per baris pesanan yang stoknya sudah bergerak lewat faktur langsung.
     *
     * @param  array<int,int>  $orderLineIds
     * @return array<int,float>
     */
    public static function directlyBilled(string $side, array $orderLineIds, ?int $exceptBillId = null): array
    {
        $s = self::SIDES[$side];

        return self::directBillLines($s)
            ->whereIn("{$s['bill_lines']}.{$s['order_line_id']}", $orderLineIds)
            ->when($exceptBillId, fn (Builder $query) => $query->where("{$s['bills']}.id", '!=', $exceptBillId))
            ->groupBy("{$s['bill_lines']}.{$s['order_line_id']}")
            ->selectRaw("{$s['bill_lines']}.{$s['order_line_id']} as line_id, sum({$s['bill_lines']}.quantity) as total")
            ->pluck('total', 'line_id')
            ->map(fn ($total): float => (float) $total)
            ->all();
    }

    /**
     * Jumlah per baris pesanan yang tidak perlu dibuatkan pengiriman atau penerimaan lagi, di luar yang sudah
     * terhitung di pesanannya: sudah difaktur langsung, atau sudah ada di pengiriman/penerimaan yang belum selesai.
     *
     * @param  array<int,int>  $orderLineIds
     * @return array<int,float>
     */
    public static function taken(string $side, array $orderLineIds): array
    {
        $s = self::SIDES[$side];
        $taken = self::directlyBilled($side, $orderLineIds);
        $pending = self::pendingLines($s)
            ->whereIn("{$s['movement_lines']}.{$s['order_line_id']}", $orderLineIds)
            ->groupBy("{$s['movement_lines']}.{$s['order_line_id']}")
            ->selectRaw("{$s['movement_lines']}.{$s['order_line_id']} as line_id, sum({$s['movement_lines']}.quantity) as total")
            ->pluck('total', 'line_id');
        foreach ($pending as $lineId => $quantity) {
            $taken[$lineId] = ($taken[$lineId] ?? 0.0) + (float) $quantity;
        }

        return $taken;
    }

    /**
     * Hitungan yang sama dengan `taken()`, sebagai syarat untuk query baris pesanan.
     *
     * @return array{0: string, 1: array<int,mixed>} potongan SQL dan isiannya
     */
    public static function takenSql(string $side): array
    {
        $s = self::SIDES[$side];
        $billed = self::directBillLines($s)
            ->whereColumn("{$s['bill_lines']}.{$s['order_line_id']}", "{$s['order_lines']}.id")
            ->selectRaw("coalesce(sum({$s['bill_lines']}.quantity), 0)");
        $pending = self::pendingLines($s)
            ->whereColumn("{$s['movement_lines']}.{$s['order_line_id']}", "{$s['order_lines']}.id")
            ->selectRaw("coalesce(sum({$s['movement_lines']}.quantity), 0)");

        return ["({$billed->toSql()}) + ({$pending->toSql()})", [...$billed->getBindings(), ...$pending->getBindings()]];
    }

    public static function alreadyBilled(string $side): ApiException
    {
        $s = self::SIDES[$side];

        return ApiException::make('ORDER_ALREADY_BILLED_DIRECTLY', sprintf(
            'Barang pesanan ini sudah difaktur langsung dari pesanan dan stoknya sudah tercatat saat itu, jadi tidak perlu %1$s lagi. Bila ingin memakai %2$s, batalkan dulu fakturnya.',
            $s['moved'], $s['movement_label'],
        ), 422);
    }

    /** @param  array<string,string>  $s */
    private static function activeMovements(array $s): Builder
    {
        return self::table($s['movements'])->whereNull("{$s['movements']}.deleted_at")->whereNotIn("{$s['movements']}.status", self::CANCELLED);
    }

    /** @param  array<string,string>  $s */
    private static function pendingLines(array $s): Builder
    {
        return self::table($s['movement_lines'])
            ->join($s['movements'], "{$s['movements']}.id", '=', "{$s['movement_lines']}.{$s['movement_id']}")
            ->whereNull("{$s['movements']}.deleted_at")
            ->whereIn("{$s['movements']}.status", self::PENDING);
    }

    /** @param  array<string,string>  $s */
    private static function directBillLines(array $s): Builder
    {
        return self::table($s['bill_lines'])
            ->join($s['bills'], "{$s['bills']}.id", '=', "{$s['bill_lines']}.{$s['bill_id']}")
            ->whereNull("{$s['bills']}.deleted_at")
            ->whereNull("{$s['bills']}.{$s['movement_id']}")
            ->whereNotIn("{$s['bills']}.status", self::UNPOSTED);
    }

    private static function table(string $table): Builder
    {
        return DB::connection('tenant')->table($table);
    }
}
