<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\Geometry;

/**
 * Decodes GDL polylines with status codes into plain contours.
 *
 * status = visibility (< 100) + course code (selfGDL "Statuswerte / Verlauf"):
 *   0 absolute · 100 relative · 200 length/angle · 300 length along tangent · 600 new start
 *   700 close · 800 tangent direction · 900 set centre · 1000 tangential arc to point
 *   2000 tangential arc radius/angle · 3000 arc around centre to ray · 4000 arc around centre by angle
 *   (radius, 360, 4000 = full circle) · -1 end of contour (repeats its start point)
 */
final class Polyline
{
    /**
     * @param list<array{0: float, 1: float, 2?: float}> $points x, y, status
     * @param list<list<int>>|null $segSources per contour and point: the source point whose properties (e.g. a
     *        side material) apply to the segment ENDING at that point — "dem Eckpunkt nachfolgender Teilabschnitt"
     *        (selfGDL SPRISM_{2}); arcs belong to the point before them; [0] = closing segment
     * @param list<list<list<int>>>|null $pointSources per contour and point: the source points that END at this
     *        point (a node, the end of an arc …; empty for points inside an arc) — TUBE side edges per node status
     * @param bool $open open polylines (shell profiles): two points suffice, a last point on the first one stays
     * @return list<list<array{0: float, 1: float}>> contours (first = outline, rest = holes)
     */
    public static function decode(array $points, int $resol = 36, ?array &$segSources = null, ?array &$pointSources = null, bool $open = false): array
    {
        $resol = max(6, $resol);
        $contours = [];
        $segSources = [];
        $cur = [];
        $tags = [];
        $lastSrc = null; // source of the last point that produced output in this contour
        $center = [0.0, 0.0];
        $dir = null;
        $pointSources = [];
        $ends = [];        // point index → source points ending there (current contour)
        $pending = null;   // source point processed last: its end is the last point of $cur …
        $pendingAt = 0;    // … if it added points (900, 800 … only set values)
        $mark = function () use (&$cur, &$ends, &$pending, &$pendingAt): void {
            if ($pending !== null && count($cur) > $pendingAt) {
                $ends[count($cur) - 1][] = $pending;
            }
            $pending = null;
        };

        $flush = function () use (&$cur, &$tags, &$contours, &$segSources, &$dir, &$lastSrc, &$ends, &$pointSources, &$pendingAt, $open): void {
            if (!$open && count($cur) > 1 && self::dist($cur[0], $cur[count($cur) - 1]) < 1e-9) {
                // the last point repeats the first: what ends there ends at the first point
                $last = count($cur) - 1;
                $ends[0] = array_merge($ends[0] ?? [], $ends[$last] ?? []);
                unset($ends[$last]);
                array_pop($cur);
                array_pop($tags);
            }
            if (count($cur) >= ($open ? 2 : 3)) {
                $contours[] = $cur;
                $tags[0] = $lastSrc ?? 0; // closing segment: from the last point back to the first
                $segSources[] = $tags;
                $pointSources[] = array_map(fn ($k) => $ends[$k] ?? [], range(0, count($cur) - 1));
            }
            $ends = [];
            $pendingAt = 0;
            $cur = [];
            $tags = [];
            $dir = null;
            $lastSrc = null;
        };

        foreach ($points as $src => $p) {
            $this_ = $src;
            $tagNew = function () use (&$cur, &$tags, &$lastSrc, $this_): void {
                // points added for this source point: their segments start at the previous source point
                if (count($cur) > count($tags)) {
                    for ($k = count($tags); $k < count($cur); $k++) {
                        $tags[$k] = $lastSrc ?? $this_;
                    }
                    $lastSrc = $this_;
                }
            };
            [$x, $y] = [(float) $p[0], (float) $p[1]];
            $status = (int) round($p[2] ?? 0.0);
            $mark();
            if ($status === -1) {
                $flush();
                continue;
            }
            $pending = $src;
            $pendingAt = count($cur);
            $course = 0;
            if ($status >= 1000) {
                $course = intdiv($status, 1000) * 1000;
            } elseif ($status >= 100) {
                $course = intdiv($status, 100) * 100;
            }
            $prev = $cur === [] ? null : $cur[count($cur) - 1];

            switch ($course) {
                case 0:
                    $cur[] = [$x, $y];
                    break;
                case 100:
                    $cur[] = $prev === null ? [$x, $y] : [$prev[0] + $x, $prev[1] + $y];
                    break;
                case 200:
                    $a = deg2rad($y);
                    $base = $prev ?? [0.0, 0.0];
                    $cur[] = [$base[0] + $x * cos($a), $base[1] + $x * sin($a)];
                    break;
                case 300:
                    $base = $prev ?? [0.0, 0.0];
                    $d = $dir ?? [1.0, 0.0];
                    $cur[] = [$base[0] + $x * $d[0], $base[1] + $x * $d[1]];
                    break;
                case 600:
                    $flush();
                    $cur[] = [$x, $y];
                    break;
                case 700:
                    $flush();
                    break;
                case 800:
                    $len = hypot($x, $y);
                    $dir = $len > 0 ? [$x / $len, $y / $len] : $dir;
                    $tagNew();
                    continue 2;
                case 900:
                    $center = [$x, $y];
                    $tagNew();
                    continue 2;
                case 1000:
                    if ($prev !== null) {
                        self::tangentArcToPoint($cur, $prev, $dir, [$x, $y], $resol, $dir);
                    } else {
                        $cur[] = [$x, $y];
                    }
                    $tagNew();
                    continue 2;
                case 2000:
                    if ($prev !== null) {
                        self::tangentArcRadiusAngle($cur, $prev, $dir, $x, $y, $resol, $dir);
                    }
                    $tagNew();
                    continue 2;
                case 3000:
                    if ($prev !== null) {
                        $r = self::dist($prev, $center);
                        $a0 = atan2($prev[1] - $center[1], $prev[0] - $center[0]);
                        $a1 = atan2($y - $center[1], $x - $center[0]);
                        // the shorter arc (Archicad 27, Lauf 5: ray (0, 1) from (1, 0) → quarter counter-clockwise,
                        // ray (0, -1) → quarter clockwise); exactly 180° counter-clockwise — not measured
                        $sweep = fmod($a1 - $a0 + 4 * M_PI, 2 * M_PI);
                        if ($sweep > M_PI + 1e-9) {
                            $sweep -= 2 * M_PI;
                        }
                        self::arc($cur, $center, $r, $a0, $sweep, $resol, $dir);
                    }
                    $tagNew();
                    continue 2;
                case 4000:
                    if (abs(abs($y) - 360.0) < 1e-6 && abs($x) > 0) {
                        // full circle around the centre: a contour of its own
                        $flush();
                        $n = max(8, $resol);
                        for ($k = 0; $k < $n; $k++) {
                            $a = 2 * M_PI * $k / $n;
                            $cur[] = [$center[0] + abs($x) * cos($a), $center[1] + abs($x) * sin($a)];
                        }
                        $tagNew(); // a contour of its own: all its segments belong to this point
                        $flush();
                    } elseif ($prev !== null) {
                        $r = self::dist($prev, $center);
                        $a0 = atan2($prev[1] - $center[1], $prev[0] - $center[0]);
                        self::arc($cur, $center, $r, $a0, deg2rad($y), $resol, $dir);
                    }
                    $tagNew();
                    continue 2;
                default:
                    $cur[] = [$x, $y];
            }
            // straight segment: remember its direction for 300/1000/2000
            $n = count($cur);
            if ($n >= 2) {
                $d = [$cur[$n - 1][0] - $cur[$n - 2][0], $cur[$n - 1][1] - $cur[$n - 2][1]];
                $len = hypot($d[0], $d[1]);
                if ($len > 0) {
                    $dir = [$d[0] / $len, $d[1] / $len];
                }
            }
            $tagNew();
        }
        $mark();
        $flush();

        return $contours;
    }

