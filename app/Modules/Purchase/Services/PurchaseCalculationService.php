<?php

namespace App\Modules\Purchase\Services;

use App\Shared\Tax\TaxIncludedPrice;
use InvalidArgumentException;

class PurchaseCalculationService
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
        $taxIncluded = TaxIncludedPrice::applies($header);
        if ($taxIncluded) {
            $calculatedLines = array_map(fn (array $line): array => TaxIncludedPrice::line($line, $precision), $calculatedLines);
        }
        $lineTaxTotal = $this->sum($calculatedLines, 'tax_amount', $precision);

        $subtotalBeforeDiscount = $this->sum($calculatedLines, 'gross_amount', $precision);
        $lineDiscountTotal = $this->sum($calculatedLines, 'discount_amount', $precision);
        $subtotalAfterLineDiscount = $this->round($subtotalBeforeDiscount - $lineDiscountTotal, $precision);
        // Diskon dokumen memotong harga yang diketik; bila harganya sudah termasuk PPN, diskonnya juga.
        $discountBase = $taxIncluded ? $this->round($subtotalAfterLineDiscount + $lineTaxTotal, $precision) : $subtotalAfterLineDiscount;
        $headerDiscountAmount = $this->calculateDiscountAmount(
            $header['header_discount_type'] ?? null,
            $header['header_discount_value'] ?? null,
            $discountBase,
            $precision
        );
        $discountFactor = $discountBase > 0 ? $this->round($discountBase - $headerDiscountAmount, $precision) / $discountBase : 0.0;
        $taxTotal = $this->round($lineTaxTotal * $discountFactor, $precision);
        if ($taxIncluded) {
            $grandTotal = $this->round($discountBase - $headerDiscountAmount, $precision);
            $subtotalAfterDiscount = $this->round($grandTotal - $taxTotal, $precision);
            $headerDiscountAmount = $this->round($subtotalAfterLineDiscount - $subtotalAfterDiscount, $precision);
        } else {
            $subtotalAfterDiscount = $this->round($subtotalAfterLineDiscount - $headerDiscountAmount, $precision);
            $grandTotal = $this->round($subtotalAfterDiscount + $taxTotal, $precision);
        }

        // PPN yang tidak bisa dikreditkan menjadi bagian nilai barang: stok, jurnal, dan retur membaca nilai baris.
        $calculatedLines = array_map(fn (array $line): array => $this->withTaxInCost($line, $precision), $calculatedLines);
        $creditableTaxTotal = $this->round($this->sum($calculatedLines, 'tax_amount', $precision) * $discountFactor, $precision);
        $nonCreditableTaxTotal = $this->round($taxTotal - $creditableTaxTotal, $precision);
        $taxTotal = $creditableTaxTotal;
        $subtotalAfterDiscount = $this->round($subtotalAfterDiscount + $nonCreditableTaxTotal, $precision);
        $subtotalBeforeDiscount = $this->round($subtotalBeforeDiscount + $nonCreditableTaxTotal, $precision);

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
            'non_creditable_tax_total' => $nonCreditableTaxTotal,
            'grand_total' => $grandTotal,
        ];
    }

    private function withTaxInCost(array $line, int $precision): array
    {
        $isCreditable = $line['tax_is_creditable'] ?? true;
        unset($line['tax_is_creditable']);
        $tax = $isCreditable ? 0.0 : (float) $line['tax_amount'];
        $line['non_creditable_tax_amount'] = $tax;
        if ($tax > 0) {
            $line['gross_amount'] = $this->round((float) $line['gross_amount'] + $tax, $precision);
            $line['subtotal_after_discount'] = $this->round((float) $line['subtotal_after_discount'] + $tax, $precision);
            $line['tax_amount'] = 0.0;
        }

        return $line;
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
