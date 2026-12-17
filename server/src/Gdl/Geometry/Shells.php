<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\Geometry;

/**
 * EXTRUDEDSHELL / REVOLVEDSHELL / REVOLVEDSHELLANGULAR: an open profile polyline, thickened to a band in its
 * plane, then extruded between two sloped planes or turned about the x axis; finally the pre-thicken
 * transformation. Measured in Archicad 27 (Lauf 11, 3D export, reference/expected/archicad_ref_lauf11_shell_*):
 * - the thickness lies LEFT of the polyline direction, `flipped` puts it right; `offset` moves the band away
 *   from the polyline by that much (in the thickness direction); corners mitred, ends square
 * - EXTRUDEDSHELL: extruded along z between the bottom and top plane; a plane falls LEFT of its reference line
 *   for angle > 0 (the other way round than SPRISM_ in this viewer)
 * - REVOLVEDSHELL: about the x axis, angle 0 = +y, positive towards +z, from alphaOffset by alpha
 * - REVOLVEDSHELLANGULAR: the faceted surface is thickened (offset along each facet's normal), the segments
 *   end in the radial planes; segmentation type 1: steps of 360°/n, type 2: alpha/n
 * - trimmingBody 1: no thickness, the polyline closed to a contour (measured: a straight line gives a plane face)
 */
final class Shells
{
    /**
     * Band around an open polyline: left side between d1 and d2 (negative = right), corners mitred.
     *
     * @param list<array{0: float, 1: float}> $pts
     * @return list<array{0: float, 1: float}> closed contour, counter-clockwise
     */
    public static function band(array $pts, float $d1, float $d2): array
    {
        $pts = self::clean($pts);
        if (count($pts) < 2 || abs($d2 - $d1) < 1e-12) {
            return [];
        }
        $band = array_merge(self::offsetLine($pts, $d1), array_reverse(self::offsetLine($pts, $d2)));

        return Triangulate::area($band) < 0 ? array_reverse($band) : $band;
    }

    /** The polyline moved by d to the left (negative = right), corners mitred, ends square. @return list<array{0: float, 1: float}> */
    public static function offsetLine(array $pts, float $d): array
    {
        $n = count($pts);
        $normals = [];
        for ($i = 0; $i + 1 < $n; $i++) {
            $dx = $pts[$i + 1][0] - $pts[$i][0];
            $dy = $pts[$i + 1][1] - $pts[$i][1];
            $len = hypot($dx, $dy) ?: 1.0;
            $normals[] = [-$dy / $len, $dx / $len];
        }
        // an arc at an end (equal chords turning by the same small angle): the end is square to the arc's
        // tangent, not to its first chord — measured (case 5: half circle, band ends on y = 0)
        $endNormal = function (int $seg, int $next, float $side) use ($normals): array {
            $nv = $normals[$seg];
            $other = $normals[$next] ?? null;
            if ($other === null) {
                return $nv;
            }
            $turn = atan2($nv[0] * $other[1] - $nv[1] * $other[0], $nv[0] * $other[0] + $nv[1] * $other[1]);
            if (abs($turn) < 1e-9 || abs($turn) > deg2rad(45)) {
                return $nv;
            }
            $r = $side * $turn / 2;
            return [$nv[0] * cos($r) - $nv[1] * sin($r), $nv[0] * sin($r) + $nv[1] * cos($r)];
        };
        $arcAt = function (int $a, int $b, int $c) use ($pts): bool {
            if (!isset($pts[$c])) {
                return false;
            }
            $l1 = hypot($pts[$b][0] - $pts[$a][0], $pts[$b][1] - $pts[$a][1]);
            $l2 = hypot($pts[$c][0] - $pts[$b][0], $pts[$c][1] - $pts[$b][1]);
            return abs($l1 - $l2) <= 1e-6 * max($l1, $l2);
        };
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            if ($i === 0 || $i === $n - 1) {
                if ($i === 0) {
                    $nv = $n > 2 && $arcAt(0, 1, 2) ? $endNormal(0, 1, -1.0) : $normals[0];
                } else {
                    $nv = $n > 2 && $arcAt($n - 3, $n - 2, $n - 1) ? $endNormal($n - 2, $n - 3, -1.0) : $normals[$n - 2];
                }
                $out[] = [$pts[$i][0] + $d * $nv[0], $pts[$i][1] + $d * $nv[1]];
                continue;
            }
            [$ax, $ay] = $normals[$i - 1];
            [$bx, $by] = $normals[$i];
            $k = 1 + $ax * $bx + $ay * $by;
            $k = $k < 1e-6 ? 1e-6 : $k; // a reversal: no finite mitre
            $out[] = [$pts[$i][0] + $d * ($ax + $bx) / $k, $pts[$i][1] + $d * ($ay + $by) / $k];
        }

