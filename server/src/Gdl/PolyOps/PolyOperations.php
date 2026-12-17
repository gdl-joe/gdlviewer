<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\PolyOps;

/**
 * GDL add-on "PolyOperations": INITADDONSCOPE / PREPAREFUNCTION / CALLFUNCTION / CLOSEADDONSCOPE
 * (LibDev Guide "Polygon Operations", selfGDL PREPAREFUNCTION/CALLFUNCTION, measured in Archicad 27 — Lauf 10,
 * reference/expected/archicad_ref_lauf10_poly_2026-10-09.txt):
 * - results without closing vertex, three values per vertex (x, y, view angle of the edge to the next vertex)
 * - GetContourEnds: 0 for the first contour, then the sum of the vertex counts of the contours before plus
 *   one per contour (as if each contour still had its closing vertex)
 * - result names "resPolygon<n>" / "resPolyline<n>", counted per destination container; EmptyContainer starts
 *   again at 1, Dispose does not
 * - CopyPolygon regularizes as well (a clockwise polygon comes back counter-clockwise)
 * - PolyCut removes the half plane ca·x + cb·y > cc; the new edges get the default edge info of the polygon
 * Not supported: StoreDictPolygon / StoreDictPolyline / Get…DictPolygon / Get…DictPolyline.
 */
final class PolyOperations
{
    /** @var array<int, array> channel → state */
    private array $channels = [];
    private int $next = 1;

    /** @param \Closure(string $key, string $message): void $warn */
    public function __construct(private readonly \Closure $warn)
    {
    }

    public function init(string $addon): float
    {
        if (strcasecmp($addon, 'PolyOperations') !== 0) {
            ($this->warn)("addon:$addon", "INITADDONSCOPE: Add-on \"$addon\" wird nicht unterstützt");
            return 0.0;
        }
        $ch = $this->next++;
        $this->channels[$ch] = ['containers' => [], 'src' => null, 'dst' => null, 'half' => null, 'offset' => null, 'multi' => [], 'vectors' => null];

        return (float) $ch;
    }

    public function close(int $ch): void
    {
        unset($this->channels[$ch]);
    }

    /** PREPAREFUNCTION channel, keyword, name, … */
    public function prepare(array $args): void
    {
        $ch = (int) round((float) ($args[0] ?? 0));
        $kw = (string) ($args[1] ?? '');
        $name = is_string($args[2] ?? null) ? $args[2] : (string) ($args[2] ?? '');
        if (!isset($this->channels[$ch])) {
            ($this->warn)("ch:$ch", "PREPAREFUNCTION: Kanal $ch ist nicht geöffnet");
            return;
        }
        $st = &$this->channels[$ch];
        switch (strtolower($kw)) {
            case 'createcontainer':
                $st['containers'][$name] = self::container();
                return;
            case 'deletecontainer':
                unset($st['containers'][$name]);
                return;
            case 'emptycontainer':
                if (isset($st['containers'][$name])) {
                    $st['containers'][$name] = self::container();
                }
                return;
            case 'setsourcecontainer':
            case 'setdestinationcontainer':
                if (!isset($st['containers'][$name])) {
                    ($this->warn)("cont:$name", "PREPAREFUNCTION $kw: Container \"$name\" gibt es nicht");
                    return;
                }
                $st[strtolower($kw) === 'setsourcecontainer' ? 'src' : 'dst'] = $name;
                return;
            case 'store':
                if ($st['src'] === null) {
                    ($this->warn)('nosrc', 'PREPAREFUNCTION Store: kein Quellcontainer gesetzt');
                    return;
                }
                $st['containers'][$st['src']]['polygons'][$name] = self::polygon($args);
                return;
            case 'storepolyline':
                if ($st['src'] === null) {
                    ($this->warn)('nosrc', 'PREPAREFUNCTION StorePolyline: kein Quellcontainer gesetzt');
                    return;
                }
                $st['containers'][$st['src']]['polylines'][$name] = self::polyline($args);
                return;
            case 'dispose':
                $cont = (string) ($args[3] ?? '');
                unset($st['containers'][$cont]['polygons'][$name], $st['containers'][$cont]['polylines'][$name]);
                return;
            case 'halfplaneparams':
                $st['half'] = [(float) ($args[3] ?? 0), (float) ($args[4] ?? 0), (float) ($args[5] ?? 0)];
                return;
            case 'offsetparams':
                $st['offset'] = [(int) round((float) ($args[3] ?? 0)), (float) ($args[4] ?? 0)];
                return;
            case 'multipleedgeoffsetparams':
                $n = (int) round((float) ($args[3] ?? 0));
                $st['multi'] = [];
                for ($i = 0; $i < $n; $i++) {
                    $st['multi'][] = [(int) round((float) ($args[4 + 2 * $i] ?? 0)), (float) ($args[5 + 2 * $i] ?? 0)];
                }
                return;
            case 'polylineoffsetvectors':
                $st['vectors'] = array_map(fn ($i) => (float) ($args[$i] ?? 0), [3, 4, 5, 6]);
                return;
        }
        ($this->warn)("kw:$kw", "PREPAREFUNCTION: \"$kw\" wird nicht unterstützt");
    }

