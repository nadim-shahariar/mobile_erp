<?php

declare(strict_types=1);

namespace App\Domain\Sales;

use App\Support\Money;

final class SellingPriceGuard
{
    /** Allocate invoice discounts proportionally, rounding cumulative amounts to cents. */
    public function warnings(array $lines, Money $invoiceDiscount): array
    {
        $subtotal = Money::zero();
        foreach ($lines as $line) {
            $subtotal = $subtotal->add($line['net']);
        }
        $warnings = [];
        $running = Money::zero();
        $allocated = Money::zero();
        foreach ($lines as $index => $line) {
            $running = $running->add($line['net']);
            $cumulative = $subtotal->isPositive()
                ? Money::of(bcdiv(bcmul($invoiceDiscount->amount, $running->amount, 8), $subtotal->amount, 8))
                : Money::zero();
            $net = $line['net']->sub($cumulative->sub($allocated));
            $allocated = $cumulative;
            if ($line['cost']->greaterThan($net)) {
                $warnings[$index] = 'Selling price after discounts is below buying price + additional costs. Increase the price or reduce the discount.';
            }
        }

        return $warnings;
    }
}
