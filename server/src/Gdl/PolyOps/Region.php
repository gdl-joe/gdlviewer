<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\PolyOps;

/**
 * Boolean operations on polygons with holes and arc edges (PolyOperations add-on).
 *
 * All edges of the operands (arcs as short chords) are split at every crossing and overlap; each piece
 * is a boundary of the result where the result region differs on its two sides (even-odd test per
 * operand). The boundary pieces are linked into loops with the region on the left — outer contours
 * counter-clockwise, holes clockwise, touching corners give separate loops — and pieces of the same
 * source edge are joined again (arcs get their partial view angle back).
 *
 * Polygon: ['contours' => list<list<array{0: float x, 1: float y, 2: float angle, 3: float edge info}>>,
 * 'default' => edge info of new edges], one vertex per edge (no closing vertex), edge i = vertex i → i+1.
 * Measured in Archicad 27 (Lauf 10): inherited edge infos, separate polygons for disjoint parts, holes
 * of a polygon after its outer contour; the start vertex of a loop is not reproduced in every case.
 */
final class Region
{
    /**
     * @param list<array> $operands polygons
     * @param callable(list<bool>): bool $inside result region from the inside flags of the operands
     * @return list<array> polygons
     */
    public static function boolean(array $operands, callable $inside): array
    {
        $segs = [];
        $rings = []; // per operand: chord rings for the inside test
        $box = [INF, INF, -INF, -INF];
        foreach ($operands as $k => $poly) {
            $rings[$k] = [];
            foreach ($poly['contours'] as $c => $contour) {
                $n = count($contour);
                if ($n < 2) {
                    continue;
                }
                $ring = [];
                for ($i = 0; $i < $n; $i++) {
                    $v = $contour[$i];
                    $w = $contour[($i + 1) % $n];
                    $p = [(float) $v[0], (float) $v[1]];
                    $q = [(float) $w[0], (float) $w[1]];
                    $a = (float) $v[2];
                    $arc = null;
                    $pts = [$p, $q];
                    if (abs($a) > 1e-9 && hypot($q[0] - $p[0], $q[1] - $p[1]) > 0) {
                        [$cx, $cy, $r] = Arc::circle($p, $q, $a);
                        $arc = [$cx, $cy, $r, $a];
                        $pts = Arc::points($p, $q, $a);
                    }
                    for ($j = 0; $j + 1 < count($pts); $j++) {
                        $segs[] = ['p' => $pts[$j], 'q' => $pts[$j + 1], 'k' => $k, 'c' => $c, 'i' => $i, 'n' => $n,
                            'info' => (float) $v[3], 'arc' => $arc, 'P' => $p, 'Q' => $q];
                        $ring[] = $pts[$j];
                    }
                    $box = [min($box[0], $p[0]), min($box[1], $p[1]), max($box[2], $p[0]), max($box[3], $p[1])];
                }
                $rings[$k][] = $ring;
            }
        }
        if ($segs === []) {
            return [];
        }
        $scale = max(1.0, $box[2] - $box[0], $box[3] - $box[1]);
        $eps = 1e-9 * $scale;

        // ---- split every segment at all crossings, touches and overlaps
        $ts = array_fill(0, count($segs), [0.0, 1.0]);
        $grid = self::segmentGrid($segs, $scale);
        foreach ($grid as $cell) {
            $m = count($cell);
            for ($x = 0; $x < $m; $x++) {
                for ($y = $x + 1; $y < $m; $y++) {
                    $i = $cell[$x];
                    $j = $cell[$y];
                    self::intersect($segs[$i], $segs[$j], $eps, $ts[$i], $ts[$j]);
                }
            }
        }

        // ---- pieces between split points, merged into unique undirected edges
        $pool = new VertexPool($eps * 4);
        $edges = [];
        foreach ($segs as $s => $seg) {
            $t = array_values(array_unique(array_map(fn ($v) => round($v, 12), $ts[$s])));
            sort($t);
            $dx = $seg['q'][0] - $seg['p'][0];
            $dy = $seg['q'][1] - $seg['p'][1];
            $prev = null;
            foreach ($t as $tv) {
                $id = $tv <= 0.0 ? $pool->id($seg['p']) : ($tv >= 1.0 ? $pool->id($seg['q']) : $pool->id([$seg['p'][0] + $dx * $tv, $seg['p'][1] + $dy * $tv]));
                if ($prev !== null && $prev !== $id) {
                    $key = $prev < $id ? "$prev:$id" : "$id:$prev";
                    $edges[$key] ??= ['a' => min($prev, $id), 'b' => max($prev, $id), 'from' => []];
                    $edges[$key]['from'][] = [$s, $prev < $id];
                }
                $prev = $id;
            }
        }

        // ---- boundary pieces of the result, directed with the region on the left
        $directed = [];
        foreach ($edges as $e) {
            $pa = $pool->point($e['a']);
            $pb = $pool->point($e['b']);
            $dx = $pb[0] - $pa[0];
            $dy = $pb[1] - $pa[1];
            $len = hypot($dx, $dy);
            if ($len <= $eps) {
                continue;
            }
            $d = min(0.25 * $len, 1000 * $eps);
            $mx = ($pa[0] + $pb[0]) / 2;
            $my = ($pa[1] + $pb[1]) / 2;
            $nx = -$dy / $len * $d;
            $ny = $dx / $len * $d;
            $left = $inside(array_map(fn ($r) => self::evenOdd($r, $mx + $nx, $my + $ny), $rings));
            $right = $inside(array_map(fn ($r) => self::evenOdd($r, $mx - $nx, $my - $ny), $rings));
            if ($left === $right) {
                continue;
            }
            // the first operand's edge carries the edge info where edges overlap
            usort($e['from'], fn ($u, $v) => [$segs[$u[0]]['k'], $u[0]] <=> [$segs[$v[0]]['k'], $v[0]]);
            [$s, $forward] = $e['from'][0];
            $from = $left ? $e['a'] : $e['b'];
            $to = $left ? $e['b'] : $e['a'];
            $directed[] = ['from' => $from, 'to' => $to, 'seg' => $s, 'same' => $forward === $left];
        }

        // ---- loops: at each vertex take the outgoing edge with the smallest clockwise turn from the way back
        $out = [];
        foreach ($directed as $id => $de) {
            $out[$de['from']][] = $id;
        }
        $used = [];
        $loops = [];
        foreach ($directed as $start => $_) {
            if (isset($used[$start])) {
                continue;
            }
            $loop = [];
            $cur = $start;
            $closed = false;
            for ($guard = 0; $guard <= count($directed); $guard++) {
                $used[$cur] = true;
                $loop[] = $cur;
                $w = $directed[$cur]['to'];
                $pw = $pool->point($w);
                $pf = $pool->point($directed[$cur]['from']);
                $back = atan2($pf[1] - $pw[1], $pf[0] - $pw[0]);
                $best = null;
                $bestTurn = INF;
                foreach ($out[$w] ?? [] as $cand) {
                    if (isset($used[$cand]) && $cand !== $start) {
                        continue;
                    }
                    $pt = $pool->point($directed[$cand]['to']);
                    $turn = $back - atan2($pt[1] - $pw[1], $pt[0] - $pw[0]);
                    while ($turn <= 1e-12) {
                        $turn += 2 * M_PI;
                    }
                    while ($turn > 2 * M_PI + 1e-12) {
                        $turn -= 2 * M_PI;
                    }
                    if ($turn < $bestTurn) {
                        $bestTurn = $turn;
                        $best = $cand;
                    }
                }
                if ($best === null) {
                    break;
                }
                if ($best === $start) {
                    $closed = true;
                    break;
                }
                $cur = $best;
            }
            if ($closed && count($loop) >= 2) {
                $loops[] = $loop;
            }
        }

        // ---- loops → contours with joined source edges
        $outers = [];
        $holes = [];
        foreach ($loops as $loop) {
            $pts = array_map(fn ($id) => $pool->point($directed[$id]['from']), $loop);
            $area = self::area($pts);
            if (abs($area) <= $eps * $scale) {
                continue;
            }
            $contour = self::contour($loop, $directed, $segs, $pool, $scale);
            if (count($contour['v']) < 2) {
                continue;
            }
            $contour['area'] = $area;
            $contour['ring'] = $pts;
            if ($area > 0) {
                $outers[] = $contour;
            } else {
                $holes[] = $contour;
            }
        }
        usort($outers, fn ($u, $v) => $u['key'] <=> $v['key']);
        usort($holes, fn ($u, $v) => $u['key'] <=> $v['key']);

        // ---- every hole into the smallest outer contour around it
        $polys = array_map(fn ($o) => ['outer' => $o, 'holes' => []], $outers);
        foreach ($holes as $h) {
            [$x0, $y0] = $h['ring'][0];
            [$x1, $y1] = $h['ring'][1];
            $len = hypot($x1 - $x0, $y1 - $y0) ?: 1.0;
            $d = min(0.25 * $len, 1000 * $eps);
            $px = ($x0 + $x1) / 2 - ($y1 - $y0) / $len * $d;
            $py = ($y0 + $y1) / 2 + ($x1 - $x0) / $len * $d;
            $bestP = null;
            foreach ($polys as $pi => $p) {
                if (self::evenOdd([$p['outer']['ring']], $px, $py) && ($bestP === null || $p['outer']['area'] < $polys[$bestP]['outer']['area'])) {
                    $bestP = $pi;
                }
            }
            if ($bestP !== null) {
                $polys[$bestP]['holes'][] = $h;
            }
        }

        $default = (float) ($operands[0]['default'] ?? 0.0);
        return array_map(fn ($p) => ['contours' => array_merge([$p['outer']['v']], array_map(fn ($h) => $h['v'], $p['holes'])), 'default' => $default], $polys);
    }