    /** Append an arc (excluding its start point); updates the tangent direction at its end. */
    private static function arc(array &$cur, array $c, float $r, float $a0, float $sweep, int $resol, ?array &$dir): void
    {
        $n = max(2, (int) ceil($resol * abs($sweep) / (2 * M_PI)));
        for ($k = 1; $k <= $n; $k++) {
            $a = $a0 + $sweep * $k / $n;
            $cur[] = [$c[0] + $r * cos($a), $c[1] + $r * sin($a)];
        }
        $aEnd = $a0 + $sweep;
        $sign = $sweep >= 0 ? 1.0 : -1.0;
        $dir = [-sin($aEnd) * $sign, cos($aEnd) * $sign];
    }

    private static function tangentArcToPoint(array &$cur, array $p0, ?array $t, array $p1, int $resol, ?array &$dir): void
    {
        $t ??= [1.0, 0.0];
        $d = [$p1[0] - $p0[0], $p1[1] - $p0[1]];
        $n = [-$t[1], $t[0]]; // left normal
        $dn = $d[0] * $n[0] + $d[1] * $n[1];
        if (abs($dn) < 1e-12) {
            $cur[] = $p1; // point lies on the tangent: straight segment
            return;
        }
        $r = ($d[0] ** 2 + $d[1] ** 2) / (2 * $dn); // signed: > 0 centre on the left
        $c = [$p0[0] + $n[0] * $r, $p0[1] + $n[1] * $r];
        $a0 = atan2($p0[1] - $c[1], $p0[0] - $c[0]);
        $a1 = atan2($p1[1] - $c[1], $p1[0] - $c[0]);
        $sweep = $a1 - $a0;
        if ($r > 0) {
            $sweep = fmod($sweep + 4 * M_PI, 2 * M_PI);
        } else {
            $sweep = -fmod(-$sweep + 4 * M_PI, 2 * M_PI);
        }
        self::arc($cur, $c, abs($r), $a0, $sweep, $resol, $dir);
    }

    private static function tangentArcRadiusAngle(array &$cur, array $p0, ?array $t, float $radius, float $angle, int $resol, ?array &$dir): void
    {
        $t ??= [1.0, 0.0];
        $side = $angle >= 0 ? 1.0 : -1.0; // positive angle turns left
        $n = [-$t[1] * $side, $t[0] * $side];
        $r = abs($radius);
        $c = [$p0[0] + $n[0] * $r, $p0[1] + $n[1] * $r];
        $a0 = atan2($p0[1] - $c[1], $p0[0] - $c[0]);
        self::arc($cur, $c, $r, $a0, deg2rad($angle), $resol, $dir);
    }

    private static function dist(array $a, array $b): float
    {
        return hypot($a[0] - $b[0], $a[1] - $b[1]);
    }
}
