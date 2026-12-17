<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\Geometry;

/**
 * Constrained Delaunay triangulation of a polygon with inner points and inner edges (MASS: the outline
 * of the mesh and its ridges). Bowyer–Watson for the points, then each required edge is forced in by
 * flipping the edges that cross it (Sloan 1993); triangles outside the outline are dropped.
 */
final class Cdt
{
    /** @var list<array{0: float, 1: float}> */
    private array $p = [];

    /** @var array<int, array{0: int, 1: int, 2: int}> counter-clockwise */
    private array $tris = [];

    /**
     * @param list<array{0: float, 1: float}> $points
     * @param list<int> $outline point indices of the outline (closed implicitly)
     * @param list<array{0: int, 1: int}> $edges further edges that must appear (ridges)
     * @return list<array{0: int, 1: int, 2: int}> counter-clockwise triangles (point indices)
     */
    public static function triangulate(array $points, array $outline, array $edges = []): array
    {
        if (count($outline) < 3) {
            return [];
        }
        $t = new self();
        $t->p = array_values($points);
        $t->delaunay();
        $n = count($outline);
        for ($k = 0; $k < $n; $k++) {
            $t->force($outline[$k], $outline[($k + 1) % $n]);
        }
        foreach ($edges as [$a, $b]) {
            if ($a !== $b) {
                $t->force($a, $b);
            }
        }
        $poly = array_map(fn (int $i) => $t->p[$i], $outline);
        $out = [];
        foreach ($t->tris as $tri) {
            if (max($tri) >= count($points)) {
                continue; // corner of the super triangle
            }
            $c = [($t->p[$tri[0]][0] + $t->p[$tri[1]][0] + $t->p[$tri[2]][0]) / 3, ($t->p[$tri[0]][1] + $t->p[$tri[1]][1] + $t->p[$tri[2]][1]) / 3];
            if (self::inside($poly, $c)) {
                $out[] = $tri;
            }
        }

        return $out;
    }

    private function delaunay(): void
    {
        $n = count($this->p);
        $xs = array_column($this->p, 0);
        $ys = array_column($this->p, 1);
        [$minX, $maxX, $minY, $maxY] = [min($xs), max($xs), min($ys), max($ys)];
        $d = max($maxX - $minX, $maxY - $minY, 1e-6) * 20;
        $cx = ($minX + $maxX) / 2;
        $cy = ($minY + $maxY) / 2;
        $this->p[] = [$cx - $d, $cy - $d];
        $this->p[] = [$cx + $d, $cy - $d];
        $this->p[] = [$cx, $cy + $d];
        $this->tris = [[$n, $n + 1, $n + 2]];
        for ($i = 0; $i < $n; $i++) {
            $bad = [];
            foreach ($this->tris as $k => $tri) {
                if ($this->inCircle($tri, $this->p[$i])) {
                    $bad[] = $k;
                }
            }
            // border of the hole: edges of bad triangles that only one of them has
            $count = [];
            foreach ($bad as $k) {
                [$a, $b, $c] = $this->tris[$k];
                foreach ([[$a, $b], [$b, $c], [$c, $a]] as [$u, $v]) {
                    $key = min($u, $v) . ',' . max($u, $v);
                    $count[$key] = isset($count[$key]) ? null : [$u, $v];
                }
                unset($this->tris[$k]);
            }
            foreach ($count as $e) {
                if ($e !== null) {
                    $this->tris[] = $this->ccw([$e[0], $e[1], $i]);
                }
            }
        }
    }

    /** Make the edge a–b part of the triangulation (no-op if it already is or cannot be reached). */
    private function force(int $a, int $b): void
    {
        for ($guard = 0; $guard < 4 * count($this->tris) + 16; $guard++) {
            if ($this->hasEdge($a, $b)) {
                return;
            }
            $flipped = false;
            foreach ($this->edges() as [$u, $v]) {
                if ($u === $a || $u === $b || $v === $a || $v === $b || !self::cross($this->p[$a], $this->p[$b], $this->p[$u], $this->p[$v])) {
                    continue;
                }
                if ($this->flip($u, $v)) {
                    $flipped = true;
                    break;
                }
            }
            if (!$flipped) {
                return;
            }
        }
    }

