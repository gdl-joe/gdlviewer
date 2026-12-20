<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\Geometry;

/**
 * Triangle meshes of 3D shapes without a three.js counterpart (local coordinates).
 * Sources: GDL Reference 28 and selfGDL (relaunch) — one function per command family.
 *
 * Triangles are lists of three [x, y, z]; closed solids are oriented in the viewer.
 */
final class Shapes
{
    /**
     * Prism over contours (first = outline, rest = holes) between z = $bottom(x, y) and
     * z = $top(x, y), vertical side faces (CPRISM_, SPRISM_ …).
     *
     * @param list<list<array{0: float, 1: float}>> $contours
     * @return list<list<array{0: float, 1: float, 2: float}>>
     */
    public static function prism(array $contours, callable $top, ?callable $bottom = null, ?array &$roles = null): array
    {
        $bottom ??= fn (float $x, float $y): float => 0.0;
        $tris = [];
        $roles = []; // per triangle: 'B' bottom, 'T' top, [contour, edge] side (edge i runs from point i to i + 1)
        foreach (Triangulate::polygon2d($contours[0], array_slice($contours, 1)) as $t) {
            $tris[] = array_map(fn ($q) => [$q[0], $q[1], $bottom($q[0], $q[1])], [$t[0], $t[2], $t[1]]);
            $tris[] = array_map(fn ($q) => [$q[0], $q[1], $top($q[0], $q[1])], $t);
            array_push($roles, 'B', 'T');
        }
        foreach ($contours as $ci => $c) {
            $n = count($c);
            // bottom and top are always turned the same way (outline counter-clockwise, holes clockwise): the sides of
            // a contour given the other way round are flipped, the roles keep the edge numbers of the script
            $flip = (self::area($c) > 0) !== ($ci === 0);
            for ($i = 0; $i < $n; $i++) {
                [$x1, $y1] = $c[$i];
                [$x2, $y2] = $c[($i + 1) % $n];
                $b1 = [$x1, $y1, $bottom($x1, $y1)];
                $b2 = [$x2, $y2, $bottom($x2, $y2)];
                $t1 = [$x1, $y1, $top($x1, $y1)];
                $t2 = [$x2, $y2, $top($x2, $y2)];
                $tris[] = $flip ? [$b1, $t2, $b2] : [$b1, $b2, $t2];
                $tris[] = $flip ? [$b1, $t1, $t2] : [$b1, $t2, $t1];
                array_push($roles, [$ci, $i], [$ci, $i]);
            }
        }

        return $tris;
    }

    /**
     * Triangles of a grid of points (rows of equal length): each cell split along its first diagonal.
     *
     * @param list<list<array{0: float, 1: float, 2: float}>> $g
     * @return list<list<array{0: float, 1: float, 2: float}>>
     */
    public static function grid(array $g): array
    {
        $tris = [];
        for ($j = 0; $j + 1 < count($g); $j++) {
            for ($i = 0; $i + 1 < count($g[$j]); $i++) {
                [$p00, $p10, $p01, $p11] = [$g[$j][$i], $g[$j][$i + 1], $g[$j + 1][$i], $g[$j + 1][$i + 1]];
                $tris[] = [$p00, $p10, $p11];
                $tris[] = [$p00, $p11, $p01];
            }
        }

        return $tris;
    }

    /**
     * Vertical faces from the border of a grid (see grid()) down to z = $base.
     *
     * @param list<list<array{0: float, 1: float, 2: float}>> $g
     * @return list<list<array{0: float, 1: float, 2: float}>>
     */
    public static function skirt(array $g, float $base): array
    {
        $rows = count($g);
        $cols = count($g[0] ?? []);
        $ring = [];
        for ($i = 0; $i < $cols; $i++) {
            $ring[] = $g[0][$i];
        }
        for ($j = 1; $j < $rows; $j++) {
            $ring[] = $g[$j][$cols - 1];
        }
        for ($i = $cols - 2; $i >= 0; $i--) {
            $ring[] = $g[$rows - 1][$i];
        }
        for ($j = $rows - 2; $j >= 1; $j--) {
            $ring[] = $g[$j][0];
        }
        $tris = [];
        $n = count($ring);
        for ($k = 0; $k < $n; $k++) {
            $t1 = $ring[$k];
            $t2 = $ring[($k + 1) % $n];
            $b1 = [$t1[0], $t1[1], $base];
            $b2 = [$t2[0], $t2[1], $base];
            $tris[] = [$b1, $b2, $t2];
            $tris[] = [$b1, $t2, $t1];
        }

        return $tris;
    }