    /**
     * CALLFUNCTION (channel, operation, name, outputs…).
     *
     * @return array{0: float, 1: list<mixed>} count and the values of the output variables
     */
    public function call(int $ch, string $op, string $name): array
    {
        if (!isset($this->channels[$ch])) {
            ($this->warn)("ch:$ch", "CALLFUNCTION: Kanal $ch ist nicht geöffnet");
            return [-1.0, [[]]];
        }
        $st = &$this->channels[$ch];

        if (preg_match('/^\s*(\S+)\s+([+\-\/])\s+(\S+)\s*$/', $op, $m) === 1) {
            $a = $this->source($st, $m[1]);
            $b = $this->source($st, $m[3]);
            if ($a === null || $b === null) {
                return [-1.0, [[]]];
            }
            $f = match ($m[2]) {
                '+' => fn (array $in): bool => $in[0] || $in[1],
                '-' => fn (array $in): bool => $in[0] && !$in[1],
                default => fn (array $in): bool => $in[0] && $in[1],
            };
            return $this->results($st, Region::boolean([$a, $b], $f));
        }

        switch (strtolower($op)) {
            case 'copypolygon':
            case 'regularize':
                $p = $this->source($st, $name);
                return $p === null ? [-1.0, [[]]] : $this->results($st, self::regularize($p));
            case 'polycut':
                $p = $this->source($st, $name);
                if ($p === null || $st['half'] === null) {
                    return [-1.0, [[]]];
                }
                return $this->results($st, Region::boolean([$p, self::halfPlane($p, $st['half'])], fn (array $in): bool => $in[0] && $in[1]));
            case 'offsetedge':
            case 'resizecontour':
            case 'offsetmultipleedges':
                $p = $this->source($st, $name);
                if ($p === null) {
                    return [-1.0, [[]]];
                }
                return $this->results($st, self::regularize(self::offsetPolygon($p, strtolower($op), $st)));
            case 'getsourcepolygons':
            case 'getdestinationpolygons':
            case 'getsourcepolylines':
            case 'getdestinationpolylines':
                $cont = str_contains(strtolower($op), 'source') ? $st['src'] : $st['dst'];
                $kind = str_ends_with(strtolower($op), 'polylines') ? 'polylines' : 'polygons';
                $names = $cont === null ? [] : array_map('strval', array_keys($st['containers'][$cont][$kind] ?? []));
                return [(float) count($names), [$names]];
            case 'getvertices':
            case 'getcontourends':
            case 'getinhedgeinfos':
                $p = $this->result($st, $name, 'polygons');
                return $p === null ? [-1.0, [[]]] : self::read($p, strtolower($op));
            case 'getpolylinevertices':
            case 'getpolylineinhedgeinfos':
                $l = $this->result($st, $name, 'polylines');
                if ($l === null) {
                    return [-1.0, [[]]];
                }
                if (strtolower($op) === 'getpolylinevertices') {
                    $flat = [];
                    foreach ($l['v'] as $v) {
                        array_push($flat, $v[0], $v[1], $v[2]);
                    }
                    return [(float) count($flat), [$flat]];
                }
                $infos = array_map(fn ($v) => $v[3], array_slice($l['v'], 0, max(0, count($l['v']) - 1)));
                return [(float) count($infos), [$infos]];
            case 'centreofgravity':
                $p = $this->source($st, $name) ?? $this->result($st, $name, 'polygons');
                if ($p === null) {
                    return [-1.0, [0.0, 0.0]];
                }
                return [1.0, self::centroid($p)];
            case 'clippolyline':
                $parts = preg_split('/\s+/', trim($name)) ?: [];
                $line = $this->source($st, $parts[0] ?? '', 'polylines');
                $poly = $this->source($st, $parts[1] ?? '');
                if ($line === null || $poly === null) {
                    return [-1.0, [[]]];
                }
                return $this->lineResults($st, Lines::clip($line, $poly));
            case 'offsetpolyline':
            case 'offsetpolylinewithvectors':
                $line = $this->source($st, $name, 'polylines');
                if ($line === null) {
                    return [-1.0, [[]]];
                }
                $d = $st['offset'][1] ?? 0.0;
                $vec = strtolower($op) === 'offsetpolylinewithvectors' ? $st['vectors'] : null;
                $v = Offset::open($line['v'], $d, $vec === null ? null : [$vec[0], $vec[1]], $vec === null ? null : [$vec[2], $vec[3]]);
                return $this->lineResults($st, [['v' => $v, 'default' => $line['default']]]);
        }
        ($this->warn)("op:$op", "CALLFUNCTION: Operation \"$op\" wird nicht unterstützt");

        return [-1.0, [[]]];
    }

