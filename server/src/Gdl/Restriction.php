<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

/**
 * Applies a VALUES restriction to a value.
 *
 * Rules (selfGDL, VALUES — not measured in Archicad yet):
 * - a value entered by the user outside the definition → nearest allowed value
 * - a stored value that is not (or no longer) allowed → first value of the list
 * - CUSTOM allows any value; ranges with STEP snap to start + k·step
 */
final class Restriction
{
    /**
     * @param array{values: list<float|string>, ranges: list<array>, custom: bool} $def
     */
    public static function allows(array $def, float|string $value): bool
    {
        if ($def['custom']) {
            return true;
        }
        foreach ($def['values'] as $v) {
            if (is_string($v) !== is_string($value)) {
                continue;
            }
            if (is_string($v) ? $v === $value : abs($v - $value) < Values::EQ_EPS) {
                return true;
            }
        }
        if (is_float($value)) {
            foreach ($def['ranges'] as $r) {
                if (self::inRange($r, $value)) {
                    return true;
                }
            }
        }

        return $def['values'] === [] && $def['ranges'] === [];
    }

    /**
     * @param bool $userInput true for the parameter the user just changed (GLOB_MODPAR_NAME)
     */
    public static function correct(array $def, float|string|array $value, bool $userInput, bool $integer): float|string|array
    {
        if (is_array($value)) {
            // restriction applies to every item of an array parameter
            return array_map(fn ($v) => is_array($v) ? self::correct($def, $v, $userInput, $integer) : self::correct($def, $v, $userInput, $integer), $value);
        }
        if ($integer && is_float($value)) {
            $value = round($value);
        }
        if (self::allows($def, $value)) {
            return $value;
        }
        if (is_float($value) && ($userInput || $def['values'] === [])) {
            $best = null;
            $bestDist = INF;
            foreach (self::candidates($def, $value) as $c) {
                $d = abs($c - $value);
                if ($d < $bestDist) {
                    [$best, $bestDist] = [$c, $d];
                }
            }
            if ($best !== null) {
                return $integer ? round($best) : $best;
            }
        }

        return $def['values'][0] ?? $value;
    }

    private static function inRange(array $r, float $v): bool
    {
        $e = Values::EQ_EPS;
        if ($r['lo'] !== null && ($r['loIncl'] ? $v < $r['lo'] - $e : $v <= $r['lo'] + $e)) {
            return false;
        }
        if ($r['hi'] !== null && ($r['hiIncl'] ? $v > $r['hi'] + $e : $v >= $r['hi'] - $e)) {
            return false;
        }
        if ($r['step'] !== null && $r['step'] > 0) {
            $k = ($v - ($r['stepStart'] ?? 0.0)) / $r['step'];
            if (abs($k - round($k)) * $r['step'] > $e) {
                return false;
            }
        }

        return true;
    }

    /** @return list<float> nearest allowed numbers to $v */
    private static function candidates(array $def, float $v): array
    {
        $out = array_values(array_filter($def['values'], 'is_float'));
        foreach ($def['ranges'] as $r) {
            $c = $v;
            if ($r['step'] !== null && $r['step'] > 0) {
                $start = $r['stepStart'] ?? 0.0;
                $c = $start + round(($v - $start) / $r['step']) * $r['step'];
            }
            if ($r['lo'] !== null && $c < $r['lo']) {
                $c = $r['lo'];
            }
            if ($r['hi'] !== null && $c > $r['hi']) {
                $c = $r['hi'];
            }
            $out[] = $c;
        }

        return $out;
    }
}
