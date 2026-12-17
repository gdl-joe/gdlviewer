<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\PolyOps;

/**
 * Arc edges of the PolyOperations add-on: the third value of a vertex is the view angle of the edge to the
 * next vertex in degrees, positive = counter-clockwise about the centre (centre left of the chord) —
 * measured in Archicad 27 (Lauf 10, ResizeContour of an arc edge).
 */
final class Arc
{
    /** Largest angle of one chord when arcs are approximated (degrees). */
    public const float STEP = 1.0;

    /** Centre and radius of the arc p → q with view angle $a (degrees, signed). @return array{0: float, 1: float, 2: float} */
    public static function circle(array $p, array $q, float $a): array
    {
        $dx = $q[0] - $p[0];
        $dy = $q[1] - $p[1];
        $len = hypot($dx, $dy);
        $h = deg2rad(abs($a)) / 2;
        $d = ($len / 2) / tan($h); // negative beyond 180°: centre on the other side
        $s = $a > 0 ? 1.0 : -1.0;
        $cx = ($p[0] + $q[0]) / 2 - $s * $dy / $len * $d;
        $cy = ($p[1] + $q[1]) / 2 + $s * $dx / $len * $d;

        return [$cx, $cy, ($len / 2) / sin($h)];
    }

    /** Points of the arc p → q (both ends included), at most STEP degrees apart. @return list<array{0: float, 1: float}> */
    public static function points(array $p, array $q, float $a): array
    {
        [$cx, $cy, $r] = self::circle($p, $q, $a);
        $k = max(1, (int) ceil(abs($a) / self::STEP));
        $t0 = atan2($p[1] - $cy, $p[0] - $cx);
        $out = [$p];
        for ($i = 1; $i < $k; $i++) {
            $t = $t0 + deg2rad($a) * $i / $k;
            $out[] = [$cx + $r * cos($t), $cy + $r * sin($t)];
        }
        $out[] = $q;

        return $out;
    }

    /** Signed sweep from p to q about the centre, in the direction of $sign (degrees, 0 < |sweep| ≤ 360). */
    public static function sweep(array $c, array $p, array $q, float $sign): float
    {
        $d = rad2deg(atan2($q[1] - $c[1], $q[0] - $c[0]) - atan2($p[1] - $c[1], $p[0] - $c[0]));
        if ($sign > 0) {
            while ($d <= 1e-9) {
                $d += 360;
            }
        } else {
            while ($d >= -1e-9) {
                $d -= 360;
            }
        }

        return $d;
    }
}
