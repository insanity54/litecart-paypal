<?php

declare(strict_types=1);

namespace LiteCartPayPal;

/**
 * Formats money values the way the PayPal Orders API expects them:
 * a plain decimal string, padded to the currency's exponent.
 *
 * Most currencies use two decimal places. PayPal rejects decimal
 * amounts for zero-decimal currencies (e.g. JPY, HUF, TWD) and expects
 * three places for currencies such as KWD and TND, so formatting must
 * follow the currency rather than always using two places.
 */
final class Currency
{
    /** @var list<string> */
    private const ZERO_DECIMAL = [
        'BIF', 'CLP', 'DJF', 'GNF', 'HUF', 'ISK', 'JPY', 'KMF',
        'KRW', 'PYG', 'RWF', 'TWD', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];

    /** @var list<string> */
    private const THREE_DECIMAL = [
        'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND',
    ];

    public static function exponent(string $currencyCode): int
    {
        $code = strtoupper(trim($currencyCode));

        if (in_array($code, self::ZERO_DECIMAL, true)) {
            return 0;
        }

        if (in_array($code, self::THREE_DECIMAL, true)) {
            return 3;
        }

        return 2;
    }

    public static function format(mixed $amount, string $currencyCode): string
    {
        $value = is_numeric($amount) ? (float) $amount : 0.0;

        return number_format($value, self::exponent($currencyCode), '.', '');
    }

    /**
     * Whether two amounts are equal once formatted for the currency.
     * Comparing formatted strings avoids float-equality pitfalls after
     * currency conversion (e.g. `payment_due / currency_value`).
     */
    public static function amountsEqual(mixed $a, mixed $b, string $currencyCode): bool
    {
        return self::format($a, $currencyCode) === self::format($b, $currencyCode);
    }
}
