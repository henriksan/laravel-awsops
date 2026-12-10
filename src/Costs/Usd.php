<?php

declare(strict_types=1);

namespace LaravelAwsOps\Costs;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Shows an amount as US dollars with two decimals ("$1,234.56", "−$3.10"),
 * from the exact decimal: no float on the way.
 */
final class Usd
{
    public static function format(?BigDecimal $amount, bool $signed = false): string
    {
        if ($amount === null) {
            return '—';
        }

        $cents = $amount->toScale(2, RoundingMode::HalfUp);
        [$whole, $fraction] = explode('.', (string) $cents->abs());
        $sign = $cents->isNegative() ? '−' : ($signed && $cents->isPositive() ? '+' : '');

        return $sign.'$'.strrev(implode(',', str_split(strrev($whole), 3))).'.'.$fraction;
    }

    /** "+12.5%", "−3.0%"; "—" for null. */
    public static function percent(?BigDecimal $percent): string
    {
        if ($percent === null) {
            return '—';
        }

        $sign = $percent->isNegative() ? '−' : ($percent->isPositive() ? '+' : '');

        return $sign.$percent->abs().'%';
    }
}