    // ------------------------------------------------------------------ containers

    private static function container(): array
    {
        return ['polygons' => [], 'polylines' => [], 'nPoly' => 0, 'nLine' => 0];
    }

    /** Polygon or polyline from the source container. */
    private function source(array $st, string $name, string $kind = 'polygons'): ?array
    {
        $item = $st['src'] === null ? null : ($st['containers'][$st['src']][$kind][$name] ?? null);
        if ($item === null) {
            ($this->warn)("src:$name", 'CALLFUNCTION: ' . ($kind === 'polygons' ? 'Polygon' : 'Polylinie') . " \"$name\" nicht im Quellcontainer");
        }

        return $item;
    }

    /** Result from the destination container (else from the source container). */
    private function result(array $st, string $name, string $kind): ?array
    {
        foreach ([$st['dst'], $st['src']] as $cont) {
            if ($cont !== null && isset($st['containers'][$cont][$kind][$name])) {
                return $st['containers'][$cont][$kind][$name];
            }
        }
        ($this->warn)("res:$name", 'CALLFUNCTION: ' . ($kind === 'polygons' ? 'Polygon' : 'Polylinie') . " \"$name\" nicht gefunden");

        return null;
    }

    /** @return array{0: float, 1: list<mixed>} */
    private function results(array &$st, array $polys): array
    {
        if ($st['dst'] === null) {
            ($this->warn)('nodst', 'CALLFUNCTION: kein Zielcontainer gesetzt');
            return [-1.0, [[]]];
        }
        $names = [];
        foreach ($polys as $p) {
            $name = 'resPolygon' . (++$st['containers'][$st['dst']]['nPoly']);
            $st['containers'][$st['dst']]['polygons'][$name] = $p;
            $names[] = $name;
        }

        return [(float) count($names), [$names]];
    }

    /** @return array{0: float, 1: list<mixed>} */
    private function lineResults(array &$st, array $lines): array
    {
        if ($st['dst'] === null) {
            ($this->warn)('nodst', 'CALLFUNCTION: kein Zielcontainer gesetzt');
            return [-1.0, [[]]];
        }
        $names = [];
        foreach ($lines as $l) {
            $name = 'resPolyline' . (++$st['containers'][$st['dst']]['nLine']);
            $st['containers'][$st['dst']]['polylines'][$name] = $l;
            $names[] = $name;
        }

        return [(float) count($names), [$names]];
    }