        return $out;
    }

    /**
     * Faceted surface of revolution with thickness (REVOLVEDSHELLANGULAR): per segment the profile (x, r·cos h)
     * — the facets of a segment are parallel to its mid plane — thickened in that plane, its points placed in
     * the radial planes at radius u / cos h. Caps at the ends of the turn and where the segment size changes.
     *
     * @param list<array{0: float, 1: float}> $profile open profile polyline (x, radius)
     * @return list<list<array{0: float, 1: float, 2: float}>>
     */
    public static function angular(array $profile, float $d1, float $d2, bool $closedProfile, float $start, float $alpha, int $type, int $segments): array
    {
        if ($alpha < 0) {
            $start += $alpha;
            $alpha = -$alpha;
        }
        $alpha = min(360.0, $alpha);
        $segments = max(1, $segments);
        $step = $type === 1 ? 360.0 / $segments : $alpha / $segments;
        $bounds = [$start];
        for ($t = $start + $step; $t < $start + $alpha - 1e-9; $t += $step) {
            $bounds[] = $t;
        }
        $bounds[] = $start + $alpha;
        $full = $alpha >= 360 - 1e-9;
        $tris = [];
        $count = count($bounds) - 1;
        $halves = [];
        for ($k = 0; $k < $count; $k++) {
            $halves[$k] = deg2rad(($bounds[$k + 1] - $bounds[$k]) / 2);
        }
        for ($k = 0; $k < $count; $k++) {
            $h = $halves[$k];
            if ($h <= 1e-12 || cos($h) <= 1e-9) {
                continue;
            }
            $flat = array_map(fn ($p) => [(float) $p[0], (float) $p[1] * cos($h)], $profile);
            $c = $closedProfile ? self::ccw(self::clean($flat)) : self::band($flat, $d1, $d2);
            if (count($c) < 3) {
                continue;
            }
            $at = fn (array $p, float $deg): array => [$p[0], $p[1] / cos($h) * cos(deg2rad($deg)), $p[1] / cos($h) * sin(deg2rad($deg))];
            $a0 = $bounds[$k];
            $a1 = $bounds[$k + 1];
            $n = count($c);
            for ($i = 0; $i < $n; $i++) {
                $p = $c[$i];
                $q = $c[($i + 1) % $n];
                [$p0, $q0, $p1, $q1] = [$at($p, $a0), $at($q, $a0), $at($p, $a1), $at($q, $a1)];
                $tris[] = [$p0, $q0, $q1];
                $tris[] = [$p0, $q1, $p1];
            }
            $prevSame = $k > 0 ? abs($halves[$k - 1] - $h) < 1e-12 : ($full && abs($halves[$count - 1] - $h) < 1e-12);
            $nextSame = $k < $count - 1 ? abs($halves[$k + 1] - $h) < 1e-12 : ($full && abs($halves[0] - $h) < 1e-12);
            $faces = Triangulate::polygon2d($c);
            foreach ($faces as $t) {
                if (!$prevSame) {
                    $tris[] = array_map(fn ($q) => $at($q, $a0), [$t[0], $t[2], $t[1]]);
                }
                if (!$nextSame) {
                    $tris[] = array_map(fn ($q) => $at($q, $a1), $t);
                }
            }
        }

        return $tris;
    }

    /** Points without repeats (consecutive points closer than 1e-9). */
    public static function clean(array $pts): array
    {
        $out = [];
        foreach ($pts as $p) {
            $last = $out[count($out) - 1] ?? null;
            if ($last === null || hypot($p[0] - $last[0], $p[1] - $last[1]) > 1e-9) {
                $out[] = [(float) $p[0], (float) $p[1]];
            }
        }

        return $out;
    }

    /** @return list<array{0: float, 1: float}> */
    public static function ccw(array $c): array
    {
        return Triangulate::area($c) < 0 ? array_reverse($c) : $c;
    }

    /**
     * Pre-thicken transformation (3 × 4, rows like XFORM) applied to triangles; mirrored transformations turn
     * the triangles round so that they keep facing outwards.
     */
    public static function transform(array $tris, array $t): array
    {
        $apply = fn (array $p): array => [
            $t[0] * $p[0] + $t[1] * $p[1] + $t[2] * $p[2] + $t[3],
            $t[4] * $p[0] + $t[5] * $p[1] + $t[6] * $p[2] + $t[7],
            $t[8] * $p[0] + $t[9] * $p[1] + $t[10] * $p[2] + $t[11],
        ];
        $det = $t[0] * ($t[5] * $t[10] - $t[6] * $t[9]) - $t[1] * ($t[4] * $t[10] - $t[6] * $t[8]) + $t[2] * ($t[4] * $t[9] - $t[5] * $t[8]);

        return array_map(function (array $tri) use ($apply, $det): array {
            $q = array_map($apply, $tri);
            return $det < 0 ? [$q[0], $q[2], $q[1]] : $q;
        }, $tris);
    }
}