    /** Flip the diagonal u–v of the quadrilateral of its two triangles, if that is convex. */
    private function flip(int $u, int $v): bool
    {
        $pair = [];
        foreach ($this->tris as $k => $t) {
            if (in_array($u, $t, true) && in_array($v, $t, true)) {
                $pair[] = $k;
            }
        }
        if (count($pair) !== 2) {
            return false;
        }
        $c = array_values(array_diff($this->tris[$pair[0]], [$u, $v]))[0];
        $d = array_values(array_diff($this->tris[$pair[1]], [$u, $v]))[0];
        // convex quadrilateral: the new diagonal c–d crosses the old one
        if (!self::cross($this->p[$c], $this->p[$d], $this->p[$u], $this->p[$v])) {
            return false;
        }
        unset($this->tris[$pair[0]], $this->tris[$pair[1]]);
        $this->tris[] = $this->ccw([$c, $d, $u]);
        $this->tris[] = $this->ccw([$c, $d, $v]);

        return true;
    }

    private function hasEdge(int $a, int $b): bool
    {
        foreach ($this->tris as $t) {
            if (in_array($a, $t, true) && in_array($b, $t, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{0: int, 1: int}> */
    private function edges(): array
    {
        $out = [];
        foreach ($this->tris as [$a, $b, $c]) {
            foreach ([[$a, $b], [$b, $c], [$c, $a]] as [$u, $v]) {
                $out[min($u, $v) . ',' . max($u, $v)] = [$u, $v];
            }
        }

        return array_values($out);
    }

    private function ccw(array $t): array
    {
        [$a, $b, $c] = [$this->p[$t[0]], $this->p[$t[1]], $this->p[$t[2]]];

        return ($b[0] - $a[0]) * ($c[1] - $a[1]) - ($b[1] - $a[1]) * ($c[0] - $a[0]) < 0 ? [$t[0], $t[2], $t[1]] : $t;
    }

    private function inCircle(array $t, array $q): bool
    {
        [$a, $b, $c] = [$this->p[$t[0]], $this->p[$t[1]], $this->p[$t[2]]];
        $ax = $a[0] - $q[0];
        $ay = $a[1] - $q[1];
        $bx = $b[0] - $q[0];
        $by = $b[1] - $q[1];
        $cx = $c[0] - $q[0];
        $cy = $c[1] - $q[1];
        $det = ($ax * $ax + $ay * $ay) * ($bx * $cy - $cx * $by) - ($bx * $bx + $by * $by) * ($ax * $cy - $cx * $ay)
            + ($cx * $cx + $cy * $cy) * ($ax * $by - $bx * $ay);

        return $det > 1e-12; // triangles are counter-clockwise
    }

    /** The open segments p1–p2 and p3–p4 cross. */
    private static function cross(array $p1, array $p2, array $p3, array $p4): bool
    {
        $o = fn ($a, $b, $c) => ($b[0] - $a[0]) * ($c[1] - $a[1]) - ($b[1] - $a[1]) * ($c[0] - $a[0]);
        $d1 = $o($p3, $p4, $p1);
        $d2 = $o($p3, $p4, $p2);
        $d3 = $o($p1, $p2, $p3);
        $d4 = $o($p1, $p2, $p4);

        return (($d1 > 1e-12 && $d2 < -1e-12) || ($d1 < -1e-12 && $d2 > 1e-12)) && (($d3 > 1e-12 && $d4 < -1e-12) || ($d3 < -1e-12 && $d4 > 1e-12));
    }

    private static function inside(array $poly, array $q): bool
    {
        $in = false;
        $n = count($poly);
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            [$xi, $yi] = $poly[$i];
            [$xj, $yj] = $poly[$j];
            if (($yi > $q[1]) !== ($yj > $q[1]) && $q[0] < ($xj - $xi) * ($q[1] - $yi) / ($yj - $yi) + $xi) {
                $in = !$in;
            }
        }

        return $in;
    }
}
