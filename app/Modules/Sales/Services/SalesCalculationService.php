<?php

namespace App\Modules\Sales\Services;

use App\Shared\Tax\TaxIncludedPrice;
use InvalidArgumentException;

class SalesCalculationService
{
    public function calculateLine(array $line): array
    {
        $precision = $this->precision($line);
        $quantity = (float) ($line['quantity'] ?? 0);
        $unitPrice = (float) ($line['unit_price'] ?? 0);
        $taxRate = (float) ($line['tax_rate'] ?? 0);
        $grossAmount = $this->round($quantity * $unitPrice, $precision);
        $discountAmount = $this->calculateDiscountAmount(
            $line['discount_type'] ?? null,
            $line['discount_value'] ?? null,
            $grossAmount,
            $precision
        );

        $subtotalAfterDiscount = $this->round($grossAmount - $discountAmount, $precision);
        $taxAmount = $this->round($subtotalAfterDiscount * ($taxRate / 100), $precision);
        $lineTotal = $this->round($subtotalAfterDiscount + $taxAmount, $precision);

        $calculated = array_merge($line, [
            'gross_amount' => $grossAmount,
            'discount_amount' => $discountAmount,
            'subtotal_after_discount' => $subtotalAfterDiscount,
            'tax_amount' => $taxAmount,
            'line_total' => $lineTotal,
        ]);

        unset($calculated['amount_precision']);

        return $calculated;
    }

    public function calculateDocument(array $lines, array $header = []): array
    {
        $precision = $this->precision($header);
        $calculatedLines = array_map(fn (array $line): array => $this->calculateLine(array_merge(
            ['amount_precision' => $precision],
            $line
        )), $lines);
        $isMargin = fn (array $line): bool => isset($line['tax_reference_price']);
        $taxIncluded = TaxIncludedPrice::applies($header);
        if ($taxIncluded) {
            $calculatedLines = array_map(fn (array $line): array => $isMargin($line) ? $line : TaxIncludedPrice::line($line, $precision), $calculatedLines);
        }
        $percentLines = array_filter($calculatedLines, fn (array $line): bool => ! $isMargin($line));
        $percentTax = $this->sum($percentLines, 'tax_amount', $precision);

        $subtotalBeforeDiscount = $this->sum($calculatedLines, 'gross_amount', $precision);
        $lineDiscountTotal = $this->sum($calculatedLines, 'discount_amount', $precision);
        $subtotalAfterLineDiscount = $this->round($subtotalBeforeDiscount - $lineDiscountTotal, $precision);
        // Baris yang PPN-nya sudah termasuk di harga dihitung terakhir, karena diskon dokumen ikut mengurangi selisihnya.
        // Diskon dokumen memotong harga yang diketik; bila harganya sudah termasuk PPN, diskonnya juga.
        $discountBase = $taxIncluded ? $this->round($subtotalAfterLineDiscount + $percentTax, $precision) : $subtotalAfterLineDiscount;
        $headerDiscountAmount = $this->calculateDiscountAmount(
            $header['header_discount_type'] ?? null,
            $header['header_discount_value'] ?? null,
            $discountBase,
            $precision
        );
        $discountFactor = $discountBase > 0 ? $this->round($discountBase - $headerDiscountAmount, $precision) / $discountBase : 0.0;
        $taxTotal = $this->round($percentTax * $discountFactor, $precision);
        if ($taxIncluded) {
            $grandTotal = $this->round($discountBase - $headerDiscountAmount, $precision);
            $subtotalAfterDiscount = $this->round($grandTotal - $taxTotal, $precision);
            $headerDiscountAmount = $this->round($subtotalAfterLineDiscount - $subtotalAfterDiscount, $precision);
        } else {
            $subtotalAfterDiscount = $this->round($subtotalAfterLineDiscount - $headerDiscountAmount, $precision);
            $grandTotal = $this->round($subtotalAfterDiscount + $taxTotal, $precision);
        }
        $taxBaseTotal = null;
        // Barang tanpa PPN di dalam faktur kena PPN bukan dasar pengenaan pajak.
        $taxedLines = array_filter($percentLines, fn (array $line): bool => (float) ($line['tax_rate'] ?? 0) > 0);
        if (count($percentLines) < count($calculatedLines)) {
            $calculatedLines = array_map(fn (array $line): array => $isMargin($line)
                ? $this->withMarginTax($line, $discountFactor, $precision)
                : $line, $calculatedLines);
            $marginLines = array_filter($calculatedLines, $isMargin);
            $marginTax = $this->sum($marginLines, 'tax_amount', $precision);
            $taxTotal = $this->round($taxTotal + $marginTax, $precision);
            $subtotalAfterDiscount = $this->round($subtotalAfterDiscount - $marginTax, $precision);
            $subtotalBeforeDiscount = $this->round($subtotalBeforeDiscount - $marginTax, $precision);
            $taxBaseTotal = $this->round(
                $this->sum($taxedLines, 'subtotal_after_discount', $precision) * $discountFactor + $this->sum($marginLines, 'tax_base_amount', $precision),
                $precision
            );
        } elseif ($taxTotal > 0 && count($taxedLines) < count($calculatedLines)) {
            $taxBaseTotal = $this->round($this->sum($taxedLines, 'subtotal_after_discount', $precision) * $discountFactor, $precision);
        }

        return [
            'lines' => $calculatedLines,
            'tax_included' => $taxIncluded,
            'subtotal_before_discount' => $subtotalBeforeDiscount,
            'line_discount_total' => $lineDiscountTotal,
            'header_discount_type' => $header['header_discount_type'] ?? null,
            'header_discount_value' => (float) ($header['header_discount_value'] ?? 0),
            'header_discount_amount' => $headerDiscountAmount,
            'subtotal_after_discount' => $subtotalAfterDiscount,
            'tax_total' => $taxTotal,
            'tax_base_total' => $taxBaseTotal,
            'grand_total' => $grandTotal,
        ];
    }

