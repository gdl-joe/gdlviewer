<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

/**
 * STR(format, value) and STR{2}(format, value, interval) — selfGDL STR / STR{2}, corrected by the
 * Archicad 27 reference run 3 (2026-10-07, reference/archicad/gdlweb_referenz_str_archicad.txt):
 *
 *   %[flags][*n][0][width][.precision][unit]
 *   flags  #  0 < |value| < 1: only the decimals (DIN 1356), ^ decimal point, no thousands separator,
 *          -  pad on the right, + explicit plus, ' ' space for positive numbers,
 *          ~  trailing zeros of the decimals are dropped (measured: 2,50 → 2,5; 2,00 → 2),
 *          0  (leading zero of the width) feet + inches: show 0 inches (measured: 1' vs 1'-0")
 *   *n     STR{2}: *1…*4 interval after the last decimal (returned separately); *5 / *6 rounding steps
 *          (measured table in format()), both reserve one more character of the width
 *   unit   m (default) mm cm dm e df di fi ffi fdi pt · sqm sqcm sqmm sqf sqi · cum l cucm cumm cuf cui cuy gal ·
 *          dd dms gr rad surv
 *
 * Numbers use the locale separators (decimal comma, thousands point); the width counts the number
 * without thousands separators and without the unit sign. Angle units are followed by a blank
 * ("45,50° ", "3,1416R "). Rounding is half-up with a small tolerance (1,2345 m → "123,5" cm).
 */
final class StrFormat
{
    private const array FACTOR = [
        '' => 1.0, 'm' => 1.0, 'mm' => 1000.0, 'cm' => 100.0, 'dm' => 10.0, 'df' => 1 / 0.3048, 'di' => 1 / 0.0254,
        // measured: "%8.2pt" of 0.01 gives "0,01" — no conversion
        'pt' => 1.0,
        'sqm' => 1.0, 'sqcm' => 1e4, 'sqmm' => 1e6, 'sqf' => 1 / 0.09290304, 'sqi' => 1 / 0.00064516,
        'cum' => 1.0, 'l' => 1000.0, 'cucm' => 1e6, 'cumm' => 1e9, 'cuf' => 1 / 0.028316846592, 'cui' => 1 / 0.000016387064,
        'cuy' => 1 / 0.764554857984, 'gal' => 1 / 0.003785411784,
        'dd' => 1.0, 'gr' => 400 / 360, 'rad' => M_PI / 180,
    ];

    /** unit signs after the number (not counted in the width); angles with a trailing blank (measured) */
    private const array SUFFIX = ['di' => '"', 'df' => "'", 'dd' => '° ', 'gr' => 'G ', 'rad' => 'R '];

