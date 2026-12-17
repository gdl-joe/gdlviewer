<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\Geometry;

/**
 * Triangles of planar polygons (ear clipping; holes are joined to the outline by a bridge).
 * Used for faces without a three.js counterpart: PLANE, POLY, RECT, PGON, SLAB … (3D) .
 */
final class Triangulate
{
    /**
     * @param list<array{0: float, 1: float}> $outer
     * @param list<list<array{0: float, 1: float}>> $holes
     * @return list<array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}, 2: array{0: float, 1: float}}>
     */
    public static function polygon2d(array $outer, array $holes = []): array
    {
        $outer = self::clean($outer);
        if (count($outer) < 3) {
            return [];
        }
        if (self::area($outer) < 0) {
            $outer = array_reverse($outer);
        }
        // holes clockwise, joined in order of their rightmost point
        $hs = [];
        foreach ($holes as $h) {
            $h = self::clean($h);
            if (count($h) >= 3) {
                $hs[] = self::area($h) > 0 ? array_reverse($h) : $h;
            }
        }
        usort($hs, fn ($a, $b) => max(array_column($b, 0)) <=> max(array_column($a, 0)));
        foreach ($hs as $h) {
            $outer = self::bridge($outer, $h);
        }

        return self::earClip($outer);
    }

    /**
     * Planar polygon in 3D: projected onto the plane of its largest extent.
     *
     * @param list<array{0: float, 1: float, 2: float}> $outer
     * @param list<list<array{0: float, 1: float, 2: float}>> $holes
     * @return list<list<array{0: float, 1: float, 2: float}>> triangles (outward = normal of $outer)
     */
    public static function polygon3d(array $outer, array $holes = []): array
    {
        if (count($outer) < 3) {
            return [];
        }
        // Newell normal
        $n = [0.0, 0.0, 0.0];
        $c = count($outer);
        for ($i = 0; $i < $c; $i++) {
            [$x1, $y1, $z1] = $outer[$i];
            [$x2, $y2, $z2] = $outer[($i + 1) % $c];
            $n[0] += ($y1 - $y2) * ($z1 + $z2);
            $n[1] += ($z1 - $z2) * ($x1 + $x2);
            $n[2] += ($x1 - $x2) * ($y1 + $y2);
        }
        $ax = array_map('abs', $n);
        $drop = array_search(max($ax), $ax, true); // axis to drop
        [$u, $v] = match ($drop) { 0 => [1, 2], 1 => [2, 0], default => [0, 1] };
        $flip = $n[$drop] < 0;
        $to2 = fn (array $p) => $flip ? [$p[$v], $p[$u]] : [$p[$u], $p[$v]];
        // keep the 3D points per 2D key
        $map = [];
        $key = fn (array $p) => sprintf('%.9F|%.9F', $p[0], $p[1]);
        $all = array_merge([$outer], $holes);
        foreach ($all as $ring) {
            foreach ($ring as $p) {
                $map[$key($to2($p))] = $p;
            }
        }
        $tris = self::polygon2d(array_map($to2, $outer), array_map(fn ($h) => array_map($to2, $h), $holes));
        $out = [];
        foreach ($tris as $t) {
            $out[] = array_map(fn ($q) => $map[$key($q)] ?? [$q[0], $q[1], 0.0], $t);
        }

        return $out;
    }

    public static function area(array $p): float
    {
        $a = 0.0;
        $n = count($p);
        for ($i = 0; $i < $n; $i++) {
            $a += $p[$i][0] * $p[($i + 1) % $n][1] - $p[($i + 1) % $n][0] * $p[$i][1];
        }

        return $a / 2;
    }

    /** without repeated points and closing duplicate */
    private static function clean(array $p): array
    {
        $out = [];
        foreach ($p as $q) {
            $q = [(float) $q[0], (float) $q[1]];
            $last = end($out);
            if ($last === false || abs($last[0] - $q[0]) > 1e-12 || abs($last[1] - $q[1]) > 1e-12) {
                $out[] = $q;
            }
        }
        if (count($out) > 1 && abs($out[0][0] - end($out)[0]) < 1e-12 && abs($out[0][1] - end($out)[1]) < 1e-12) {
            array_pop($out);
        }

        return $out;
    }