    /**
     * Grid of a bilinearly blended Coons patch: c1/c2 run along u (n points, at v = 0 and 1), c3/c4 along
     * v (m points, at u = 0 and 1); c1[0] = c3[0], c1[n-1] = c4[0], c2[0] = c3[m-1], c2[n-1] = c4[m-1].
     * Parameters by point number.
     *
     * @return list<list<array{0: float, 1: float, 2: float}>> rows along v
     */
    public static function coons(array $c1, array $c2, array $c3, array $c4): array
    {
        $n = count($c1);
        $m = count($c3);
        $g = [];
        for ($j = 0; $j < $m; $j++) {
            $v = $j / ($m - 1);
            for ($i = 0; $i < $n; $i++) {
                $u = $i / ($n - 1);
                $p = [];
                for ($k = 0; $k < 3; $k++) {
                    $p[] = (1 - $v) * $c1[$i][$k] + $v * $c2[$i][$k] + (1 - $u) * $c3[$j][$k] + $u * $c4[$j][$k]
                        - ((1 - $u) * (1 - $v) * $c1[0][$k] + $u * (1 - $v) * $c1[$n - 1][$k] + (1 - $u) * $v * $c2[0][$k] + $u * $v * $c2[$n - 1][$k]);
                }
                $g[$j][$i] = $p;
            }
        }

        return $g;
    }

    /**
     * Height of a plane through the reference line (xb, yb) → (xe, ye) at height h, turned by angle
     * (counter-clockwise) about the oriented line: points left of the line rise for angle > 0
     * (selfGDL SPRISM_ / SPRISM_{2}: top and bottom face alike).
     *
     * @return callable(float, float): float
     */
    public static function slopedPlane(float $xb, float $yb, float $xe, float $ye, float $h, float $angle): callable
    {
        $dx = $xe - $xb;
        $dy = $ye - $yb;
        $len = sqrt($dx * $dx + $dy * $dy);
        if ($len < 1e-12) {
            return fn (float $x, float $y): float => $h;
        }
        $tan = tan(deg2rad($angle));

        return fn (float $x, float $y): float => $h + (($x - $xb) * -$dy + ($y - $yb) * $dx) / $len * $tan;
    }

    /**
     * REVOLVE{2}…{5}: closed profile contours (outline and holes, x/y with y ≥ 0) turned about the x axis
     * from `start` by `angle` degrees (selfGDL REVOLVE{2}: start 0 = profile in the x-y plane, the body
     * rising towards +z). Side faces at the start / end angle (mask 4 / 8) when the turn is not full.
     * Roles per triangle: [contour, edge] for the turned surface, 'S' start face, 'E' end face.
     *
     * @return list<list<array{0: float, 1: float, 2: float}>>
     */
    public static function revolved(array $contours, float $start, float $angle, int $resol, bool $startFace, bool $endFace, ?array &$roles = null): array
    {
        $roles = [];
        $full = abs($angle) >= 360 - 1e-9;
        $steps = max(3, (int) ceil(max(6, $resol) * min(360.0, abs($angle)) / 360));
        $at = fn (array $p, float $deg): array => [(float) $p[0], (float) $p[1] * cos(deg2rad($deg)), (float) $p[1] * sin(deg2rad($deg))];
        $tris = [];
        foreach ($contours as $ci => $c) {
            $n = count($c);
            // outline counter-clockwise, holes clockwise: a contour the other way round gets its triangles flipped
            $flip = (self::area($c) > 0) !== ($ci === 0);
            for ($k = 0; $k < $steps; $k++) {
                $a0 = $start + $angle * $k / $steps;
                $a1 = $start + $angle * ($k + 1) / $steps;
                for ($i = 0; $i < $n; $i++) {
                    $p = $c[$i];
                    $q = $c[($i + 1) % $n];
                    [$p0, $q0, $p1, $q1] = [$at($p, $a0), $at($q, $a0), $at($p, $a1), $at($q, $a1)];
                    $tris[] = $flip ? [$p0, $q1, $q0] : [$p0, $q0, $q1];
                    $tris[] = $flip ? [$p0, $p1, $q1] : [$p0, $q1, $p1];
                    array_push($roles, [$ci, $i], [$ci, $i]);
                }
            }
        }
        if (!$full) {
            $flat = Triangulate::polygon2d($contours[0], array_slice($contours, 1));
            foreach ($flat as $t) {
                if ($startFace) {
                    $tris[] = array_map(fn ($q) => $at($q, $start), [$t[0], $t[2], $t[1]]);
                    $roles[] = 'S';
                }
                if ($endFace) {
                    $tris[] = array_map(fn ($q) => $at($q, $start + $angle), $t);
                    $roles[] = 'E';
                }
            }
        }

        return $tris;
    }