    /**
     * One loop as output contour: pieces of the same source edge joined, vertices between an arc and another
     * edge put exactly on both carriers, start at the first original vertex of the first operand.
     *
     * @return array{v: list<array>, key: array}
     */
    private static function contour(array $loop, array $directed, array $segs, VertexPool $pool, float $scale): array
    {
        $src = fn (int $id): string => (function () use ($id, $directed, $segs): string {
            $s = $segs[$directed[$id]['seg']];
            return $s['k'] . ':' . $s['c'] . ':' . $s['i'] . ':' . ($directed[$id]['same'] ? 1 : 0);
        })();
        // rotate so that the loop does not start in the middle of a source edge
        $m = count($loop);
        $shift = 0;
        for ($i = 0; $i < $m; $i++) {
            if ($src($loop[$i]) !== $src($loop[($i - 1 + $m) % $m])) {
                $shift = $i;
                break;
            }
        }
        $loop = array_merge(array_slice($loop, $shift), array_slice($loop, 0, $shift));

        // runs of the same source edge
        $runs = [];
        foreach ($loop as $id) {
            $key = $src($id);
            if ($runs !== [] && $runs[count($runs) - 1]['src'] === $key) {
                $runs[count($runs) - 1]['to'] = $directed[$id]['to'];
                continue;
            }
            $runs[] = ['src' => $key, 'from' => $directed[$id]['from'], 'to' => $directed[$id]['to'], 'seg' => $segs[$directed[$id]['seg']], 'same' => $directed[$id]['same']];
        }
        $n = count($runs);
        if ($n > 1 && $runs[0]['src'] === $runs[$n - 1]['src']) {
            $runs[0]['from'] = $runs[$n - 1]['from'];
            array_pop($runs);
            $n--;
        }

        // vertices: exact intersection of the carriers where an arc meets another edge
        $pts = [];
        for ($i = 0; $i < $n; $i++) {
            $prev = $runs[($i - 1 + $n) % $n]['seg'];
            $next = $runs[$i]['seg'];
            $p = $pool->point($runs[$i]['from']);
            if ($n > 1 && ($prev['arc'] !== null || $next['arc'] !== null)) {
                $p = Carrier::meet(Carrier::of($prev), Carrier::of($next), $p, 1e-3 * $scale) ?? $p;
            }
            $pts[] = $p;
        }

        $v = [];
        $keys = [];
        for ($i = 0; $i < $n; $i++) {
            $seg = $runs[$i]['seg'];
            $p = $pts[$i];
            $q = $pts[($i + 1) % $n];
            $a = 0.0;
            if ($seg['arc'] !== null) {
                $a = Arc::sweep([$seg['arc'][0], $seg['arc'][1]], $p, $q, $runs[$i]['same'] ? $seg['arc'][3] : -$seg['arc'][3]);
            }
            $v[] = [$p[0], $p[1], $a, $seg['info']];
            // original vertex of an operand at the start of this edge?
            $orig = $runs[$i]['same'] ? $seg['P'] : $seg['Q'];
            $origIndex = $runs[$i]['same'] ? $seg['i'] : ($seg['i'] + 1) % $seg['n'];
            $keys[] = hypot($orig[0] - $p[0], $orig[1] - $p[1]) <= 1e-7 * $scale ? [$seg['k'], $seg['c'], $origIndex] : [PHP_INT_MAX, 0, 0];
        }
        $start = 0;
        foreach ($keys as $i => $k) {
            if ($k < $keys[$start]) {
                $start = $i;
            }
        }
        $v = array_merge(array_slice($v, $start), array_slice($v, 0, $start));
        $min = [PHP_INT_MAX, 0, 0];
        foreach ($runs as $r) {
            $min = min($min, [$r['seg']['k'], $r['seg']['c'], $r['seg']['i']]);
        }

        return ['v' => $v, 'key' => [$keys[$start], $min]];
    }