    // ------------------------------------------------------------------ input and output

    /** Store: name, n vertices, n contours, vertices [n][3], contour ends [n] [, default info, infos [n]]. */
    private static function polygon(array $args): array
    {
        $n = (int) round((float) ($args[3] ?? 0));
        $verts = is_array($args[5] ?? null) ? $args[5] : [];
        $ends = is_array($args[6] ?? null) ? $args[6] : [];
        $default = (float) ($args[7] ?? 0);
        $infos = is_array($args[8] ?? null) ? $args[8] : [];
        $nc = (int) round((float) ($args[4] ?? 0));
        $contours = [];
        $map = [];
        $start = 1;
        for ($c = 1; $c <= $nc; $c++) {
            $end = min($n, (int) round((float) ($ends[$c] ?? $n)));
            $contour = [];
            for ($i = $start; $i <= $end; $i++) {
                $row = is_array($verts[$i] ?? null) ? $verts[$i] : [];
                $contour[] = [(float) ($row[1] ?? 0), (float) ($row[2] ?? 0), (float) ($row[3] ?? 0), (float) ($infos[$i] ?? $default)];
                $map[$i] = [count($contours), count($contour) - 1];
            }
            // closing vertex (repeats the first one)
            $m = count($contour);
            if ($m > 1 && abs($contour[0][0] - $contour[$m - 1][0]) < 1e-9 && abs($contour[0][1] - $contour[$m - 1][1]) < 1e-9) {
                array_pop($contour);
                unset($map[$end]);
            }
            if ($contour !== []) {
                $contours[] = $contour;
            }
            $start = $end + 1;
        }

        return ['contours' => $contours, 'default' => $default, 'map' => $map];
    }

    /** StorePolyline: name, n vertices, vertices [n][3] [, default info, infos [n]]. */
    private static function polyline(array $args): array
    {
        $n = (int) round((float) ($args[3] ?? 0));
        $verts = is_array($args[4] ?? null) ? $args[4] : [];
        $default = (float) ($args[5] ?? 0);
        $infos = is_array($args[6] ?? null) ? $args[6] : [];
        $v = [];
        for ($i = 1; $i <= $n; $i++) {
            $row = is_array($verts[$i] ?? null) ? $verts[$i] : [];
            $v[] = [(float) ($row[1] ?? 0), (float) ($row[2] ?? 0), (float) ($row[3] ?? 0), (float) ($infos[$i] ?? $default)];
        }

        return ['v' => $v, 'default' => $default];
    }

    /** @return array{0: float, 1: list<mixed>} */
    private static function read(array $p, string $op): array
    {
        $out = [];
        if ($op === 'getvertices') {
            foreach ($p['contours'] as $contour) {
                foreach ($contour as $v) {
                    array_push($out, $v[0], $v[1], $v[2]);
                }
            }
        } elseif ($op === 'getcontourends') {
            // measured: 0, then the end index as if every contour had its closing vertex
            $sum = 0;
            foreach ($p['contours'] as $i => $contour) {
                $out[] = $i === 0 ? 0.0 : (float) $sum;
                $sum += count($contour) + 1;
            }
        } else {
            foreach ($p['contours'] as $contour) {
                foreach ($contour as $v) {
                    $out[] = $v[3];
                }
            }
        }

        return [(float) count($out), [$out]];
    }

    // ------------------------------------------------------------------ operations

    /** @return list<array> */
    private static function regularize(array $p): array
    {
        return Region::boolean([$p], fn (array $in): bool => $in[0]);
    }