    /**
     * SPRISM_: top plane through the reference line (xb, yb) → (xe, ye) at height h, rotated by
     * angle (CCW) about the oriented line — points left of the line rise for angle > 0.
     */
    public static function slopedPrism(array $contours, float $xb, float $yb, float $xe, float $ye, float $h, float $angle): array
    {
        $dx = $xe - $xb;
        $dy = $ye - $yb;
        $len = sqrt($dx * $dx + $dy * $dy);
        if ($len < 1e-12) {
            return self::prism($contours, fn () => $h);
        }
        $tan = tan(deg2rad($angle));
        // signed distance to the left of the oriented line
        $top = fn (float $x, float $y): float => $h + (($x - $xb) * -$dy + ($y - $yb) * $dx) / $len * $tan;

        return self::prism($contours, $top);
    }

    /**
     * FPRISM_ / HPRISM_: prism of total height h whose top edges are chamfered (angle > 0:
     * width = hillHeight / tan(angle)) or rounded with a quarter circle of radius hillHeight
     * (angle = 0) — selfGDL FPRISM_.
     */
    public static function filletedPrism(array $contours, float $h, float $angle, float $hill, int $resol): array
    {
        $hill = max(0.0, min($hill, $h));
        $contours = self::oriented($contours);
        // layers: [inward offset, z]
        $layers = [[0.0, 0.0], [0.0, $h - $hill]];
        if ($hill > 1e-9) {
            if ($angle > 1e-9) {
                $layers[] = [$hill / tan(deg2rad($angle)), $h];
            } else {
                $steps = max(2, (int) ceil($resol / 4));
                for ($k = 1; $k <= $steps; $k++) {
                    $phi = M_PI / 2 * $k / $steps;
                    $layers[] = [$hill * (1 - cos($phi)), $h - $hill + $hill * sin($phi)];
                }
            }
        }
        $rings = array_map(fn ($l) => array_map(fn ($c) => self::offset($c, $l[0]), $contours), $layers);
        $tris = [];
        foreach (Triangulate::polygon2d($contours[0], array_slice($contours, 1)) as $t) {
            $tris[] = array_map(fn ($q) => [$q[0], $q[1], 0.0], [$t[0], $t[2], $t[1]]);
        }
        $last = $rings[count($rings) - 1];
        $zTop = $layers[count($layers) - 1][1];
        foreach (Triangulate::polygon2d($last[0], array_slice($last, 1)) as $t) {
            $tris[] = array_map(fn ($q) => [$q[0], $q[1], $zTop], $t);
        }
        for ($l = 0; $l < count($layers) - 1; $l++) {
            [$z1, $z2] = [$layers[$l][1], $layers[$l + 1][1]];
            foreach ($contours as $ci => $c) {
                $a = $rings[$l][$ci];
                $b = $rings[$l + 1][$ci];
                $n = count($c);
                for ($i = 0; $i < $n; $i++) {
                    $j = ($i + 1) % $n;
                    $p1 = [$a[$i][0], $a[$i][1], $z1];
                    $p2 = [$a[$j][0], $a[$j][1], $z1];
                    $q1 = [$b[$i][0], $b[$i][1], $z2];
                    $q2 = [$b[$j][0], $b[$j][1], $z2];
                    $tris[] = [$p1, $p2, $q2];
                    $tris[] = [$p1, $q2, $q1];
                }
            }
        }

        return $tris;
    }