    /** Parameters where two segments cross, touch or overlap (added to $ti / $tj). */
    private static function intersect(array $s1, array $s2, float $eps, array &$ti, array &$tj): void
    {
        $rx = $s1['q'][0] - $s1['p'][0];
        $ry = $s1['q'][1] - $s1['p'][1];
        $sx = $s2['q'][0] - $s2['p'][0];
        $sy = $s2['q'][1] - $s2['p'][1];
        $lr = hypot($rx, $ry);
        $ls = hypot($sx, $sy);
        if ($lr <= 0 || $ls <= 0) {
            return;
        }
        $qx = $s2['p'][0] - $s1['p'][0];
        $qy = $s2['p'][1] - $s1['p'][1];
        $den = $rx * $sy - $ry * $sx;
        $et = $eps / $lr;
        $eu = $eps / $ls;
        if (abs($den) > 1e-12 * $lr * $ls) {
            $t = ($qx * $sy - $qy * $sx) / $den;
            $u = ($qx * $ry - $qy * $rx) / $den;
            if ($t >= -$et && $t <= 1 + $et && $u >= -$eu && $u <= 1 + $eu) {
                $ti[] = min(1.0, max(0.0, $t));
                $tj[] = min(1.0, max(0.0, $u));
            }
            // an end point of one segment close to the other one (nearly parallel touch)
            foreach ([$s2['p'], $s2['q']] as $pt) {
                $t = self::onSegment($pt, $s1, $eps);
                if ($t !== null) {
                    $ti[] = $t;
                }
            }
            foreach ([$s1['p'], $s1['q']] as $pt) {
                $u = self::onSegment($pt, $s2, $eps);
                if ($u !== null) {
                    $tj[] = $u;
                }
            }
            return;
        }
        // parallel: only collinear overlaps count
        if (abs($qx * $ry - $qy * $rx) / $lr > $eps) {
            return;
        }
        foreach ([$s2['p'], $s2['q']] as $pt) {
            $t = (($pt[0] - $s1['p'][0]) * $rx + ($pt[1] - $s1['p'][1]) * $ry) / ($lr * $lr);
            if ($t > -$et && $t < 1 + $et) {
                $ti[] = min(1.0, max(0.0, $t));
            }
        }
        foreach ([$s1['p'], $s1['q']] as $pt) {
            $u = (($pt[0] - $s2['p'][0]) * $sx + ($pt[1] - $s2['p'][1]) * $sy) / ($ls * $ls);
            if ($u > -$eu && $u < 1 + $eu) {
                $tj[] = min(1.0, max(0.0, $u));
            }
        }
    }

