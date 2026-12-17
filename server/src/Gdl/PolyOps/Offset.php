<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\PolyOps;

/**
 * Edge offsets of the PolyOperations add-on: every edge moves parallel by its own distance (arcs stay
 * concentric), new corners where the moved neighbours meet. Positive = to the right of the direction of
 * travel — outwards of a counter-clockwise contour, also for polylines (measured, Lauf 10: OffsetPolyline
 * −0.2 moves a polyline running in +y to −x).
 */
final class Offset
{
    /**
     * Closed contour, vertices [x, y, angle, info], offset per edge (edge i = vertex i → i+1).
     *
     * @param list<float> $d
     * @return list<array>
     */
    public static function closed(array $v, array $d): array
    {
        $n = count($v);
        if ($n < 2) {
            return $v;
        }
        $o = [];
        for ($i = 0; $i < $n; $i++) {
            $o[$i] = Carrier::offset(Carrier::edge($v[$i], $v[($i + 1) % $n], (float) $v[$i][2]), $d[$i] ?? 0.0);
        }
        $pts = [];
        for ($i = 0; $i < $n; $i++) {
            $pts[$i] = self::corner($o[($i - 1 + $n) % $n], $o[$i], $v[$i]);
        }

        return self::withAngles($v, $pts, $o, true);
    }

    /**
     * Open polyline: inner corners as for contours; the ends move perpendicular — or along the given vectors
     * (PolylineOffsetVectors; a vector parallel to the edge falls back to perpendicular, measured Lauf 10).
     *
     * @return list<array>
     */
    public static function open(array $v, float $d, ?array $startVec = null, ?array $endVec = null): array
    {
        $n = count($v);
        if ($n < 2) {
            return $v;
        }
        $o = [];
        for ($i = 0; $i + 1 < $n; $i++) {
            $o[$i] = Carrier::offset(Carrier::edge($v[$i], $v[$i + 1], (float) $v[$i][2]), $d);
        }
        $pts = [];
        $pts[0] = self::end($o[0], $v[0], $startVec);
        for ($i = 1; $i + 1 < $n; $i++) {
            $pts[$i] = self::corner($o[$i - 1], $o[$i], $v[$i]);
        }
        $pts[$n - 1] = self::end($o[$n - 2], $v[$n - 1], $endVec);

        return self::withAngles($v, $pts, $o, false);
    }

    private static function corner(array $before, array $after, array $p): array
    {
        $a = Carrier::project($before, $p);
        $b = Carrier::project($after, $p);
        $near = [($a[0] + $b[0]) / 2, ($a[1] + $b[1]) / 2];
        if (hypot($a[0] - $b[0], $a[1] - $b[1]) < 1e-12) {
            return $near;
        }

        return Carrier::meet($before, $after, $near, INF) ?? $b;
    }

    private static function end(array $carrier, array $p, ?array $vec): array
    {
        if ($vec !== null && hypot($vec[0], $vec[1]) > 1e-12) {
            $len = hypot($vec[0], $vec[1]);
            $hit = Carrier::meet(['line', (float) $p[0], (float) $p[1], $vec[0] / $len, $vec[1] / $len], $carrier, Carrier::project($carrier, $p), INF);
            if ($hit !== null) {
                return $hit;
            }
        }

        return Carrier::project($carrier, $p);
    }

    /** New vertices with the view angles of the moved arcs (straight where an arc shrank to nothing). */
    private static function withAngles(array $v, array $pts, array $o, bool $closed): array
    {
        $n = count($v);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $a = 0.0;
            $c = $o[$i] ?? null;
            if ($c !== null && $c[0] === 'circle' && $c[3] > 1e-12 && ($closed || $i + 1 < $n)) {
                $a = Arc::sweep([$c[1], $c[2]], $pts[$i], $pts[($i + 1) % $n], $c[4]);
            }
            $out[] = [$pts[$i][0], $pts[$i][1], $a, $v[$i][3]];
        }

        return $out;
    }
}