    /**
     * CPRISM_{2}/{3}/{4}: prism of height h whose side faces lean by alpha (0 = vertical). The
     * polygon is the TOP face (z = h); the bottom face lies h·tan(alpha) to the right of each edge
     * in the direction the contour is given — for holes too, so an outline and a hole given the
     * same way lean the same way (selfGDL example "mit Öffnung"). Derived from a pipe object
     * macros _kg_steckende/_kg_muffe, which work in Archicad ("am unteren Ende (lokal z=0) …
     * _r_rohr_aussen" with the thinner radius in the polygon) — not measured. One angle per contour.
     *
     * @param list<float> $alphas degrees per contour
     */
    public static function taperedPrism(array $contours, float $h, array $alphas): array
    {
        $top = [];
        $bottom = [];
        foreach ($contours as $i => $c) {
            $b = self::offset($c, -$h * tan(deg2rad($alphas[$i] ?? $alphas[0] ?? 0.0)));
            // outline counter-clockwise, holes clockwise — both faces turned together
            if ((self::area($c) > 0) !== ($i === 0)) {
                $c = array_reverse($c);
                $b = array_reverse($b);
            }
            $top[] = $c;
            $bottom[] = $b;
        }
        $contours = $bottom;
        $tris = [];
        foreach (Triangulate::polygon2d($contours[0], array_slice($contours, 1)) as $t) {
            $tris[] = array_map(fn ($q) => [$q[0], $q[1], 0.0], [$t[0], $t[2], $t[1]]);
        }
        foreach (Triangulate::polygon2d($top[0], array_slice($top, 1)) as $t) {
            $tris[] = array_map(fn ($q) => [$q[0], $q[1], $h], $t);
        }
        foreach ($contours as $ci => $c) {
            $n = count($c);
            for ($i = 0; $i < $n; $i++) {
                $j = ($i + 1) % $n;
                $p1 = [$c[$i][0], $c[$i][1], 0.0];
                $p2 = [$c[$j][0], $c[$j][1], 0.0];
                $q1 = [$top[$ci][$i][0], $top[$ci][$i][1], $h];
                $q2 = [$top[$ci][$j][0], $top[$ci][$j][1], $h];
                $tris[] = [$p1, $p2, $q2];
                $tris[] = [$p1, $q2, $q1];
            }
        }

        return $tris;
    }

    /**
     * BPRISM_: CPRISM_ bent around an axis parallel to y through (0, 0, -radius) (selfGDL BPRISM_):
     * x becomes the arc length, z the distance from the neutral surface.
     */
    public static function bentPrism(array $contours, float $h, float $radius, int $resol): array
    {
        if (abs($radius) < 1e-9) {
            return self::prism($contours, fn () => $h);
        }
        $step = abs($radius) * 2 * M_PI / max(12, $resol); // arc length per segment
        // subdivide outline edges, so x edges become arcs
        $fine = [];
        foreach ($contours as $c) {
            $n = count($c);
            $out = [];
            for ($i = 0; $i < $n; $i++) {
                $p = $c[$i];
                $q = $c[($i + 1) % $n];
                $k = max(1, (int) ceil(abs($q[0] - $p[0]) / $step));
                for ($s = 0; $s < $k; $s++) {
                    $out[] = [$p[0] + ($q[0] - $p[0]) * $s / $k, $p[1] + ($q[1] - $p[1]) * $s / $k];
                }
            }
            $fine[] = $out;
        }
        $tris = self::prism($fine, fn () => $h);
        // split the large top/bottom triangles along x before bending
        $split = [];
        foreach ($tris as $t) {
            array_push($split, ...self::sliceX($t, $step));
        }
        $bend = function (array $p) use ($radius): array {
            $th = $p[0] / $radius;
            $rho = $radius + $p[2];

            return [$rho * sin($th), $p[1], $rho * cos($th) - $radius];
        };

        return array_map(fn ($t) => array_map($bend, $t), $split);
    }