    /**
     * What PolyCut keeps as a large polygon around the given one; its edges carry the default info. Measured
     * (Lauf 10): the half plane ca·x + cb·y > cc is cut AWAY — HalfPlaneParams 1, 0, 1 keeps x < 1.
     */
    private static function halfPlane(array $p, array $h): array
    {
        [$ca, $cb, $cc] = $h;
        $norm = hypot($ca, $cb) ?: 1.0;
        $nx = -$ca / $norm;
        $ny = -$cb / $norm;
        $cc = -$cc;
        $box = [INF, INF, -INF, -INF];
        foreach ($p['contours'] as $contour) {
            foreach ($contour as $v) {
                $box = [min($box[0], $v[0]), min($box[1], $v[1]), max($box[2], $v[0]), max($box[3], $v[1])];
            }
        }
        $mx = ($box[0] + $box[2]) / 2;
        $my = ($box[1] + $box[3]) / 2;
        $big = 10 * (max($box[2] - $box[0], $box[3] - $box[1]) + 1);
        // foot of the centre on the boundary line
        $s = $mx * $nx + $my * $ny - $cc / $norm;
        $fx = $mx - $s * $nx;
        $fy = $my - $s * $ny;
        $ux = -$ny;
        $uy = $nx;
        $d = $p['default'];
        $pts = [[$fx - $ux * $big, $fy - $uy * $big], [$fx + $ux * $big, $fy + $uy * $big],
            [$fx + $ux * $big + $nx * 2 * $big, $fy + $uy * $big + $ny * 2 * $big], [$fx - $ux * $big + $nx * 2 * $big, $fy - $uy * $big + $ny * 2 * $big]];

        return ['contours' => [array_map(fn ($q) => [$q[0], $q[1], 0.0, $d], $pts)], 'default' => $d];
    }

    /** OffsetEdge (edge index in the stored array), ResizeContour (contour index), OffsetMultipleEdges. */
    private static function offsetPolygon(array $p, string $op, array $st): array
    {
        $d = [];
        foreach ($p['contours'] as $c => $contour) {
            $d[$c] = array_fill(0, count($contour), 0.0);
        }
        $edge = function (int $index, float $value) use ($p, &$d): void {
            if (isset($p['map'][$index])) {
                [$c, $i] = $p['map'][$index];
                $d[$c][$i] = $value;
            }
        };
        if ($op === 'offsetedge') {
            $edge($st['offset'][0] ?? 0, $st['offset'][1] ?? 0.0);
        } elseif ($op === 'resizecontour') {
            $c = ($st['offset'][0] ?? 1) - 1;
            if (isset($d[$c])) {
                $d[$c] = array_fill(0, count($d[$c]), $st['offset'][1] ?? 0.0);
            }
        } else {
            foreach ($st['multi'] as [$index, $value]) {
                $edge($index, $value);
            }
        }
        // positive = away from the region: outer contour outwards, holes into the hole
        $contours = [];
        foreach ($p['contours'] as $c => $contour) {
            $area = Region::area(array_map(fn ($v) => [$v[0], $v[1]], $contour));
            $sign = ($c === 0) === ($area >= 0) ? 1.0 : -1.0;
            $contours[] = Offset::closed($contour, array_map(fn ($x) => $x * $sign, $d[$c]));
        }

        return ['contours' => $contours, 'default' => $p['default']];
    }

    /** Area centroid (arcs as chords). @return list<float> */
    private static function centroid(array $p): array
    {
        $sa = 0.0;
        $sx = 0.0;
        $sy = 0.0;
        foreach (self::regularize($p) as $poly) {
            foreach ($poly['contours'] as $contour) {
                $pts = [];
                $n = count($contour);
                foreach ($contour as $i => $v) {
                    $w = $contour[($i + 1) % $n];
                    $chord = abs($v[2]) > 1e-9 ? Arc::points($v, $w, $v[2]) : [$v, $w];
                    array_pop($chord);
                    foreach ($chord as $q) {
                        $pts[] = [$q[0], $q[1]];
                    }
                }
                $m = count($pts);
                for ($i = 0; $i < $m; $i++) {
                    [$x0, $y0] = $pts[$i];
                    [$x1, $y1] = $pts[($i + 1) % $m];
                    $cr = $x0 * $y1 - $x1 * $y0;
                    $sa += $cr;
                    $sx += ($x0 + $x1) * $cr;
                    $sy += ($y0 + $y1) * $cr;
                }
            }
        }
        if (abs($sa) < 1e-15) {
            return [0.0, 0.0];
        }

        return [$sx / (3 * $sa), $sy / (3 * $sa)];
    }
}
