<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

/**
 * Value semantics measured in Archicad 27 (reference/BEFUNDE.md).
 * Numbers are PHP floats, strings are PHP strings.
 */
final class Values
{
    /**
     * Absolute tolerance of '=' / '#'. Measured: 1=1.000001 → true, 1=1.00001 → false,
     * 1000=1000.001 → false, 1000000=1000000.1 → false (so not relative).
     */
    public const float EQ_EPS = 1e-5;

    /** STR(): Archicad shows at most 9 decimals (STR(x,20,10) → 9). */
    public const int STR_MAX_FRACTIONS = 9;

    /** Marker key that distinguishes a dictionary from an array value. */
    public const string DICT = "\0dict";

    public static function newDict(): array
    {
        return [self::DICT => true];
    }

    public static function isDict(mixed $v): bool
    {
        return is_array($v) && isset($v[self::DICT]);
    }

    public static function truthy(mixed $v): bool
    {
        // Measured: 1E-10 AND 1 → 1 — every non-zero number is true.
        if (is_array($v)) {
            throw new GdlError('Array/Dictionary als Wahrheitswert verwendet');
        }
        return is_string($v) ? $v !== '' : $v != 0.0;
    }

    public static function bool(bool $b): float
    {
        return $b ? 1.0 : 0.0;
    }

    public static function num(mixed $v, int $line = 0): float
    {
        if (is_float($v)) {
            return $v;
        }
        if (is_int($v)) {
            return (float) $v;
        }
        throw new GdlError(is_array($v) ? 'Zahl erwartet, Array/Dictionary gefunden' : 'Zahl erwartet, Zeichenkette gefunden', $line);
    }

    public static function str(mixed $v, int $line = 0): string
    {
        if (is_string($v)) {
            return $v;
        }
        throw new GdlError(is_array($v) ? 'Zeichenkette erwartet, Array/Dictionary gefunden' : 'Zeichenkette erwartet, Zahl gefunden', $line);
    }

    public static function compare(mixed $a, mixed $b, string $op, int $line): float
    {
        if (is_array($a) || is_array($b)) {
            throw new GdlError('Vergleich mit Array/Dictionary', $line);
        }
        if (is_string($a) || is_string($b)) {
            if (!is_string($a) || !is_string($b)) {
                throw new GdlError('Vergleich von Zahl und Zeichenkette', $line);
            }
            $c = strcmp($a, $b);
            return self::bool(match ($op) {
                '=' => $c === 0, '#' => $c !== 0, '<' => $c < 0, '>' => $c > 0, '<=' => $c <= 0, '>=' => $c >= 0,
            });
        }
        $eq = abs($a - $b) < self::EQ_EPS;

        // '<' and '>' are strict: a stair object relies on ABS(-1.1E-16) < 0.00001 being true
        // (with the '=' tolerance it would be false and the winder arc gets 270° instead of 90°).
        // '<=' / '>=' are exact as well (measured, AC 27: 1.00000001 <= 1 → false, 1 >= 1.000000000001 → false)
        return self::bool(match ($op) {
            '=' => $eq,
            '#' => !$eq,
            '<' => $a < $b,
            '>' => $a > $b,
            '<=' => $a <= $b,
            '>=' => $a >= $b,
        });
    }

    /**
     * STR(number, length, fractions): locale separators, round half away from zero,
     * pad left (length > 0) or right (length < 0). fractions >= |length| is an error.
     */
    public static function strFormat(float $x, float $length, float $fractions, Locale $locale, int $line): string
    {
        $len = (int) $length;
        $frac = (int) $fractions;
        if ($frac >= abs($len)) {
            throw new GdlError('Falsche Formatangabe in der STR-Funktion', $line);
        }
        $frac = max(0, min($frac, self::STR_MAX_FRACTIONS));

        $rounded = round($x, $frac);
        $digits = number_format(abs($rounded), $frac, '.', '');
        $negative = $rounded < 0 && (float) $digits != 0.0;

        // Measured (S05, S07): Archicad pads to |length| BEFORE inserting thousands
        // separators, so the field grows by the number of separators.
        $plain = ($negative ? '-' : '') . $digits;
        $pad = abs($len) - strlen($plain);
        [$int, $dec] = array_pad(explode('.', $digits, 2), 2, null);
        $int = $locale->thousands === '' ? $int : (string) preg_replace('/\B(?=(\d{3})+$)/', $locale->thousands, $int);
        $text = ($negative ? '-' : '') . $int . ($dec !== null ? $locale->decimal . $dec : '');
        if ($pad > 0) {
            $text = $len > 0 ? str_repeat(' ', $pad) . $text : $text . str_repeat(' ', $pad);
        }

        return $text;
    }

    /** Numbers written by the TEXT add-on (OUTPUT): 6 significant digits, decimal point. */
    public static function outputNumber(float $x): string
    {
        $s = sprintf('%.6g', $x);
        if ($s === '-0') {
            return '0';
        }

        return (string) preg_replace('/\.0e/', 'e', $s);
    }
}
