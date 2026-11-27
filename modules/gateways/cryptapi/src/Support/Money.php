<?php

namespace CryptApiGateway\Support;

/**
 * Money/decimal helpers.
 *
 * CryptAPI expects and returns amounts as decimal strings, never floats. These
 * helpers keep comparisons exact and formatting consistent throughout the
 * module.
 */
class Money
{
    /**
     * Format a numeric amount as a plain decimal string with a fixed number of
     * decimal places (no thousands separators, dot decimal point).
     *
     * @param mixed $amount
     * @param int   $decimals
     * @return string
     */
    public static function format($amount, $decimals = 2)
    {
        return number_format((float) $amount, $decimals, '.', '');
    }

    /**
     * Compare two amounts with a small tolerance to absorb floating point and
     * rounding noise.
     *
     * @param mixed $a
     * @param mixed $b
     * @param float $tolerance
     * @return int -1 if a < b, 0 if roughly equal, 1 if a > b.
     */
    public static function compare($a, $b, $tolerance = 0.00000001)
    {
        $diff = (float) $a - (float) $b;
        if (abs($diff) <= $tolerance) {
            return 0;
        }
        return $diff < 0 ? -1 : 1;
    }

    /**
     * Whether $paid covers $expected (allowing for the tolerance).
     *
     * @param mixed $paid
     * @param mixed $expected
     * @param float $tolerance
     * @return bool
     */
    public static function covers($paid, $expected, $tolerance = 0.00000001)
    {
        return self::compare($paid, $expected, $tolerance) >= 0;
    }

    /**
     * Whether an amount is a positive number at crypto precision. A quote that
     * is not (crypto() turns "0", "" or garbage into 0.00000000) must never be
     * stored or settled against: with a total of 0, any payment covers it.
     *
     * @param mixed $value
     * @return bool
     */
    public static function isPositive($value)
    {
        $string = self::toPlainString($value);

        if (function_exists('bccomp')) {
            return bccomp($string, '0', self::CRYPTO_DECIMALS) > 0;
        }

        return round((float) $string, self::CRYPTO_DECIMALS) > 0;
    }

    /**
     * Number of decimal places used for crypto amounts throughout the module
     * (matches the official plugins' 8-significant-decimal handling).
     */
    const CRYPTO_DECIMALS = 8;

    /**
     * Format a crypto amount as a fixed 8-decimal string.
     *
     * Uses bcmath when available for exact decimal handling; falls back to
     * float formatting, which is safe at 8 decimals for the magnitudes crypto
     * payments reach (doubles carry ~15 significant digits).
     *
     * @param mixed $value
     * @return string
     */
    public static function crypto($value)
    {
        if (function_exists('bcadd')) {
            // bcadd with 0 both normalises scientific notation-free strings
            // and truncates to the target scale.
            return bcadd(self::toPlainString($value), '0', self::CRYPTO_DECIMALS);
        }
        return number_format((float) $value, self::CRYPTO_DECIMALS, '.', '');
    }

    /**
     * @param mixed $a
     * @param mixed $b
     * @return string 8-decimal string of $a + $b.
     */
    public static function cryptoAdd($a, $b)
    {
        if (function_exists('bcadd')) {
            return bcadd(self::toPlainString($a), self::toPlainString($b), self::CRYPTO_DECIMALS);
        }
        return self::crypto((float) $a + (float) $b);
    }

    /**
     * @param mixed $a
     * @param mixed $b
     * @return string 8-decimal string of $a - $b.
     */
    public static function cryptoSub($a, $b)
    {
        if (function_exists('bcsub')) {
            return bcsub(self::toPlainString($a), self::toPlainString($b), self::CRYPTO_DECIMALS);
        }
        return self::crypto((float) $a - (float) $b);
    }

    /**
     * Render a numeric value as a plain decimal string bcmath can consume
     * (bc functions reject scientific notation such as "1.0E-7").
     *
     * @param mixed $value
     * @return string
     */
    private static function toPlainString($value)
    {
        $string = trim((string) $value);
        if ($string === '' || !is_numeric($string)) {
            return '0';
        }
        if (stripos($string, 'e') !== false) {
            return sprintf('%.10F', (float) $string);
        }
        return $string;
    }
}