    /**
     * PPN dari selisih harga jual di atas harga acuan, sudah termasuk di dalam harga (LPG 3 kg, PMK 62/2022
     * Pasal 6): tarif/(100+tarif), dibulatkan biasa ke dua angka di belakang koma. Yang dibayar pelanggan
     * tidak berubah; PPN dikeluarkan dari nilai penjualan sehingga subtotal + PPN = total baris.
     */
    private function withMarginTax(array $line, float $discountFactor, int $precision): array
    {
        $payable = (float) $line['subtotal_after_discount'];
        $rate = (float) ($line['tax_rate'] ?? 0);
        $base = max(0.0, $this->round($payable * $discountFactor - (float) $line['quantity'] * (float) $line['tax_reference_price'], $precision));
        $tax = $this->round($base * $rate / (100 + $rate), $precision);

        return array_merge($line, [
            'gross_amount' => $this->round((float) $line['gross_amount'] - $tax, $precision),
            'subtotal_after_discount' => $this->round($payable - $tax, $precision),
            'tax_amount' => $tax,
            'tax_base_amount' => $base,
            'line_total' => $payable,
        ]);
    }

    public function calculateDiscountAmount(
        ?string $type,
        float|int|null $value,
        float|int $base,
        int $precision = 2
    ): float {
        $base = (float) $base;
        $value = (float) ($value ?? 0);

        if ($type === null || $type === '') {
            return 0.0;
        }

        if ($type === 'percent') {
            if ($value < 0 || $value > 100) {
                throw new InvalidArgumentException('DISCOUNT_PERCENT_OUT_OF_RANGE');
            }

            $amount = $base * ($value / 100);
        } elseif ($type === 'fixed_amount') {
            if ($value < 0) {
                throw new InvalidArgumentException('DISCOUNT_AMOUNT_NEGATIVE');
            }

            $amount = $value;
        } else {
            throw new InvalidArgumentException('UNKNOWN_DISCOUNT_TYPE');
        }

        $amount = $this->round($amount, $precision);
        $this->validateDiscountDoesNotExceedBase($amount, $base);

        return $amount;
    }

    public function validateDiscountDoesNotExceedBase(float|int $discountAmount, float|int $base): void
    {
        if ((float) $discountAmount > (float) $base) {
            throw new InvalidArgumentException('DISCOUNT_EXCEEDS_BASE');
        }
    }

    private function precision(array $data): int
    {
        return (int) ($data['amount_precision'] ?? 2);
    }

    private function sum(array $rows, string $key, int $precision): float
    {
        return $this->round(array_reduce(
            $rows,
            fn (float $carry, array $row): float => $carry + (float) ($row[$key] ?? 0),
            0.0
        ), $precision);
    }

    private function round(float|int $amount, int $precision): float
    {
        return round((float) $amount, $precision, PHP_ROUND_HALF_UP);
    }
}
