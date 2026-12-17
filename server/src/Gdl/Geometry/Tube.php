<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\Geometry;

/**
 * TUBE n, m, mask, u1, w1, s1, …, un, wn, sn, x1, y1, z1, a1, …, xm, ym, zm, am
 *
 * GDL Reference: V = path tangent, W ⟂ V pointing upward (local z), U completes the
 * right-handed U-V-W system. The cross-section (u, w) is rotated by angle_i in the U-W plane.
 * Joint sections lie in the bisector plane of the adjacent segments. The first and last
 * path points only define the end directions (they are not nodes).
 */
final class Tube
{
    /**
     * @return array{rings: list<list<array{0: float, 1: float, 2: float}>>, cross: list<array{0: float, 1: float}>, caps: array{0: bool, 1: bool}}|null
     */
    /**
     * @param int $head  values before n (TUBE{2}: top, bottom and cut material = 3)
     * @param int $stride values per cross-section point (TUBE{2}: u, w, s, mat = 4)
     */
    public static function build(array $a, int $resol, int $head = 0, int $stride = 3): ?array
    {
        $a = array_slice($a, $head);
        $n = (int) ($a[0] ?? 0);
        $m = (int) ($a[1] ?? 0);
        $mask = (int) ($a[2] ?? 0);
        // two points are enough when status codes describe the section: centre 900 + full circle 4000 (hewi.gsm)
        if ($n < 2 || $m < 4 || count($a) < 3 + $stride * $n + 4 * $m) {
            return null;
        }
        $pts = [];
        for ($i = 0; $i < $n; $i++) {
            $o = 3 + $stride * $i;
            $pts[] = [(float) $a[$o], (float) $a[$o + 1], (float) $a[$o + 2]];
        }
        $cross = Polyline::decode($pts, $resol, $seg, $sources)[0] ?? null;
        if ($cross === null || count($cross) < 3) {
            return null;
        }
        // side edges along the tube (selfGDL TUBE status): 0 visible, 1 only for the 3D calculation, 2 not smoothed
        // (visible); a point inside an arc has none. The status may carry a course code (900, 4000 …).
        $lateral = array_map(function (array $srcs) use ($pts): bool {
            foreach ($srcs as $i) {
                $st = (int) round($pts[$i][2]);
                $low = $st >= 1000 ? $st % 1000 : ($st >= 100 ? $st % 100 : $st);
                if ($low !== 1) {
                    return true;
                }
            }
            return false;
        }, $sources[0] ?? []);
        $path = [];
        $angles = [];
        for ($i = 0; $i < $m; $i++) {
            $o = 3 + $stride * $n + 4 * $i;
            $path[] = [(float) $a[$o], (float) $a[$o + 1], (float) $a[$o + 2]];
            $angles[] = (float) $a[$o + 3];
        }

        // frames per segment between path points k and k+1 (k = 0 … m-2)
        $frames = [];
        // a vertical first segment has no previous W (Reference: "the W axis in the previous path node is
        // used") → horizontal y axis, ASSUMPTION (not measured)
        $prevW = [0.0, 1.0, 0.0];
        for ($k = 0; $k < $m - 1; $k++) {
            $v = self::norm(self::sub($path[$k + 1], $path[$k]));
            $up = [0.0, 0.0, 1.0];
            $w = self::sub($up, self::scale($v, self::dot($up, $v)));
            if (self::len($w) < 1e-9) {
                // vertical tangent: the previous W gives the direction (Reference) — made perpendicular to
                // this segment, else the cross-section is skewed and shrinks (a downpipe came out conical)
                $w = self::sub($prevW, self::scale($v, self::dot($prevW, $v)));
                if (self::len($w) < 1e-9) {
                    $w = [0.0, 1.0, 0.0];
                }
            }
            $w = self::norm($w);
            $u = self::cross($v, $w);
            $frames[$k] = [$u, $v, $w];
            $prevW = $w;
        }

        $rings = [];
        for ($i = 1; $i <= $m - 2; $i++) {
            $din = $frames[$i - 1][1];
            $dout = $frames[$i][1];
            $bis = self::norm(self::add($din, $dout));
            if (self::len($bis) < 1e-9) {
                $bis = $dout;
            }
            [$u, $v, $w] = $i < $m - 2 ? $frames[$i] : $frames[$i - 1];
            $rad = deg2rad($angles[$i]);
            [$c, $s] = [cos($rad), sin($rad)];
            $ring = [];
            foreach ($cross as [$cu, $cw]) {
                $ru = $cu * $c - $cw * $s;
                $rw = $cu * $s + $cw * $c;
                $q = self::add($path[$i], self::add(self::scale($u, $ru), self::scale($w, $rw)));
                // slide along the segment direction onto the bisector plane of the joint
                $den = self::dot($v, $bis);
                if (abs($den) > 1e-9) {
                    $t = self::dot(self::sub($path[$i], $q), $bis) / $den;
                    $q = self::add($q, self::scale($v, $t));
                }
                $ring[] = array_map(fn ($x) => round($x, 9), $q);
            }
            $rings[] = $ring;
        }

        return ['rings' => $rings, 'cross' => $cross, 'caps' => [($mask & 1) === 1, ($mask & 2) === 2], 'lateral' => $lateral];
    }

    private static function add(array $a, array $b): array
    {
        return [$a[0] + $b[0], $a[1] + $b[1], $a[2] + $b[2]];
    }

    private static function sub(array $a, array $b): array
    {
        return [$a[0] - $b[0], $a[1] - $b[1], $a[2] - $b[2]];
    }

    private static function scale(array $a, float $s): array
    {
        return [$a[0] * $s, $a[1] * $s, $a[2] * $s];
    }

    private static function dot(array $a, array $b): float
    {
        return $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2];
    }

    private static function cross(array $a, array $b): array
    {
        return [$a[1] * $b[2] - $a[2] * $b[1], $a[2] * $b[0] - $a[0] * $b[2], $a[0] * $b[1] - $a[1] * $b[0]];
    }

    private static function len(array $a): float
    {
        return sqrt(self::dot($a, $a));
    }

    private static function norm(array $a): array
    {
        $l = self::len($a);

        return $l > 0 ? self::scale($a, 1 / $l) : $a;
    }
}