    /** join a hole to the outline: rightmost hole point → nearest visible outline point to its right */
    private static function bridge(array $outer, array $hole): array
    {
        $hi = 0;
        foreach ($hole as $i => $p) {
            if ($p[0] > $hole[$hi][0]) {
                $hi = $i;
            }
        }
        $h = $hole[$hi];
        $best = null;
        $bestD = INF;
        foreach ($outer as $i => $p) {
            if ($p[0] < $h[0] - 1e-12) {
                continue;
            }
            $d = ($p[0] - $h[0]) ** 2 + ($p[1] - $h[1]) ** 2;
            if ($d < $bestD && !self::crosses($outer, $h, $p, $i)) {
                $bestD = $d;
                $best = $i;
            }
        }
        if ($best === null) {
            return $outer;
        }
        $ring = array_merge(array_slice($hole, $hi), array_slice($hole, 0, $hi), [$hole[$hi]]);

        return array_merge(array_slice($outer, 0, $best + 1), $ring, [$outer[$best]], array_slice($outer, $best + 1));
    }

    private static function crosses(array $poly, array $a, array $b, int $skip): bool
    {
        $n = count($poly);
        for ($i = 0; $i < $n; $i++) {
            $j = ($i + 1) % $n;
            if ($i === $skip || $j === $skip) {
                continue;
            }
            if (self::segmentsCross($a, $b, $poly[$i], $poly[$j])) {
                return true;
            }
        }

        return false;
    }

    private static function segmentsCross(array $p1, array $p2, array $p3, array $p4): bool
    {
        $d = fn ($a, $b, $c) => ($b[0] - $a[0]) * ($c[1] - $a[1]) - ($b[1] - $a[1]) * ($c[0] - $a[0]);
        $d1 = $d($p3, $p4, $p1);
        $d2 = $d($p3, $p4, $p2);
        $d3 = $d($p1, $p2, $p3);
        $d4 = $d($p1, $p2, $p4);

        return (($d1 > 1e-12 && $d2 < -1e-12) || ($d1 < -1e-12 && $d2 > 1e-12))
            && (($d3 > 1e-12 && $d4 < -1e-12) || ($d3 < -1e-12 && $d4 > 1e-12));
    }

    private static function earClip(array $p): array
    {
        $idx = array_keys($p);
        $tris = [];
        $guard = 0;
        while (count($idx) > 3 && $guard++ < 10000) {
            $n = count($idx);
            $found = false;
            for ($i = 0; $i < $n; $i++) {
                $a = $p[$idx[($i + $n - 1) % $n]];
                $b = $p[$idx[$i]];
                $c = $p[$idx[($i + 1) % $n]];
                $cross = ($b[0] - $a[0]) * ($c[1] - $a[1]) - ($b[1] - $a[1]) * ($c[0] - $a[0]);
                if ($cross <= 1e-14) {
                    continue; // reflex or degenerate
                }
                $inside = false;
                foreach ($idx as $k) {
                    $q = $p[$k];
                    if ($q === $a || $q === $b || $q === $c) {
                        continue;
                    }
                    if (self::inTriangle($q, $a, $b, $c)) {
                        $inside = true;
                        break;
                    }
                }
                if ($inside) {
                    continue;
                }
                $tris[] = [$a, $b, $c];
                array_splice($idx, $i, 1);
                $found = true;
                break;
            }
            if (!$found) {
                // self-intersecting or numerically degenerate rest: fan it
                for ($i = 1; $i < count($idx) - 1; $i++) {
                    $tris[] = [$p[$idx[0]], $p[$idx[$i]], $p[$idx[$i + 1]]];
                }
                return $tris;
            }
        }
        if (count($idx) === 3) {
            $tris[] = [$p[$idx[0]], $p[$idx[1]], $p[$idx[2]]];
        }

        return $tris;
    }

    private static function inTriangle(array $q, array $a, array $b, array $c): bool
    {
        $s = fn ($p1, $p2, $p3) => ($p1[0] - $p3[0]) * ($p2[1] - $p3[1]) - ($p2[0] - $p3[0]) * ($p1[1] - $p3[1]);
        $d1 = $s($q, $a, $b);
        $d2 = $s($q, $b, $c);
        $d3 = $s($q, $c, $a);

        return !((($d1 < -1e-12) || ($d2 < -1e-12) || ($d3 < -1e-12)) && (($d1 > 1e-12) || ($d2 > 1e-12) || ($d3 > 1e-12)));
    }
}