    /** @return array{0: string, 1: string} text and interval (STR{2}) */
    public static function format(string $format, float $value, Locale $locale, int $line): array
    {
        if (trim($format) === '') {
            $format = '%#.3m';
        }
        $p = strpos($format, '%');
        if ($p === false || preg_match('/^%([#^\-+ ~]*)(?:\*(\d))?(\d*)(?:\.(\d+))?([a-zA-Z]*)/', substr($format, $p), $m) !== 1) {
            throw new GdlError("STR: ungültiges Format \"$format\"", $line);
        }
        $flags = $m[1];
        $star = ($m[2] ?? '') === '' ? 0 : (int) $m[2];
        $widthText = $m[3] ?? '';
        $zero = str_starts_with($widthText, '0');
        $width = $widthText === '' ? 0 : (int) $widthText;
        $precision = ($m[4] ?? '') === '' ? 3 : (int) $m[4];
        $unit = strtolower($m[5] ?? '');

        if (in_array($unit, ['fi', 'ffi', 'fdi', 'dms', 'surv', 'e'], true)) {
            return [self::pad(self::special($unit, $value, $precision, $flags, $zero, $locale), $width, $flags), ''];
        }
        if (!isset(self::FACTOR[$unit])) {
            throw new GdlError("STR: unbekannte Einheit \"$unit\" im Format \"$format\"", $line);
        }
        $x = $value * self::FACTOR[$unit];
        $precision = min($precision, 9);
        $interval = '';
        $reserve = 0;
        $abs = abs($x);
        if ($star >= 1 && $star <= 4) {
            // the shown digits are cut, the rest goes to the interval (rounded to the step)
            $step = [0.5, 0.25, 0.1, 0.01][$star - 1];
            $scaled = $abs * 10 ** $precision;
            $base = floor($scaled + 1e-9);
            $q = round(($scaled - $base) / $step) * $step;
            if ($q >= 1 - 1e-9) {
                $base += 1;
                $q = 0.0;
            }
            $abs = $base / 10 ** $precision;
            if ($q > 1e-9) {
                $hundredths = (int) round($q * 100);
                $interval = match ($star) {
                    3 => (string) intdiv($hundredths, 10),
                    4 => sprintf('%02d', $hundredths),
                    default => rtrim(sprintf('%02d', $hundredths), '0'),
                };
            }
        } elseif ($star === 5 || $star === 6) {
            // measured steps and decimals: *5 — .0 → 0,5 (1 decimal), .1 → 0,5 (1), .2 → 0,05 (2);
            // *6 — .0 → 0,25 (2), .1 → 0,025 (3), .2 → 0,25 (2). Beyond: *5 5·10^-p, *6 25·10^-p (ASSUMPTION)
            [$step, $decimals] = $star === 5
                ? [5 / 10 ** max($precision, 1), max($precision, 1)]
                : match ($precision) { 0 => [0.25, 2], 1 => [0.025, 3], default => [25 / 10 ** $precision, $precision] };
            $abs = self::halfUp($abs / $step, 0) * $step;
            $precision = $decimals;
            $reserve = 1;
        } else {
            $abs = self::halfUp($abs, $precision);
        }
        $negative = $x < 0 && $abs != 0.0;
        $digits = number_format($abs, $precision, '.', '');
        if (str_contains($flags, '~') && str_contains($digits, '.')) {
            $digits = rtrim(rtrim($digits, '0'), '.');
        }
        $sign = $negative ? '-' : (str_contains($flags, '+') ? '+' : (str_contains($flags, ' ') ? ' ' : ''));
        $us = str_contains($flags, '^');
        $thousands = $us ? '' : $locale->thousands;
        $decimal = $us ? '.' : $locale->decimal;
        if (str_contains($flags, '#') && $abs < 1 && $abs > 0 && str_contains($digits, '.')) {
            // DIN 1356: below 1 only the decimals, as a whole number
            $int = ltrim(substr($digits, strpos($digits, '.') + 1), '0');
            $plain = $sign . ($int === '' ? '0' : $int);
            $text = $sign . self::group($int === '' ? '0' : $int, $thousands);
        } else {
            [$int, $dec] = array_pad(explode('.', $digits, 2), 2, null);
            $plain = $sign . $digits;
            $text = $sign . self::group($int, $thousands) . ($dec !== null ? $decimal . $dec : '');
        }
        // the width counts the number without separators and without the unit sign (measured)
        $pad = $width + $reserve - mb_strlen($plain);
        $text .= self::SUFFIX[$unit] ?? '';
        if ($pad > 0) {
            $text = str_contains($flags, '-') ? $text . str_repeat(' ', $pad) : str_repeat(' ', $pad) . $text;
        }

        return [$text, $interval];
    }

    /** Half-up rounding with a tolerance against binary fractions (123,45 stored as 123,4499…). */
    private static function halfUp(float $x, int $precision): float
    {
        $s = $x * 10 ** $precision;

        return floor($s + 0.5 + 1e-9 * max(1.0, abs($s))) / 10 ** $precision;
    }

    private static function group(string $int, string $sep): string
    {
        return $sep === '' ? $int : (string) preg_replace('/\B(?=(\d{3})+$)/', $sep, $int);
    }

    private static function pad(string $text, int $width, string $flags): string
    {
        $pad = $width - mb_strlen($text);

        return $pad <= 0 ? $text : (str_contains($flags, '-') ? $text . str_repeat(' ', $pad) : str_repeat(' ', $pad) . $text);
    }