    /**
     * RULED n, mask, u, v, s …, x, y, z …: polygon (u, v) in the x-y plane joined to a space polygon.
     * mask: 1 base, 2 top, 4 closing side face.
     */
    public static function ruled(array $base, array $top, int $mask): array
    {
        $n = min(count($base), count($top));
        $tris = [];
        for ($i = 0; $i < $n; $i++) {
            $j = $i + 1;
            if ($j === $n) {
                if (($mask & 4) === 0) {
                    break;
                }
                $j = 0;
            }
            $b1 = [$base[$i][0], $base[$i][1], 0.0];
            $b2 = [$base[$j][0], $base[$j][1], 0.0];
            $tris[] = [$b1, $b2, $top[$j]];
            $tris[] = [$b1, $top[$j], $top[$i]];
        }
        if (($mask & 1) !== 0) {
            // polygon2d() always turns counter-clockwise, the sides follow the base as given
            $ccw = self::area($base) > 0;
            foreach (Triangulate::polygon2d($base) as $t) {
                $tris[] = array_map(fn ($q) => [$q[0], $q[1], 0.0], $ccw ? [$t[0], $t[2], $t[1]] : $t);
            }
        }
        if (($mask & 2) !== 0) {
            array_push($tris, ...Triangulate::polygon3d($top));
        }

        return $tris;
    }

    /**
     * SWEEP: the polyline (u, v) starts in the x-y plane at the first path node; at node i it is
     * perpendicular to the segment (i-1 → i), rotated by i·alpha and scaled by scale^i.
     * The path is moved along z to start in the x-y plane (Reference SWEEP).
     *
     * @return list<list<array{0: float, 1: float, 2: float}>> rings (one per path node)
     */
    public static function sweepRings(array $cross, array $path, float $alpha, float $scale): array
    {
        $z0 = $path[0][2];
        $path = array_map(fn ($p) => [$p[0], $p[1], $p[2] - $z0], $path);
        $rings = [];
        foreach ($path as $i => $p) {
            $d = $i === 0 ? [0.0, 0.0, 1.0] : self::norm(self::sub($p, $path[$i - 1]));
            $rot = self::rotationZTo($d);
            $a = deg2rad($alpha * $i);
            $s = $scale ** $i;
            [$c, $sn] = [cos($a), sin($a)];
            $rings[] = array_map(function ($q) use ($rot, $p, $c, $sn, $s) {
                $local = [($q[0] * $c - $q[1] * $sn) * $s, ($q[0] * $sn + $q[1] * $c) * $s, 0.0];

                return self::add($p, self::apply($rot, $local));
            }, $cross);
        }

        return $rings;
    }

    /**
     * TUBEA: the base polygon (u, w) stands unchanged in the vertical bisector plane of the
     * horizontal projections of the joint segments (U horizontal, W = z). First and last path
     * points only give the end directions. An open polygon is extended down to the x-y plane.
     *
     * @return array{rings: list<list<array>>, cross: list<array{0: float, 1: float}>}
     */
    public static function tubeaRings(array $cross, bool $open, array $path): array
    {
        $m = count($path);
        $rings = [];
        $prev = [1.0, 0.0, 0.0];
        $hor = function (array $a, array $b): ?array {
            $v = [$b[0] - $a[0], $b[1] - $a[1], 0.0];
            $l = sqrt($v[0] ** 2 + $v[1] ** 2);

            return $l < 1e-12 ? null : [$v[0] / $l, $v[1] / $l, 0.0];
        };
        $minW = min(array_column($cross, 1));
        $shape = $open ? array_merge($cross, [[$cross[count($cross) - 1][0], $minW - 1], [$cross[0][0], $minW - 1]]) : $cross;
        for ($i = 1; $i <= $m - 2; $i++) {
            $in = $hor($path[$i - 1], $path[$i]);
            $out = $hor($path[$i], $path[$i + 1]);
            $bis = $in && $out ? self::add($in, $out) : ($out ?? $in ?? $prev);
            $bis = self::len($bis) < 1e-9 ? ($out ?? $prev) : self::norm($bis);
            $prev = $bis;
            $u = [$bis[1], -$bis[0], 0.0]; // U = V × W with W = z
            $p = $path[$i];
            $ring = array_map(fn ($q) => [$p[0] + $u[0] * $q[0], $p[1] + $u[1] * $q[0], $p[2] + $q[1]], $cross);
            if ($open) {
                // down to the x-y plane under the last and the first polygon point
                $last = $cross[count($cross) - 1][0];
                $first = $cross[0][0];
                $ring[] = [$p[0] + $u[0] * $last, $p[1] + $u[1] * $last, 0.0];
                $ring[] = [$p[0] + $u[0] * $first, $p[1] + $u[1] * $first, 0.0];
            }
            $rings[] = $ring;
        }

        return ['rings' => $rings, 'cross' => $shape];
    }

