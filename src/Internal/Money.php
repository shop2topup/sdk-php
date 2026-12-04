<?php

declare(strict_types=1);

namespace Shop2Topup\Internal;

/**
 * Money is a six-decimal USD string ("0.950000"), never a float.
 *
 * @internal
 */
final class Money
{
    private function __construct()
    {
    }

    /** true for a plain non-negative decimal string such as "0.950000" or "12" (no sign, exponent or spaces). */
    public static function isDecimalString(mixed $v): bool
    {
        return is_string($v) && preg_match('/^\d+(\.\d+)?$/D', $v) === 1;
    }

    /**
     * Server value → Money.
     * - A decimal string is kept as sent (padded to six decimals when it has fewer; never rounded).
     * - A JSON number (the pack list and discount_applied send numbers) is formatted to six decimals
     *   from its exact text (rounded half up when it has more than six). In `raw` arrays and error details a
     *   number with an exponent ("1e-6") is its exact text: it takes the same path.
     * - An int is formatted; a float (only from the caller's own data) goes through its shortest round-trip text.
     * - Anything else → null.
     */
    public static function from(mixed $v): ?string
    {
        if (Json::isMarked($v)) {
            return self::fromNumberText(Json::markedText($v));
        }
        if (is_string($v) && strpbrk($v, 'eE') !== false) {
            return self::fromNumberText($v);
        }
        if (is_string($v)) {
            $s = trim($v);
            if (preg_match('/^-?\d+(\.\d+)?$/D', $s) !== 1) {
                return null;
            }
            $dot = strpos($s, '.');
            if ($dot === false) {
                return $s . '.000000';
            }
            $decimals = strlen($s) - $dot - 1;
            return $decimals >= 6 ? $s : $s . str_repeat('0', 6 - $decimals);
        }
        if (is_int($v)) {
            return $v . '.000000';
        }
        if (is_float($v) && is_finite($v)) {
            $text = json_encode($v);
            return is_string($text) ? self::fromNumberText($text) : null;
        }
        return null;
    }

    /**
     * A JSON number token ("0.95", "1234.56789", "1e-6", "-2.5E3") → six-decimal string, computed on the digits
     * (no float on the way). null when the text is not a number or its exponent is absurd.
     */
    public static function fromNumberText(string $token): ?string
    {
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?(?:[eE]([+-]?\d+))?$/D', trim($token), $m) !== 1) {
            return null;
        }
        $negative = $m[1] === '-';
        $intPart = $m[2];
        $fracPart = $m[3] ?? '';
        $exp = isset($m[4]) ? (int) $m[4] : 0;
        if ($exp > 400 || $exp < -400) {
            return null;
        }

        $digits = $intPart . $fracPart;
        $point = strlen($intPart) + $exp;
        if ($point <= 0) {
            $digits = str_repeat('0', 1 - $point) . $digits;
            $point = 1;
        }
        if ($point > strlen($digits)) {
            $digits .= str_repeat('0', $point - strlen($digits));
        }
        $int = substr($digits, 0, $point);
        $frac = (string) substr($digits, $point);

        if (strlen($frac) > 6) {
            $roundUp = $frac[6] >= '5';
            $frac = substr($frac, 0, 6);
            if ($roundUp) {
                $sum = self::addOne($int . $frac);
                $int = substr($sum, 0, strlen($sum) - 6);
                $frac = substr($sum, -6);
            }
        } else {
            $frac = str_pad($frac, 6, '0');
        }
        $int = ltrim($int, '0');
        if ($int === '') {
            $int = '0';
        }
        $isZero = $int === '0' && $frac === '000000';
        return ($negative && !$isZero ? '-' : '') . $int . '.' . $frac;
    }

    /**
     * A non-negative whole number written as a JSON number token or a numeric string ("5", "5.0", "5e0", "50E-1",
     * "0.5e1") → int, computed on the digits (no float on the way). null for a fraction ("5.5", "5e-1"), a sign,
     * anything that is not a number, an absurd exponent, or a value beyond PHP_INT_MAX.
     */
    public static function wholeNumber(string $token): ?int
    {
        if (preg_match('/^(\d+)(?:\.(\d+))?(?:[eE]([+-]?\d+))?$/D', trim($token), $m) !== 1) {
            return null;
        }
        $intPart = $m[1];
        $fracPart = $m[2] ?? '';
        $exp = isset($m[3]) ? (int) $m[3] : 0; // the last group: absent when it did not match
        if ($exp > 400 || $exp < -400) {
            return null;
        }
        $digits = $intPart . $fracPart;
        $point = strlen($intPart) + $exp;
        if ($point <= 0) {
            $int = '';
            $frac = str_repeat('0', -$point) . $digits;
        } elseif ($point >= strlen($digits)) {
            $int = $digits . str_repeat('0', $point - strlen($digits));
            $frac = '';
        } else {
            $int = substr($digits, 0, $point);
            $frac = substr($digits, $point);
        }
        if (trim($frac, '0') !== '') {
            return null;
        }
        $int = ltrim($int, '0');
        if ($int === '') {
            return 0;
        }
        if (strlen($int) > 19 || (strlen($int) === 19 && strcmp($int, (string) PHP_INT_MAX) > 0)) {
            return null;
        }
        return (int) $int;
    }

    /** Adds one to a string of digits ("0999" → "1000"). */
    private static function addOne(string $digits): string
    {
        $i = strlen($digits) - 1;
        while ($i >= 0) {
            if ($digits[$i] === '9') {
                $digits[$i] = '0';
                $i--;
                continue;
            }
            $digits[$i] = (string) ((int) $digits[$i] + 1);
            return $digits;
        }
        return '1' . $digits;
    }
}