    /** Parameter of a point on a segment (within eps of it), or null. */
    private static function onSegment(array $pt, array $s, float $eps): ?float
    {
        $dx = $s['q'][0] - $s['p'][0];
        $dy = $s['q'][1] - $s['p'][1];
        $l2 = $dx * $dx + $dy * $dy;
        $t = (($pt[0] - $s['p'][0]) * $dx + ($pt[1] - $s['p'][1]) * $dy) / $l2;
        if ($t < 0 || $t > 1) {
            return null;
        }
        $px = $s['p'][0] + $dx * $t - $pt[0];
        $py = $s['p'][1] + $dy * $t - $pt[1];

        return $px * $px + $py * $py <= $eps * $eps ? $t : null;
    }

    /**
     * Segments sorted into grid cells by their bounding box, so that only neighbours are compared.
     *
     * @return list<list<int>> segment indices per cell (a pair may meet in several cells — harmless)
     */
    private static function segmentGrid(array $segs, float $scale): array
    {
        $n = count($segs);
        $size = $scale / max(1, (int) ceil(sqrt($n / 4)));
        $cells = [];
        $pad = 1e-6 * $scale;
        foreach ($segs as $i => $s) {
            $x0 = (int) floor((min($s['p'][0], $s['q'][0]) - $pad) / $size);
            $x1 = (int) floor((max($s['p'][0], $s['q'][0]) + $pad) / $size);
            $y0 = (int) floor((min($s['p'][1], $s['q'][1]) - $pad) / $size);
            $y1 = (int) floor((max($s['p'][1], $s['q'][1]) + $pad) / $size);
            for ($x = $x0; $x <= $x1; $x++) {
                for ($y = $y0; $y <= $y1; $y++) {
                    $cells["$x:$y"][] = $i;
                }
            }
        }
        // a pair in several cells would add the same split points again — the parameters are made unique later
        return array_values($cells);
    }

    /** Point inside a set of rings (even-odd rule). */
    public static function evenOdd(array $rings, float $x, float $y): bool
    {
        $in = false;
        foreach ($rings as $ring) {
            $n = count($ring);
            for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
                [$xi, $yi] = $ring[$i];
                [$xj, $yj] = $ring[$j];
                if (($yi > $y) !== ($yj > $y) && $x < ($xj - $xi) * ($y - $yi) / ($yj - $yi) + $xi) {
                    $in = !$in;
                }
            }
        }

        return $in;
    }

    /** Signed area of a ring (positive = counter-clockwise). */
    public static function area(array $pts): float
    {
        $a = 0.0;
        $n = count($pts);
        for ($i = 0; $i < $n; $i++) {
            $p = $pts[$i];
            $q = $pts[($i + 1) % $n];
            $a += $p[0] * $q[1] - $q[0] * $p[1];
        }

        return $a / 2;
    }
}
