<?php

namespace justinholtweb\datevz\helpers;

/**
 * Money in, DATEV decimals out.
 *
 * DATEV reads numbers in the German locale: comma as the decimal separator, no thousands
 * separator, and — for the `Umsatz` column — never a sign. Direction is carried by the
 * Soll/Haben column, so a signed amount reaching the file at all is a bug.
 */
abstract class Money
{
    /**
     * Round like an invoice does: two places, half away from zero.
     */
    public static function round(float $amount): float
    {
        return round($amount, 2);
    }

    /**
     * Money as integer cents, so equality comparisons stop lying about 0.1 + 0.2.
     */
    public static function cents(float $amount): int
    {
        return (int)round($amount * 100);
    }

    public static function fromCents(int $cents): float
    {
        return $cents / 100;
    }

    /**
     * `1234,56` — two decimals, comma separator, no grouping.
     */
    public static function format(float $amount, int $decimals = 2): string
    {
        return number_format(self::round($amount), $decimals, ',', '');
    }

    /**
     * The absolute value, formatted. Use for the `Umsatz` column.
     */
    public static function formatAbs(float $amount, int $decimals = 2): string
    {
        return self::format(abs($amount), $decimals);
    }

    /**
     * A tax rate as DATEV writes it: `19,00`.
     */
    public static function formatRate(float $rate): string
    {
        return number_format(round($rate, 2), 2, ',', '');
    }

    /**
     * Split an amount of cents across weighted buckets so that the parts add back up exactly.
     *
     * Pro-rating an order-level discount across three revenue lines and rounding each one
     * independently is how a batch ends up a cent out — and a Buchungsstapel that does not
     * reconcile is a batch the accountant hands straight back. The remainder is given to the
     * largest fractional parts, one cent at a time.
     *
     * @param array<array-key, float> $weights
     * @return array<array-key, int>
     */
    public static function distribute(int $totalCents, array $weights): array
    {
        if ($weights === []) {
            return [];
        }

        $absolute = array_map('abs', $weights);
        $sum = array_sum($absolute);
        $allocated = [];

        if ($sum <= 0) {
            // Nothing to weight by: the whole amount goes on the first bucket rather than
            // disappearing.
            foreach (array_keys($weights) as $index => $key) {
                $allocated[$key] = $index === 0 ? $totalCents : 0;
            }

            return $allocated;
        }

        $remainders = [];

        foreach ($absolute as $key => $weight) {
            $exact = $totalCents * ($weight / $sum);
            $whole = (int)($exact < 0 ? ceil($exact) : floor($exact));
            $allocated[$key] = $whole;
            $remainders[$key] = abs($exact - $whole);
        }

        $left = $totalCents - array_sum($allocated);
        $step = $left < 0 ? -1 : 1;

        arsort($remainders);

        while ($left !== 0) {
            foreach (array_keys($remainders) as $key) {
                if ($left === 0) {
                    break;
                }

                $allocated[$key] += $step;
                $left -= $step;
            }
        }

        return $allocated;
    }

    /**
     * The effective percentage rate of a tax amount over its base, rounded to two places.
     *
     * Commerce stores the money, not the rate that produced it; on an order the only honest way
     * back to a rate is the arithmetic. A zero base means a zero rate — not a division by zero.
     */
    public static function rateFor(float $tax, float $base): float
    {
        if (self::cents($base) === 0) {
            return 0.0;
        }

        return round(($tax / $base) * 100, 2);
    }
}
