<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\PolyOps;

/**
 * ClipPolyline: the parts of a polyline inside a polygon, in the order of the polyline; every part keeps
 * the edge infos of its edges (measured, Lauf 10). Pieces on the polygon boundary count as inside (assumed).
 */
final class Lines
{
    /** @return list<array> polylines ['v' => vertices [x, y, angle, info], 'default' => …] */
    public static function clip(array $line, array $poly): array
    {
        $rings = [];
        $ringSegs = [];
        foreach ($poly['contours'] as $contour) {
            $n = count($contour);
            $ring = [];
            for ($i = 0; $i < $n; $i++) {
                $w = $contour[($i + 1) % $n];
                $pts = abs($contour[$i][2]) > 1e-9 ? Arc::points($contour[$i], $w, $contour[$i][2]) : [$contour[$i], $w];
                for ($j = 0; $j + 1 < count($pts); $j++) {
                    $ring[] = [(float) $pts[$j][0], (float) $pts[$j][1]];
                    $ringSegs[] = [[(float) $pts[$j][0], (float) $pts[$j][1]], [(float) $pts[$j + 1][0], (float) $pts[$j + 1][1]]];
                }
            }
            $rings[] = $ring;
        }

        $v = $line['v'];
        $scale = 1.0;
        foreach ($v as $p) {
            $scale = max($scale, abs($p[0]), abs($p[1]));
        }
        $eps = 1e-9 * $scale;

        // pieces along the polyline: [p, q, edge index], split where the polygon boundary crosses
        $runs = [];
        $cur = null;
        for ($e = 0; $e + 1 < count($v); $e++) {
            $pts = abs($v[$e][2]) > 1e-9 ? Arc::points($v[$e], $v[$e + 1], $v[$e][2]) : [$v[$e], $v[$e + 1]];
            for ($j = 0; $j + 1 < count($pts); $j++) {
                $p = [(float) $pts[$j][0], (float) $pts[$j][1]];
                $q = [(float) $pts[$j + 1][0], (float) $pts[$j + 1][1]];
                $ts = [0.0, 1.0];
                foreach ($ringSegs as [$a, $b]) {
                    $t = self::cross($p, $q, $a, $b, $eps);
                    if ($t !== null) {
                        $ts[] = $t;
                    }
                }
                $ts = array_values(array_unique(array_map(fn ($t) => round($t, 12), $ts)));
                sort($ts);
                for ($k = 0; $k + 1 < count($ts); $k++) {
                    $s = [$p[0] + ($q[0] - $p[0]) * $ts[$k], $p[1] + ($q[1] - $p[1]) * $ts[$k]];
                    $f = [$p[0] + ($q[0] - $p[0]) * $ts[$k + 1], $p[1] + ($q[1] - $p[1]) * $ts[$k + 1]];
                    if (hypot($f[0] - $s[0], $f[1] - $s[1]) <= $eps) {
                        continue;
                    }
                    $mx = ($s[0] + $f[0]) / 2;
                    $my = ($s[1] + $f[1]) / 2;
                    $in = Region::evenOdd($rings, $mx, $my) || self::onBoundary($ringSegs, $mx, $my, $eps);
                    if (!$in) {
                        $cur = null;
                        continue;
                    }
                    if ($cur === null) {
                        $runs[] = [];
                        $cur = count($runs) - 1;
                    }
                    $runs[$cur][] = [$s, $f, $e];
                }
            }
        }

        // pieces of the same edge joined; arcs get their partial angle, cut points lie on the arc
        $out = [];
        foreach ($runs as $pieces) {
            $verts = [];
            foreach ($pieces as [$s, $f, $e]) {
                $last = count($verts) - 1;
                if ($last >= 0 && $verts[$last]['e'] === $e) {
                    $verts[$last]['f'] = $f;
                    continue;
                }
                $verts[] = ['s' => $s, 'f' => $f, 'e' => $e];
            }
            $pv = [];
            foreach ($verts as $k => $piece) {
                $src = $v[$piece['e']];
                $carrier = Carrier::edge($src, $v[$piece['e'] + 1], (float) $src[2]);
                $s = Carrier::project($carrier, $piece['s']);
                $f = Carrier::project($carrier, $piece['f']);
                $a = $carrier[0] === 'circle' ? Arc::sweep([$carrier[1], $carrier[2]], $s, $f, $carrier[4]) : 0.0;
                $pv[] = [$s[0], $s[1], $a, $src[3]];
                if ($k === count($verts) - 1) {
                    $pv[] = [$f[0], $f[1], 0.0, $line['default']];
                }
            }
            $out[] = ['v' => $pv, 'default' => $line['default']];
        }

        return $out;
    }

    /** Parameter on p → q where segment a → b crosses or touches it, or null. */
    private static function cross(array $p, array $q, array $a, array $b, float $eps): ?float
    {
        $rx = $q[0] - $p[0];
        $ry = $q[1] - $p[1];
        $sx = $b[0] - $a[0];
        $sy = $b[1] - $a[1];
        $den = $rx * $sy - $ry * $sx;
        if (abs($den) < 1e-15) {
            return null; // parallel: the overlap needs no split, its pieces lie on the boundary
        }
        $qx = $a[0] - $p[0];
        $qy = $a[1] - $p[1];
        $t = ($qx * $sy - $qy * $sx) / $den;
        $u = ($qx * $ry - $qy * $rx) / $den;
        $lr = hypot($rx, $ry) ?: 1.0;
        $ls = hypot($sx, $sy) ?: 1.0;
        if ($t < -$eps / $lr || $t > 1 + $eps / $lr || $u < -$eps / $ls || $u > 1 + $eps / $ls) {
            return null;
        }

        return min(1.0, max(0.0, $t));
    }

    private static function onBoundary(array $segs, float $x, float $y, float $eps): bool
    {
        foreach ($segs as [$a, $b]) {
            $dx = $b[0] - $a[0];
            $dy = $b[1] - $a[1];
            $l2 = $dx * $dx + $dy * $dy;
            if ($l2 <= 0) {
                continue;
            }
            $t = max(0.0, min(1.0, (($x - $a[0]) * $dx + ($y - $a[1]) * $dy) / $l2));
            if (hypot($a[0] + $t * $dx - $x, $a[1] + $t * $dy - $y) <= 10 * $eps) {
                return true;
            }
        }

        return false;
    }
}