    /** Exponential, degrees-minutes-seconds, surveyor's bearing, feet + decimal inches, fractional inches. */
    private static function special(string $unit, float $value, int $precision, string $flags, bool $zero, Locale $locale): string
    {
        $dec = str_contains($flags, '^') ? '.' : $locale->decimal;
        $sign = $value < 0 ? '-' : '';
        $v = abs($value);
        $den = max(1, $precision);          // fi / ffi: the precision is the denominator (%.64fi)
        $precision = min($precision, 9);    // others: decimals
        switch ($unit) {
            case 'e':
                // measured: "1.235e+04" — C notation: decimal point, two-digit exponent
                $s = sprintf('%.' . $precision . 'e', $v);
                return $sign . (string) preg_replace('/e([+-])(\d)$/', 'e${1}0$2', $s);
            case 'dms':
                return $sign . self::dms($v, $precision, $dec) . ' ';
            case 'surv':
                // surveyor's bearing: angle counter-clockwise from x → N/S, angle towards O/W (German
                // Archicad: "N 60° 0' 0" O " for 30°, measured with .2); quadrant edges not measured
                $az = fmod(fmod(90 - $value, 360) + 360, 360);
                [$from, $angle, $to] = match (true) {
                    $az <= 90 => ['N', $az, 'O'],
                    $az <= 180 => ['S', 180 - $az, 'O'],
                    $az <= 270 => ['S', $az - 180, 'W'],
                    default => ['N', 360 - $az, 'W'],
                };
                return "$from " . self::dms($angle, $precision, $dec) . " $to ";
            case 'fdi':
                // measured: "4'-11.06"" — decimal point regardless of the locale
                $inches = $v / 0.0254;
                $feet = (int) floor($inches / 12 + 1e-9);
                return $sign . $feet . "'-" . number_format(self::halfUp($inches - 12 * $feet, $precision), $precision, '.', '') . '"';
            default: // fi, ffi
                $n = (int) round($v / 0.0254 * $den);
                $feet = $unit === 'ffi' ? intdiv($n, 12 * $den) : 0;
                $n -= $feet * 12 * $den;
                $whole = intdiv($n, $den);
                $num = $n % $den;
                $g = $num > 0 ? self::gcd($num, $den) : 1;
                $inch = ($whole > 0 || $num === 0 ? (string) $whole : '') . ($num > 0 ? ($whole > 0 ? ' ' : '') . ($num / $g) . '/' . ($den / $g) : '') . '"';
                if ($n === 0 && !$zero) {
                    // measured for ffi: 1 foot → "1'" (flag 0: "1'-0""); fi: empty text (selfGDL, flag 0)
                    return $unit === 'ffi' ? $sign . $feet . "'" : '';
                }
                return $sign . ($unit === 'ffi' ? $feet . "'-" : '') . $inch;
        }
    }

    /**
     * Degrees, minutes, seconds by precision — measured: .0 → "46°", .2 → "45° 30' 45""; ASSUMPTION:
     * .1 → degrees and minutes, .3 and more → seconds with (precision − 2) decimals.
     */
    private static function dms(float $v, int $precision, string $dec): string
    {
        if ($precision === 0) {
            return (int) self::halfUp($v, 0) . '°';
        }
        if ($precision === 1) {
            $minutes = (int) self::halfUp($v * 60, 0);
            return intdiv($minutes, 60) . '° ' . ($minutes % 60) . "'";
        }
        $places = $precision - 2;
        $total = self::halfUp($v * 3600, $places);
        $d = (int) floor($total / 3600 + 1e-12);
        $mi = (int) floor(($total - $d * 3600) / 60 + 1e-12);
        $s = $total - $d * 3600 - $mi * 60;

        return $d . '° ' . $mi . "' " . str_replace('.', $dec, number_format(max(0.0, $s), $places, '.', '')) . '"';
    }

    private static function gcd(int $a, int $b): int
    {
        return $b === 0 ? $a : self::gcd($b, $a % $b);
    }
}