    /**
     * ARMC r1, r2, l, h, d, alpha: tube of radius r2 from (0, d, h) along (sin α, 0, cos α),
     * end face at length l, the other end fitted to the invisible cylinder of radius r1 around
     * the z axis (selfGDL ARMC; open surface, the fitted end stays open).
     */
    public static function armc(float $r1, float $r2, float $l, float $h, float $d, float $alpha, int $resol): array
    {
        $a = deg2rad($alpha);
        [$sa, $ca] = [sin($a), cos($a)];
        if (abs($sa) < 1e-9 || $r2 <= 0) {
            return [];
        }
        $seg = max(8, $resol);
        $start = [];
        $end = [];
        for ($k = 0; $k < $seg; $k++) {
            $phi = 2 * M_PI * $k / $seg;
            [$cp, $sp] = [cos($phi), sin($phi)];
            $y = $d + $r2 * $sp;
            $x0 = sqrt(max(0.0, $r1 * $r1 - $y * $y));
            $t = ($x0 - $r2 * $cp * $ca) / $sa; // axis parameter where this surface line meets the cylinder
            $at = fn (float $t) => [$t * $sa + $r2 * $cp * $ca, $y, $h + $t * $ca - $r2 * $cp * $sa];
            $start[] = $at($t);
            $end[] = $at($l);
        }

        return self::tubeFaces($start, $end);
    }

    /**
     * ARME l, r1, r2, h, d: vertical tube of radius r2, axis (0, d), top at z = l, bottom fitted to
     * the half ellipsoid of radius r1 and height h (selfGDL ARME; open surface).
     */
    public static function arme(float $l, float $r1, float $r2, float $h, float $d, int $resol): array
    {
        if ($r2 <= 0 || $r1 <= 0) {
            return [];
        }
        $seg = max(8, $resol);
        $start = [];
        $end = [];
        for ($k = 0; $k < $seg; $k++) {
            $phi = 2 * M_PI * $k / $seg;
            $x = $r2 * cos($phi);
            $y = $d + $r2 * sin($phi);
            $z = $h * sqrt(max(0.0, 1 - ($x * $x + $y * $y) / ($r1 * $r1)));
            $start[] = [$x, $y, $z];
            $end[] = [$x, $y, $l];
        }

        return self::tubeFaces($start, $end);
    }

    /** Mantle between two point rings plus a flat end face on the second ring. */
    private static function tubeFaces(array $start, array $end): array
    {
        $n = count($start);
        $tris = [];
        for ($k = 0; $k < $n; $k++) {
            $j = ($k + 1) % $n;
            $tris[] = [$start[$k], $start[$j], $end[$j]];
            $tris[] = [$start[$k], $end[$j], $end[$k]];
        }
        for ($k = 1; $k < $n - 1; $k++) {
            $tris[] = [$end[0], $end[$k], $end[$k + 1]];
        }

        return $tris;
    }

    // ------------------------------------------------------------------ helpers

    /** Outline counter-clockwise, holes clockwise (so the inside is left of every edge). */
    private static function oriented(array $contours): array
    {
        foreach ($contours as $i => $c) {
            $ccw = self::area($c) > 0;
            if ($ccw !== ($i === 0)) {
                $contours[$i] = array_reverse($c);
            }
        }

        return $contours;
    }

    /** Mitred offset of a closed contour by $d to the left of its edges. */
    private static function offset(array $c, float $d): array
    {
        if (abs($d) < 1e-12) {
            return $c;
        }
        $n = count($c);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $p0 = $c[($i + $n - 1) % $n];
            $p1 = $c[$i];
            $p2 = $c[($i + 1) % $n];
            $n1 = self::leftNormal($p0, $p1);
            $n2 = self::leftNormal($p1, $p2);
            $k = 1 + $n1[0] * $n2[0] + $n1[1] * $n2[1];
            $k = $k < 0.1 ? 0.1 : $k; // very sharp corners: limit the mitre
            $out[] = [$p1[0] + $d * ($n1[0] + $n2[0]) / $k, $p1[1] + $d * ($n1[1] + $n2[1]) / $k];
        }

