<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

/**
 * Decodes an integer literal without executing source or invoking a radix
 * conversion that warns when its result exceeds PHP_INT_MAX.
 *
 * Preconditions: the lexer supplies an unsigned integer literal spelling.
 * Thread-safety: stateless.
 * Side effects: none.
 * Example: IntegerLiteralValue::parse('0xff') returns 255.
 * References: PHP integer literal syntax; Zend lexer overflow promotion.
 *
 * @internal
 */
final class IntegerLiteralValue
{
    private function __construct() {}

    public static function parse(string $raw): int|float|null
    {
        $digits = \strtolower(\str_replace(search: '_', replace: '', subject: $raw));
        if ($digits === '') {
            return null;
        }

        $prefix = \substr(string: $digits, offset: 0, length: 2);

        return match (true) {
            $prefix === '0x' => self::radix(digits: \substr($digits, 2), base: 16, alphabet: '0123456789abcdef'),
            $prefix === '0b' => self::radix(digits: \substr($digits, 2), base: 2, alphabet: '01'),
            $prefix === '0o' => self::radix(digits: \substr($digits, 2), base: 8, alphabet: '01234567'),
            \strlen($digits) > 1 && $digits[0] === '0' => self::radix(digits: $digits, base: 8, alphabet: '01234567'),
            default => self::decimal($digits),
        };
    }

    private static function decimal(string $digits): int|float|null
    {
        if (!\ctype_digit($digits)) {
            return null;
        }
        $value = \filter_var($digits, \FILTER_VALIDATE_INT);

        return $value === false ? (float) $digits : $value;
    }

    private static function radix(string $digits, int $base, string $alphabet): int|float|null
    {
        $length = \strlen($digits);
        if ($length === 0 || \strspn($digits, $alphabet) !== $length) {
            return null;
        }

        // PHP arithmetic promotes an overflowing integer to a float. Unlike
        // hexdec/bindec/octdec on newer runtimes, this does not emit a notice.
        $value = 0;
        for ($i = 0; $i < $length; ++$i) {
            $digit = \strpos($alphabet, $digits[$i]);
            \assert($digit !== false); // the lexer admits only digits of the base's alphabet (E-077).
            if ($value > \intdiv(\PHP_INT_MAX - $digit, $base)) {
                return self::overflow(digits: \substr($digits, $i), base: $base, alphabet: $alphabet, value: (float) $value);
            }
            $value = $value * $base + $digit;
        }

        return $value;
    }

    private static function overflow(string $digits, int $base, string $alphabet, float $value): float
    {
        $length = \strlen($digits);
        for ($i = 0; $i < $length; ++$i) {
            $digit = \strpos($alphabet, $digits[$i]);
            \assert($digit !== false); // the lexer admits only digits of the base's alphabet (E-077).
            $value = $value * (float) $base + (float) $digit;
        }

        return $value;
    }
}
