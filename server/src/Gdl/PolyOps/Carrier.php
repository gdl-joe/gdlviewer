<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\PolyOps;

/**
 * Line or circle an edge lies on: ['line', px, py, dx, dy] (unit direction) or ['circle', cx, cy, r, sense]
 * (sense +1 = arc runs counter-clockwise).
 */
final class Carrier
{
    /** Carrier of an edge p → q with view angle $a. */
    public static function edge(array $p, array $q, float $a): array
    {
        if (abs($a) > 1e-9) {
            [$cx, $cy, $r] = Arc::circle($p, $q, $a);
            return ['circle', $cx, $cy, $r, $a > 0 ? 1.0 : -1.0];
        }
        $len = hypot($q[0] - $p[0], $q[1] - $p[1]) ?: 1.0;

        return ['line', $p[0], $p[1], ($q[0] - $p[0]) / $len, ($q[1] - $p[1]) / $len];
    }

    /** Carrier of a source segment of Region. */
    public static function of(array $seg): array
    {
        return $seg['arc'] !== null
            ? ['circle', $seg['arc'][0], $seg['arc'][1], $seg['arc'][2], $seg['arc'][3] > 0 ? 1.0 : -1.0]
            : self::edge($seg['P'], $seg['Q'], 0.0);
    }

    /** The carrier moved by $d to the right of the direction of travel (positive = outwards of a ccw contour). */
    public static function offset(array $c, float $d): array
    {
        if ($c[0] === 'circle') {
            return ['circle', $c[1], $c[2], $c[3] + $d * $c[4], $c[4]];
        }

        return ['line', $c[1] + $d * $c[4], $c[2] - $d * $c[3], $c[3], $c[4]];
    }

    /** Point of the carrier closest to p. */
    public static function project(array $c, array $p): array
    {
        if ($c[0] === 'circle') {
            $dx = $p[0] - $c[1];
            $dy = $p[1] - $c[2];
            $l = hypot($dx, $dy) ?: 1.0;
            return [$c[1] + $dx / $l * $c[3], $c[2] + $dy / $l * $c[3]];
        }
        $t = ($p[0] - $c[1]) * $c[3] + ($p[1] - $c[2]) * $c[4];

        return [$c[1] + $t * $c[3], $c[2] + $t * $c[4]];
    }

    /** Intersection of two carriers nearest to $near (at most $max away), or null. */
    public static function meet(array $c1, array $c2, array $near, float $max): ?array
    {
        if ($c1[0] === 'line' && $c2[0] === 'line') {
            $den = $c1[3] * $c2[4] - $c1[4] * $c2[3];
            if (abs($den) < 1e-12) {
                return null;
            }
            $t = (($c2[1] - $c1[1]) * $c2[4] - ($c2[2] - $c1[2]) * $c2[3]) / $den;
            $cands = [[$c1[1] + $t * $c1[3], $c1[2] + $t * $c1[4]]];
        } elseif ($c1[0] === 'circle' && $c2[0] === 'circle') {
            $cands = self::circles($c1, $c2);
        } else {
            [$line, $circle] = $c1[0] === 'line' ? [$c1, $c2] : [$c2, $c1];
            $cands = self::lineCircle($line, $circle);
        }
        $best = null;
        $bestD = $max;
        foreach ($cands as $p) {
            $d = hypot($p[0] - $near[0], $p[1] - $near[1]);
            if ($d <= $bestD) {
                $bestD = $d;
                $best = $p;
            }
        }

        return $best;
    }

    /** @return list<array{0: float, 1: float}> */
    private static function lineCircle(array $l, array $c): array
    {
        // p + t·d with |p + t·d − c| = r
        $fx = $l[1] - $c[1];
        $fy = $l[2] - $c[2];
        $b = $fx * $l[3] + $fy * $l[4];
        $cc = $fx * $fx + $fy * $fy - $c[3] * $c[3];
        $disc = $b * $b - $cc;
        if ($disc < 0) {
            if ($disc < -1e-9 * $c[3] * $c[3]) {
                return [];
            }
            $disc = 0.0;
        }
        $s = sqrt($disc);

        return array_map(fn ($t) => [$l[1] + $t * $l[3], $l[2] + $t * $l[4]], [-$b - $s, -$b + $s]);
    }

    /** @return list<array{0: float, 1: float}> */
    private static function circles(array $a, array $b): array
    {
        $dx = $b[1] - $a[1];
        $dy = $b[2] - $a[2];
        $d = hypot($dx, $dy);
        if ($d < 1e-12) {
            return [];
        }
        $x = ($d * $d + $a[3] * $a[3] - $b[3] * $b[3]) / (2 * $d);
        $h2 = $a[3] * $a[3] - $x * $x;
        if ($h2 < 0) {
            if ($h2 < -1e-9 * $a[3] * $a[3]) {
                return [];
            }
            $h2 = 0.0;
        }
        $h = sqrt($h2);
        $mx = $a[1] + $dx * $x / $d;
        $my = $a[2] + $dy * $x / $d;

        return [[$mx - $dy * $h / $d, $my + $dx * $h / $d], [$mx + $dy * $h / $d, $my - $dx * $h / $d]];
    }
}