        return $out;
    }

    private static function leftNormal(array $a, array $b): array
    {
        $dx = $b[0] - $a[0];
        $dy = $b[1] - $a[1];
        $l = sqrt($dx * $dx + $dy * $dy);

        return $l < 1e-12 ? [0.0, 0.0] : [-$dy / $l, $dx / $l];
    }

    private static function area(array $p): float
    {
        $a = 0.0;
        $n = count($p);
        for ($i = 0; $i < $n; $i++) {
            $a += $p[$i][0] * $p[($i + 1) % $n][1] - $p[($i + 1) % $n][0] * $p[$i][1];
        }

        return $a / 2;
    }

    /** Cut a triangle into strips of width $step along x (convex pieces, fanned). */
    private static function sliceX(array $t, float $step): array
    {
        $xs = array_column($t, 0);
        $lo = (int) floor(min($xs) / $step);
        $hi = (int) ceil(max($xs) / $step);
        if ($hi - $lo <= 1) {
            return [$t];
        }
        $out = [];
        for ($k = $lo; $k < $hi; $k++) {
            $poly = self::clipX(self::clipX($t, $k * $step, true), ($k + 1) * $step, false);
            for ($i = 1; $i < count($poly) - 1; $i++) {
                $out[] = [$poly[0], $poly[$i], $poly[$i + 1]];
            }
        }

        return $out;
    }

    /** Sutherland–Hodgman against x ≥ $x0 ($keepAbove) or x ≤ $x0. */
    private static function clipX(array $poly, float $x0, bool $keepAbove): array
    {
        $in = fn (array $p) => $keepAbove ? $p[0] >= $x0 : $p[0] <= $x0;
        $out = [];
        $n = count($poly);
        for ($i = 0; $i < $n; $i++) {
            $a = $poly[$i];
            $b = $poly[($i + 1) % $n];
            if ($in($a)) {
                $out[] = $a;
            }
            if ($in($a) !== $in($b) && abs($b[0] - $a[0]) > 1e-15) {
                $f = ($x0 - $a[0]) / ($b[0] - $a[0]);
                $out[] = [$x0, $a[1] + ($b[1] - $a[1]) * $f, $a[2] + ($b[2] - $a[2]) * $f];
            }
        }

        return $out;
    }

    /** Rotation matrix (rows) turning +z into the unit vector $d by the shortest way. */
    private static function rotationZTo(array $d): array
    {
        $c = $d[2];
        if ($c > 1 - 1e-12) {
            return [[1, 0, 0], [0, 1, 0], [0, 0, 1]];
        }
        if ($c < -1 + 1e-12) {
            return [[1, 0, 0], [0, -1, 0], [0, 0, -1]];
        }
        // axis k = z × d (normalised), Rodrigues
        $k = self::norm([-$d[1], $d[0], 0.0]);
        $s = sqrt(1 - $c * $c);
        $v = 1 - $c;
        [$x, $y, $z] = $k;

        return [
            [$c + $x * $x * $v, $x * $y * $v - $z * $s, $x * $z * $v + $y * $s],
            [$y * $x * $v + $z * $s, $c + $y * $y * $v, $y * $z * $v - $x * $s],
            [$z * $x * $v - $y * $s, $z * $y * $v + $x * $s, $c + $z * $z * $v],
        ];
    }

    private static function apply(array $r, array $p): array
    {
        return [
            $r[0][0] * $p[0] + $r[0][1] * $p[1] + $r[0][2] * $p[2],
            $r[1][0] * $p[0] + $r[1][1] * $p[1] + $r[1][2] * $p[2],
            $r[2][0] * $p[0] + $r[2][1] * $p[1] + $r[2][2] * $p[2],
        ];
    }

    private static function add(array $a, array $b): array
    {
        return [$a[0] + $b[0], $a[1] + $b[1], $a[2] + $b[2]];
    }

    private static function sub(array $a, array $b): array
    {
        return [$a[0] - $b[0], $a[1] - $b[1], $a[2] - $b[2]];
    }

    private static function len(array $a): float
    {
        return sqrt($a[0] ** 2 + $a[1] ** 2 + $a[2] ** 2);
    }

    private static function norm(array $a): array
    {
        $l = self::len($a);

        return $l > 0 ? [$a[0] / $l, $a[1] / $l, $a[2] / $l] : $a;
    }
}
