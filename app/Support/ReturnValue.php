<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Money math for customer returns, in whole piasters. "Charged" means the invoice's stored total
 * (orders.total, after discount or manual total) — what the customer was billed, paid or not.
 * The return service checks the business rules (which invoice, which lines, how many may still be
 * returned under its locks); these guards only refuse numbers that can't be real.
 */
final class ReturnValue
{
    private const TOTAL_SCALE = 2;
    private const PRICE_SCALE = 4;

    /**
     * Each line's part of what the invoice charged, in proportion to its quantity × unit price.
     * The parts add up to $chargedTotal exactly; spare piasters go to the largest remainders,
     * ties to the lower line id.
     *
     * @param  array<int, float|int|string>  $grossByLine  order_item_id => quantity × unit_price (≤ 4 decimals)
     * @return array<int, float>  order_item_id => the line's part, in the order given
     */
    public static function lineShares(float $chargedTotal, array $grossByLine): array
    {
        $totalPiasters = self::wholeUnits($chargedTotal, self::TOTAL_SCALE, 'The invoice total');

        $grossUnits = [];
        foreach ($grossByLine as $lineId => $gross) {
            $grossUnits[$lineId] = self::wholeUnits($gross, self::PRICE_SCALE, "The value of line {$lineId}");
        }

        $grossSum = array_sum($grossUnits);

        if ($grossSum === 0) {
            if ($totalPiasters > 0) {
                throw new InvalidArgumentException(
                    'Every line of this invoice is free, so its charged total has no per-line split: cancel the invoice instead of returning items.'
                );
            }

            return array_map(fn () => 0.0, $grossByLine);
        }

        $piasters   = [];
        $remainders = [];
        foreach ($grossUnits as $lineId => $units) {
            $piasters[$lineId]   = intdiv($totalPiasters * $units, $grossSum);
            $remainders[$lineId] = ($totalPiasters * $units) % $grossSum;
        }

        $missing = $totalPiasters - array_sum($piasters);

        $byLargestRemainder = array_keys($remainders);
        usort($byLargestRemainder, fn ($a, $b) => [$remainders[$b], $a] <=> [$remainders[$a], $b]);

        foreach (array_slice($byLargestRemainder, 0, $missing) as $lineId) {
            $piasters[$lineId]++;
        }

        return array_map(fn ($p) => $p / 100, $piasters);
    }

    /**
     * What returning $quantity more units of a line is worth, after $returnedBefore units were already
     * returned. Returning the whole line, in any number of returns, adds up to $lineShare exactly.
     */
    public static function returnValue(float $lineShare, int $lineQuantity, int $returnedBefore, int $quantity): float
    {
        $sharePiasters = self::wholeUnits($lineShare, self::TOTAL_SCALE, 'The line share');

        if ($lineQuantity < 1) {
            throw new InvalidArgumentException("A line's quantity must be at least 1, got {$lineQuantity}.");
        }

        if ($returnedBefore < 0 || $quantity < 0) {
            throw new InvalidArgumentException("Returned quantities can't be negative (before: {$returnedBefore}, now: {$quantity}).");
        }

        if ($returnedBefore + $quantity > $lineQuantity) {
            throw new InvalidArgumentException(
                "Can't return {$quantity} more of a line of {$lineQuantity} with {$returnedBefore} already returned."
            );
        }

        $worthOfFirst = fn (int $units) => intdiv(2 * $sharePiasters * $units + $lineQuantity, 2 * $lineQuantity);

        return ($worthOfFirst($returnedBefore + $quantity) - $worthOfFirst($returnedBefore)) / 100;
    }

    /** A non-negative amount with at most $scale decimals, as a whole number of 10^-$scale units. */
    private static function wholeUnits(mixed $amount, int $scale, string $what): int
    {
        if (! is_int($amount) && ! is_float($amount) && ! (is_string($amount) && is_numeric($amount))) {
            throw new InvalidArgumentException("{$what} must be a number.");
        }

        $amount = (float) $amount;

        if (! is_finite($amount) || $amount < 0) {
            throw new InvalidArgumentException("{$what} must be a finite amount of zero or more.");
        }

        $units = $amount * 10 ** $scale;

        if (abs($units - round($units)) > 0.001) {
            throw new InvalidArgumentException("{$what} has more than {$scale} decimals.");
        }

        return (int) round($units);
    }
}
