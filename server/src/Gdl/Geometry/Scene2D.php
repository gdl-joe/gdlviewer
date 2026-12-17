<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\Geometry;

use GdlWeb\Attributes\AttributeTable;
use GdlWeb\Gdl\Matrix;
use GdlWeb\Gdl\RunResult;
use GdlWeb\Gdl\Values;

/**
 * Floor-plan symbol of a 2D-script run as drawing items in object coordinates (metres):
 * polylines (with pen, line type, optional fill) and texts. Arcs and circles are flattened,
 * so any ADD2/ROT2/MUL2 transformation is applied exactly.
 *
 * PROJECT2 cannot be computed here (needs the 3D model) — it is passed on as a marker.
 */
final class Scene2D
{
    /** @var list<array<string, mixed>> */
    private array $items = [];

    /** @var list<array<string, mixed>> */
    private array $projections = [];

    /** @var array{holes?: list<list<list<array{0: float, 1: float}>>>, blocks?: list<list<list<array{0: float, 1: float}>>>} WALLHOLE2 / WALLBLOCK2 outlines */
    private array $wallParts = [];

    /** @var array<string, int> */
    private array $unsupported = [];

    /** @var array<string, array{script: string, line: int}> unsupported command → first occurrence */
    private array $unsupportedAt = [];

    /** @var list<array<string, mixed>> */
    private array $hotspots = [];

    private function __construct(private readonly AttributeTable $attributes, private readonly array $styles, private readonly float $scale)
    {
    }

    /** @return array<string, mixed> */
    public static function fromResult(RunResult $result, ?AttributeTable $attributes = null, float $scale = 50.0): array
    {
        // DEFINE FILL …/LINE_TYPE … of the script over the project attributes
        $s = new self(($attributes ?? AttributeTable::empty())->withLocal($result->defined), $result->styles, $scale);
        foreach ($result->elements as $e) {
            $before = count($s->items);
            $s->add($e);
            // script and line of the drawing command (click to the source; ModelService removes it for protected sources)
            for ($i = $before; $i < count($s->items); $i++) {
                $s->items[$i]['src'] = [(string) ($e['script'] ?? ''), (int) ($e['line'] ?? 0)];
            }
        }

        return ['items' => $s->items, 'projections' => $s->projections, 'hotspots' => $s->hotspots, 'unsupported' => $s->unsupported, 'unsupportedAt' => $s->unsupportedAt, 'scale' => $scale]
            + ($s->wallParts !== [] ? ['wallParts' => $s->wallParts] : [])
            // line types defined in the script: the browser knows only the project's (catalogue)
            + (($result->defined['lineTypes'] ?? []) !== [] ? ['lineTypes' => AttributeTable::localLineTypes($result->defined)] : []);
    }

    /** Command variants {n} that are implemented; others are reported as unknown (see Scene3D). */
    private const array VARIANTS = ['POLY2_B' => [2, 3, 4, 5, 6], 'PROJECT2' => [2, 3, 4], 'WALLBLOCK2' => [2], 'WALLHOLE2' => [2]];

    private function add(array $e): void
    {
        $suffix = $e['suffix'] ?? null;
        if (!empty($e['unknown']) || ($suffix !== null && !in_array($suffix, self::VARIANTS[$e['cmd']] ?? [], true))) {
            if (self::isPlanCommand($e['cmd'])) {
                $key = $e['cmd'] . ($suffix !== null ? '{' . $suffix . '}' : '');
                $this->missing($key, $e);
            }
            return;
        }
        $a = $e['args'];
        $n = fn (int $i): float => is_float($a[$i] ?? null) ? $a[$i] : (float) ($a[$i] ?? 0);
        $resol = max(8, (int) ($e['attrs']['resol'] ?? 36));

        switch ($e['cmd']) {
            case 'LINE2':
                $this->line($e, [[$n(0), $n(1)], [$n(2), $n(3)]], false);
                return;
            case 'RECT2':
                $this->line($e, [[$n(0), $n(1)], [$n(2), $n(1)], [$n(2), $n(3)], [$n(0), $n(3)]], true);
                return;
            case 'CIRCLE2':
                $this->line($e, self::arc($n(0), $n(1), $n(2), 0, 360, $resol), true);
                return;
            case 'ARC2':
                $this->line($e, self::arc($n(0), $n(1), $n(2), $n(3), $n(4), $resol), false);
                return;
            case 'POLY2':
                $this->polygon($e, (int) $n(0), (int) $n(1), 2, false, null, null);
                return;
            case 'POLY2_':
                $this->polygon($e, (int) $n(0), (int) $n(1), 2, true, null, null);
                return;
            case 'POLY2_A':
                $this->polygon($e, (int) $n(0), (int) $n(1), 3, true, $n(2), null);
                return;
            case 'POLY2_B':
                // selfGDL POLY2_B{2}…{6}: fill origin/direction/distortion before the points; {5}/{6} have
                // fill category and distortion flags before the pens; {6}: x, y, status, pen, line type per point
                $suffix = (int) ($e['suffix'] ?? 1);
                $offset = match ($suffix) { 2 => 7, 3 => 10, 4 => 11, 5, 6 => 13, default => 4 };
                $pens = $suffix >= 5 ? [4, 5] : [2, 3];
                $this->polygon($e, (int) $n(0), (int) $n(1), $offset, true, $n($pens[0]), $n($pens[1]), $suffix === 6 ? 5 : 3,
                    match ($suffix) { 2 => 'b2', 3, 4 => 'b3', 5, 6 => 'b5', default => null });
                return;
            // door/window parts that become part of the wall (selfGDL WALLLINE2 / WALLARC2 / WALLBLOCK2);
            // without a wall in the viewer they are drawn like LINE2 / ARC2 / POLY2_B{2}
            case 'WALLLINE2':
                $this->line($e, [[$n(0), $n(1)], [$n(2), $n(3)]], false);
                return;
            case 'WALLARC2':
                $this->line($e, self::arc($n(0), $n(1), $n(2), $n(3), $n(4), $resol), false);
                return;
            case 'WALLBLOCK2':
            case 'WALLHOLE2':
                // n, fill_control, fill pen, background pen, fill origin x/y, angle, x, y, status …
                // {2}: n, frame_fill, category, distortion, fill pen, background pen, origin, matrix, radius, points (like POLY2_B{5})
                // WALLHOLE2 cuts the wall (cut part only), WALLBLOCK2 extends it (Reference 28 "2D Related
                // Challenges"); both draw only a fill (fill_control 2), never a contour. The viewer's wall
                // (ModelService::openingWall2d) is cut in the browser.
                $loops = ($e['suffix'] ?? null) === 2
                    ? $this->wallPolygon($e, 13, $n(4), $n(5), 'b5')
                    : $this->wallPolygon($e, 7, $n(2), $n(3), 'b2');
                if ($loops !== []) {
                    $this->wallParts[$e['cmd'] === 'WALLHOLE2' ? 'holes' : 'blocks'][] = $loops;
                }
                return;
            case 'TEXT2':
                $this->text($e, $n(0), $n(1), $a[2] ?? '');
                return;
            case 'RICHTEXT2':
                $this->richText($e, $n(0), $n(1));
                return;
            case 'SPLINE2':
            case 'SPLINE2A':
                $this->spline($e, $e['cmd'] === 'SPLINE2A', $resol);
                return;
            case 'PICTURE2':
                // PICTURE2 expression, a, b, mask: image (library name or index), lower left corner at the origin
                if ($n(1) > 0 && $n(2) > 0) {
                    $p = fn (float $x, float $y) => array_map(fn ($v) => round($v, 6), array_slice(Matrix::apply($e['m'], $x, $y, 0.0), 0, 2));
                    $this->items[] = ['t' => 'image', 'image' => (string) \GdlWeb\Gdl\PictureRef::qualify(is_string($a[0] ?? null) ? $a[0] : (string) (int) $n(0), (string) $e['script']),
                        'p0' => $p(0, 0), 'pa' => $p($n(1), 0), 'pb' => $p(0, $n(2))];
                }
                return;
            case 'PROJECT2':
                $this->projections[] = $this->projection($e, $n);
                return;
            case 'HOTSPOT2':
                $this->hotspots[] = Hotspot::describe(array_slice(Matrix::apply($e['m'], $n(0), $n(1), 0.0), 0, 2), $e, 4);
                return;
            case 'HOTLINE2':
            case 'HOTARC2':
                return; // editing handles, not part of the drawing
        }
        // 3D commands only build the 3D model; in the 2D script AC27 skips them without a message
        // (measured with -checkall: BLOCK, HOTSPOT, CPRISM_ in Script_2D)
        if (!self::isPlanCommand($e['cmd'])) {
            return;
        }
        $this->missing($e['cmd'], $e);
    }

    /** A command (or variant) the viewer does not draw: count and first script line. */
    private function missing(string $key, array $e): void
    {
        $this->unsupported[$key] = ($this->unsupported[$key] ?? 0) + 1;
        $this->unsupportedAt[$key] ??= ['script' => (string) ($e['script'] ?? ''), 'line' => (int) ($e['line'] ?? 0)];
    }

    /** 2D drawing commands (LINE2, POLY2_B, SPLINE2A, PICTURE2, WALLHOLE2 …). */
    public static function isPlanCommand(string $cmd): bool
    {
        return preg_match('/2(_[AB]?)?A?$/', $cmd) === 1 || in_array($cmd, ['FRAGMENT2', 'DRAWING3'], true);
    }

    /**
     * RICHTEXT2 x, y, textblock: the block laid out (TextLayout), placed with its anchor at (x, y)
     * and rotated by its angle; one text item per piece (top-left anchored).
     */
    private function richText(array $e, float $x, float $y): void
    {
        $block = $e['block'] ?? null;
        if ($block === null) {
            return;
        }
        $l = TextLayout::layout($block, $this->styles, $this->scale);
        $col = ($block['anchor'] - 1) % 3;
        $row = intdiv(max(1, min(9, $block['anchor'])) - 1, 3);
        $ax = [0, $l['width'] / 2, $l['width']][$col] ?? 0;
        $ay = [0, $l['height'] / 2, $l['height']][$row] ?? 0;
        $rad = deg2rad($block['angle']);
        [$c, $sn] = [cos($rad), sin($rad)];
        $m = $e['m'];
        $baseAngle = rad2deg(atan2($m[4], $m[0]));
        foreach ($l['pieces'] as $q) {
            // block coordinates (y down) → around the anchor, y up, rotated
            $lx = $q['x'] - $ax;
            $ly = -($q['y'] - $ay);
            [$wx, $wy] = Matrix::apply($m, $x + $lx * $c - $ly * $sn, $y + $lx * $sn + $ly * $c, 0.0);
            $this->items[] = [
                't' => 'text', 'x' => round($wx, 6), 'y' => round($wy, 6), 'text' => $q['text'], 'size' => round($q['size'], 6),
                'font' => $q['font'], 'anchor' => 1, 'face' => $q['face'], 'angle' => round($baseAngle + $block['angle'], 4),
                'color' => $this->pen($q['pen'])['color'],
            ];
        }
    }

    /**
     * SPLINE2 n, status, x, y, angle … / SPLINE2A n, status, x, y, angle, length_previous, length_next …:
     * cubic Bézier pieces with the tangent angle at each node. SPLINE2 has no tangent lengths: a third
     * of the chord is used; status 2 (auto smoothing) takes the direction from the neighbours.
     * status 1 closes the spline.
     */
    private function spline(array $e, bool $withLengths, int $resol): void
    {
        $a = $e['args'];
        $n = (int) ($a[0] ?? 0);
        $status = (int) ($a[1] ?? 0);
        $stride = $withLengths ? 5 : 3;
        $nodes = [];
        for ($i = 0; $i < $n; $i++) {
            $o = 2 + $stride * $i;
            if (!isset($a[$o + 2])) {
                break;
            }
            $nodes[] = ['p' => [(float) $a[$o], (float) $a[$o + 1]], 'a' => (float) $a[$o + 2],
                'lp' => $withLengths ? (float) ($a[$o + 3] ?? 0) : null, 'ln' => $withLengths ? (float) ($a[$o + 4] ?? 0) : null];
        }
        $cnt = count($nodes);
        if ($cnt < 2) {
            return;
        }
        $closed = ($status & 1) === 1;
        $auto = ($status & 2) === 2;
        $segments = $closed ? $cnt : $cnt - 1;
        $dir = function (int $i) use ($nodes, $cnt, $auto, $closed): array {
            if ($auto && ($closed || ($i > 0 && $i < $cnt - 1))) {
                $prev = $nodes[($i - 1 + $cnt) % $cnt]['p'];
                $next = $nodes[($i + 1) % $cnt]['p'];
                $d = [$next[0] - $prev[0], $next[1] - $prev[1]];
                $l = hypot($d[0], $d[1]);
                if ($l > 1e-12) {
                    return [$d[0] / $l, $d[1] / $l];
                }
            }
            $r = deg2rad($nodes[$i]['a']);

            return [cos($r), sin($r)];
        };
        $pts = [$nodes[0]['p']];
        $steps = max(6, (int) ceil($resol / 2));
        for ($s = 0; $s < $segments; $s++) {
            $i = $s;
            $j = ($s + 1) % $cnt;
            $p0 = $nodes[$i]['p'];
            $p3 = $nodes[$j]['p'];
            $chord = hypot($p3[0] - $p0[0], $p3[1] - $p0[1]);
            $l1 = $nodes[$i]['ln'] ?? $chord / 3;
            $l2 = $nodes[$j]['lp'] ?? $chord / 3;
            $d1 = $dir($i);
            $d2 = $dir($j);
            $p1 = [$p0[0] + $d1[0] * $l1, $p0[1] + $d1[1] * $l1];
            $p2 = [$p3[0] - $d2[0] * $l2, $p3[1] - $d2[1] * $l2];
            for ($k = 1; $k <= $steps; $k++) {
                $t = $k / $steps;
                $u = 1 - $t;
                $pts[] = [
                    $u ** 3 * $p0[0] + 3 * $u * $u * $t * $p1[0] + 3 * $u * $t * $t * $p2[0] + $t ** 3 * $p3[0],
                    $u ** 3 * $p0[1] + 3 * $u * $u * $t * $p1[1] + 3 * $u * $t * $t * $p2[1] + $t ** 3 * $p3[1],
                ];
            }
        }
        $this->line($e, $pts, false);
    }

    /** @return list<array{0: float, 1: float}> */
    private static function arc(float $cx, float $cy, float $r, float $a0, float $a1, int $resol): array
    {
        $sweep = $a1 - $a0;
        if ($sweep <= 0) {
            $sweep += 360;
        }
        $steps = max(2, (int) ceil($resol * $sweep / 360));
        $pts = [];
        for ($k = 0; $k <= $steps; $k++) {
            $a = deg2rad($a0 + $sweep * $k / $steps);
            $pts[] = [$cx + $r * cos($a), $cy + $r * sin($a)];
        }

        return $pts;
    }

    /**
     * POLY2 / POLY2_ / POLY2_A / POLY2_B{n} (selfGDL): frame_fill 1 contour, 2 fill, 4 closed. The fill is one
     * item with all contours — inner contours leave holes (even-odd). Edges are drawn per segment: status
     * s = 0/1 makes the segment after the point invisible/visible (POLY2: all visible), POLY2_B{6} gives
     * pen and line type per point (stride 5). $fillMode: placement of the fill pattern — 'b2' origin and
     * angle, 'b3' origin and matrix (frame_fill 8 local, 24 local direction with global origin, 128 skewed),
     * 'b5' category, distortion flags (1/2 origin x/y global, 8 local with matrix, 16/32 absolute vectors,
     * 64 keep proportions; 4 circular not drawn) and matrix.
     */
    private function polygon(array $e, int $count, int $frameFill, int $offset, bool $status, ?float $fillPen, ?float $bgPen, int $stride = 0, ?string $fillMode = null): void
    {
        $a = $e['args'];
        $stride = $stride > 0 ? $stride : ($status ? 3 : 2);
        $pts = [];
        $edge = []; // per source point: [visible, pen, line type] of the segment after it
        for ($i = 0; $i < $count; $i++) {
            $o = $offset + $i * $stride;
            if (!isset($a[$o], $a[$o + 1])) {
                break;
            }
            $st = $status ? (float) ($a[$o + 2] ?? 1) : 1.0;
            $pts[] = [(float) $a[$o], (float) $a[$o + 1], $st];
            $edge[] = [
                !$status || (((int) round($st)) % 100 & 1) === 1,
                $stride === 5 ? ($a[$o + 3] ?? null) : null,
                $stride === 5 ? ($a[$o + 4] ?? null) : null,
            ];
        }
        $closed = ($frameFill & 4) === 4 || ($frameFill & 2) === 2;
        $contours = Polyline::decode($pts, max(8, (int) ($e['attrs']['resol'] ?? 36)), $src);
        if ($contours === []) {
            return;
        }
        $m = $e['m'];
        $world = fn (array $p): array => array_map(fn ($v) => round($v, 6), array_slice(Matrix::apply($m, $p[0], $p[1], 0.0), 0, 2));

        $base = $this->pen($e['attrs']['pen'] ?? 1) + ['lineType' => $this->attributeIndex('LINE_TYPE', $e['attrs']['lineType'] ?? 1)];
        // all edges visible and alike (the usual case): one item carries fill and outline
        $uniform = ($frameFill & 1) === 1 && $closed
            && count(array_unique(array_map(fn ($ed) => json_encode($ed), $edge))) === 1 && ($edge[0][0] ?? true) && $edge[0][1] === null && $edge[0][2] === null;
        if (($frameFill & 2) === 2) {
            $fill = $this->fill($e['attrs'], $fillPen, $bgPen);
            $placement = $fillMode === null ? null : $this->fillPlacement($e, $frameFill, $fillMode);
            if ($placement !== null) {
                $fill['transform'] = $placement;
            }
            $loops = array_map(fn ($c) => array_map($world, $c), $contours);
            $kind = $this->attributes->fillType($this->attributeIndex('FILL', $e['attrs']['fill'] ?? 0));
            if ($kind === 'LinearGradientFill' || $kind === 'RadialGradientFill') {
                $fill['gradient'] = $this->gradient($e, $frameFill, $fillMode, $kind === 'RadialGradientFill');
                // POLY2 / POLY2_ / POLY2_A have no background pen: Archicad ends the gradient opaque in the paper
                // colour, a later polygon covers an earlier one (screenshot 2026-11-08); the viewer's paper is white
                if ($bgPen === null) {
                    $fill['background'] = '#ffffff';
                }
            }
            $item = count($loops) === 1
                ? ['t' => 'path', 'pts' => $loops[0], 'closed' => true, 'fill' => $fill]
                : ['t' => 'path', 'pts' => array_merge(...$loops), 'closed' => true, 'loops' => $loops, 'fill' => $fill];
            if ($uniform) {
                $item['stroke'] = $base;
            }
            $this->items[] = $item;
            if ($uniform) {
                return;
            }
        }
        if (($frameFill & 1) !== 1) {
            return;
        }
        $strokeOf = function (int $source) use ($edge, $base): ?array {
            [$visible, $pen, $lineType] = $edge[$source] ?? [true, null, null];
            if (!$visible) {
                return null;
            }
            $s = $base;
            if ($pen !== null && (float) $pen > 0) {
                $s = $this->pen($pen) + ['lineType' => $s['lineType']];
            }
            if ($lineType !== null && (float) $lineType > 0) {
                $s['lineType'] = $this->attributeIndex('LINE_TYPE', $lineType);
            }
            return $s;
        };
        foreach ($contours as $ci => $c) {
            $n = count($c);
            // segment k ends at point k (k = 1 … n−1), the closing one ends at point 0
            $segs = [];
            for ($k = 1; $k < $n; $k++) {
                $segs[] = [$k - 1, $k, $strokeOf($src[$ci][$k] ?? 0)];
            }
            if ($closed) {
                $segs[] = [$n - 1, 0, $strokeOf($src[$ci][0] ?? 0)];
            }
            $all = $segs !== [] && count(array_filter($segs, fn ($sg) => $sg[2] !== $segs[0][2])) === 0;
            if ($closed && $all && $segs[0][2] !== null) {
                $this->items[] = ['t' => 'path', 'pts' => array_map($world, $c), 'closed' => true, 'stroke' => $segs[0][2]];
                continue;
            }
            // runs of segments with the same look as open polylines
            $run = null;
            $flushRun = function () use (&$run, $world, $c): void {
                if ($run !== null && $run['stroke'] !== null) {
                    $this->items[] = ['t' => 'path', 'pts' => array_map(fn ($k) => $world($c[$k]), $run['idx']), 'closed' => false, 'stroke' => $run['stroke']];
                }
                $run = null;
            };
            foreach ($segs as [$from, $to, $stroke]) {
                if ($run !== null && $run['stroke'] === $stroke && end($run['idx']) === $from) {
                    $run['idx'][] = $to;
                    continue;
                }
                $flushRun();
                $run = ['stroke' => $stroke, 'idx' => [$from, $to]];
            }
            $flushRun();
        }
    }

    /**
     * Gradient fills in plan coordinates, read from Archicad auto scripts of POLY2_B{5} (2026-11-08):
     * linear — fill pen colour up to the fill origin, change along the x vector (its length), then the
     * background; radial — centre at origin − innerRadius · (unit y vector), fill pen colour up to
     * innerRadius, change up to the length of the x vector. B{3} without 128 uses the x direction with
     * length 1 m, like its pattern placement. Without local orientation (POLY2, POLY2_ … or the flag not set)
     * the gradient sits at the project origin with the global x axis and 1 m length, whatever ADD2 / ROT2
     * and the placement of the object do (Archicad screenshot, 2026-11-08: two placements, one turned).
     *
     * @return array{t: 'linear', x1: float, y1: float, x2: float, y2: float}|array{t: 'radial', cx: float, cy: float, r: float, fr: float}
     */
    private function gradient(array $e, int $frameFill, ?string $mode, bool $radial): array
    {
        $a = $e['args'];
        $num = fn (int $i): float => (float) ($a[$i] ?? 0);
        $m = $e['m'];
        $lin = fn (array $v): array => [$m[0] * $v[0] + $m[1] * $v[1], $m[4] * $v[0] + $m[5] * $v[1]];
        $len = fn (array $v): float => hypot($v[0], $v[1]);
        $unit = fn (array $v): array => ($l = hypot($v[0], $v[1])) > 1e-12 ? [$v[0] / $l, $v[1] / $l] : [1.0, 0.0];
        $r6 = fn (array $g): array => array_map(fn ($v) => is_float($v) ? round($v, 6) : $v, $g);

        $local = false;
        $globalX = $globalY = false;
        $o = $x = $y = [0.0, 0.0];
        $inner = 0.0;
        if ($mode === 'b2' || $mode === 'b3') {
            $local = ($frameFill & 24) !== 0;
            $globalX = $globalY = ($frameFill & 24) === 24;
            $o = [$num(4), $num(5)];
            if ($mode === 'b2') {
                $r = deg2rad($num(6));
                $x = [cos($r), sin($r)];
                $y = [-sin($r), cos($r)];
            } else {
                $x = [$num(6), $num(7)];
                $y = [$num(8), $num(9)];
                if (($frameFill & 128) !== 128) {
                    $x = $unit($x);
                    $y = [-$x[1], $x[0]];
                }
                $inner = ($e['suffix'] ?? null) === 4 ? $num(10) : 0.0;
            }
        } elseif ($mode === 'b5') {
            $flags = (int) $num(3);
            $local = ($flags & 8) === 8;
            $globalX = ($flags & 1) === 1;
            $globalY = ($flags & 2) === 2;
            $o = [$num(6), $num(7)];
            $x = [$num(8), $num(9)];
            $y = [$num(10), $num(11)];
            $inner = $num(12);
        }

        if (!$local) {
            // the viewer places every object at the project origin: plan (0, 0), without the 2D transformations
            return $radial
                ? ['t' => 'radial', 'cx' => 0.0, 'cy' => 0.0, 'r' => 1.0, 'fr' => 0.0]
                : ['t' => 'linear', 'x1' => 0.0, 'y1' => 0.0, 'x2' => 1.0, 'y2' => 0.0];
        }

        $ow = array_slice(Matrix::apply($m, $o[0], $o[1], 0.0), 0, 2);
        $ow = [$globalX ? 0.0 : $ow[0], $globalY ? 0.0 : $ow[1]];
        $xw = $lin($x);
        if ($len($xw) < 1e-9) {
            $xw = $lin([1.0, 0.0]);
        }
        if (!$radial) {
            return $r6(['t' => 'linear', 'x1' => $ow[0], 'y1' => $ow[1], 'x2' => $ow[0] + $xw[0], 'y2' => $ow[1] + $xw[1]]);
        }
        $shift = $lin($unit($y));
        $r = max(1e-6, $len($xw));
        $fr = min($r, max(0.0, $inner * $len($lin($unit($x)))));

        return $r6(['t' => 'radial', 'cx' => $ow[0] - $inner * $shift[0], 'cy' => $ow[1] - $inner * $shift[1], 'r' => $r, 'fr' => $fr]);
    }

    /**
     * Placement of the fill pattern [a, b, c, d, e, f]: pattern metres (u, v) → plan (a·u + c·v + e, b·u + d·v + f);
     * null = global (pattern aligned to the plan origin and axes).
     */
    private function fillPlacement(array $e, int $frameFill, string $mode): ?array
    {
        $a = $e['args'];
        $num = fn (int $i): float => (float) ($a[$i] ?? 0);
        $m = $e['m'];
        $lin = fn (float $x, float $y): array => [$m[0] * $x + $m[1] * $y, $m[4] * $x + $m[5] * $y]; // 2D system, no translation
        if ($mode === 'b2' || $mode === 'b3') {
            $local = $frameFill & 24;
            if ($local === 0) {
                return null;
            }
            if ($mode === 'b2') {
                $r = deg2rad($num(6));
                [$ux, $vx] = [[cos($r), sin($r)], [-sin($r), cos($r)]];
            } else {
                $ux = [$num(6), $num(7)];
                $vx = [$num(8), $num(9)];
                if (($frameFill & 128) !== 128) {
                    // not skewed: only the direction of the x vector counts
                    $l = hypot($ux[0], $ux[1]) ?: 1.0;
                    $ux = [$ux[0] / $l, $ux[1] / $l];
                    $vx = [-$ux[1], $ux[0]];
                }
            }
            $origin = $local === 24 ? [0.0, 0.0] : array_slice(Matrix::apply($m, $num(4), $num(5), 0.0), 0, 2);
        } else {
            $flags = (int) $num(3);
            if (($flags & 8) !== 8) {
                return null;
            }
            $ux = [$num(8), $num(9)];
            $vx = [$num(10), $num(11)];
            // relative vectors (1 = pattern as defined); absolute ones (16 / 32) give the tile size in metres
            $tile = 0.04; // size of one 8 × 8 pattern tile in the viewer (planView)
            if (($flags & 16) === 16) {
                $ux = [$ux[0] / $tile, $ux[1] / $tile];
                if (($flags & 64) === 64) {
                    $vx = [-$ux[1], $ux[0]];
                }
            }
            if (($flags & 32) === 32) {
                $vx = [$vx[0] / $tile, $vx[1] / $tile];
                if (($flags & 64) === 64 && ($flags & 16) !== 16) {
                    $ux = [$vx[1], -$vx[0]];
                }
            }
            $o = array_slice(Matrix::apply($m, $num(6), $num(7), 0.0), 0, 2);
            $origin = [($flags & 1) === 1 ? 0.0 : $o[0], ($flags & 2) === 2 ? 0.0 : $o[1]];
        }
        [$ax, $bx] = $lin($ux[0], $ux[1]);
        [$cx, $dx] = $lin($vx[0], $vx[1]);

        return array_map(fn ($v) => round($v, 9), [$ax, $bx, $cx, $dx, $origin[0], $origin[1]]);
    }

    /**
     * Outlines of a WALLHOLE2 / WALLBLOCK2 polygon in plan coordinates; its fill stays in the drawing
     * only with fill_control 2.
     *
     * @return list<list<array{0: float, 1: float}>>
     */
    private function wallPolygon(array $e, int $offset, float $fillPen, float $bgPen, string $mode): array
    {
        $frameFill = (int) ($e['args'][1] ?? 0);
        $before = count($this->items);
        $this->polygon($e, (int) ($e['args'][0] ?? 0), ($frameFill | 2) & ~1, $offset, true, $fillPen, $bgPen, 3, $mode);
        $new = array_splice($this->items, $before);
        $loops = [];
        foreach ($new as $it) {
            if (isset($it['fill'])) {
                $loops = $it['loops'] ?? [$it['pts']];
            }
        }
        if (($frameFill & 2) === 2) {
            array_push($this->items, ...$new);
        }

        return $loops;
    }

    /**
     * PROJECT2, {2}, {3}, {4} (Reference 28, selfGDL), placed in the 2D system at the call. The browser
     * draws it from slices: one for {1–3}, numCutplanes + 1 for {4} (lower / upper cut height, null =
     * open). Per slice: method (1 wire frame, 2 hidden lines, 3 shading, 4 hidden lines with polygon,
     * 0 none), modifiers (16 … 16384), parts (1 cut polygons, 2 cut edges, 4 view polygons, 8 view edges)
     * and the 2D attributes of the cut and the view part (used with modifier 32).
     * {1–3}: FILL / PEN / LINE_TYPE set before the call, {2}/{3} fill background, origin, direction.
     *
     * @param \Closure(int): float $n
     */
    private function projection(array $e, \Closure $n): array
    {
        $suffix = $e['suffix'] ?? null;
        $attrs = $e['attrs'];
        $m = array_map(fn ($v) => round((float) $v, 9), $e['m']);
        $stroke = $this->pen($attrs['pen'] ?? 1) + ['lineType' => $this->attributeIndex('LINE_TYPE', $attrs['lineType'] ?? 1)];
        $has = fn (int $i): bool => array_key_exists($i, $e['args']);
        $out = ['method' => (int) $n(0), 'angle' => $n(1), 'pen' => $attrs['pen'] ?? 1, 'm' => $m, 'suffix' => $suffix,
            'params' => $e['params'] ?? null, 'stroke' => $stroke];
        if ($suffix === 4) {
            // code, angle, useTransparency, statusParts, numCutplanes, heights …, then 18 values per slice
            $k = max(0, (int) $n(4));
            $heights = [];
            for ($i = 0; $i < $k; $i++) {
                $heights[] = $n(5 + $i);
            }
            // rising heights: the interpreter stops on falling ones like AC 27; slices from the bottom (ASSUMPTION)
            $slices = [];
            for ($i = 0; $i <= $k; $i++) {
                $o = 5 + $k + 18 * $i;
                if (!$has($o + 17)) {
                    break;
                }
                $method = (int) $n($o);
                $base = $method & 15;
                $mods = $method & ~15;
                $part = fn (int $f) => [
                    'fill' => [
                        'pattern' => $this->attributes->fillPattern($this->attributeIndex('FILL', $e['args'][$f])),
                        'color' => $this->pen($n($f + 1))['color'],
                        'background' => $n($f + 2) > 0 ? $this->pen($n($f + 2))['color'] : null,
                        'transform' => $this->projectionFill($n($f + 3), $n($f + 4), $n($f + 5), ($mods & 64) === 64, $m),
                    ],
                    'stroke' => $this->pen($n($f + 6)) + ['lineType' => $this->attributeIndex('LINE_TYPE', $e['args'][$f + 7])],
                ];
                $slices[] = [
                    // invalid method → hidden lines (Reference)
                    'method' => in_array($base, [0, 1, 2, 3, 4], true) ? $base : 2, 'mods' => $mods, 'parts' => (int) $n($o + 1),
                    'lower' => $i > 0 ? $heights[$i - 1] : null, 'upper' => $i < $k ? $heights[$i] : null,
                    'cut' => $part($o + 2), 'view' => $part($o + 10),
                ];
            }
            return $out + ['mask' => $slices[0]['method'] ?? 2, 'status' => null, 'fill' => null, 'slices' => $slices,
                'hotspots' => ((int) $n(3) & 3) !== 0, 'transparent' => (int) $n(2) > 0];
        }
        $mask = (int) $n(2);
        // PROJECT2{3} status: 1 cut polygons, 2 cut edges, 4 view polygons, 8 view edges, 16 / 32 hotspots
        $status = $suffix === 3 ? (int) $n(3) : 15;
        // {2}: background, origin x / y, direction after the mask; {3}: after the status
        $f = match ($suffix) { 2 => 3, 3 => 4, default => null };
        $fill = $this->fill($attrs, null, $f !== null && $has($f) ? $n($f) : null);
        if ($f !== null && $has($f + 3)) {
            $fill['transform'] = $this->projectionFill($n($f + 1), $n($f + 2), $n($f + 3), ($mask & 64) === 64, $m);
        }
        $part = ['fill' => $fill, 'stroke' => $stroke];

        return $out + ['mask' => $mask, 'status' => $suffix === 3 ? $status : null, 'fill' => $fill,
            'slices' => [['method' => ($mask & 3) ?: 2, 'mods' => $mask & ~3, 'parts' => $status & 15, 'lower' => null, 'upper' => null,
                'cut' => $part, 'view' => $part]],
            'hotspots' => ($status & 48) !== 0, 'transparent' => ($mask & 16384) === 16384];
    }

    /**
     * Fill placement of PROJECT2 polygons: origin and direction (degrees) in plan coordinates, with
     * modifier 64 in the local system of the call (ASSUMPTION: "local fill orientation" = 2D system).
     * Null: pattern as defined (origin 0, direction 0, global).
     *
     * @return list<float>|null [a, b, c, d, e, f] like POLY2_B{2}
     */
    private function projectionFill(float $ox, float $oy, float $dir, bool $local, array $m): ?array
    {
        if (!$local && $ox == 0 && $oy == 0 && $dir == 0) {
            return null;
        }
        $r = deg2rad($dir);
        [$ux, $vx] = [[cos($r), sin($r)], [-sin($r), cos($r)]];
        $o = [$ox, $oy];
        if ($local) {
            $lin = fn (array $v): array => [$m[0] * $v[0] + $m[1] * $v[1], $m[4] * $v[0] + $m[5] * $v[1]];
            [$ux, $vx] = [$lin($ux), $lin($vx)];
            $o = array_slice(Matrix::apply($m, $ox, $oy, 0.0), 0, 2);
        }

        return array_map(fn ($v) => round($v, 9), [$ux[0], $ux[1], $vx[0], $vx[1], $o[0], $o[1]]);
    }

    private function line(array $e, array $pts, bool $closed): void
    {
        $this->items[] = $this->path($e, $pts, $closed, true, null, null);
    }

    private function path(array $e, array $pts, bool $closed, bool $stroke, ?array $fill, ?string $role): array
    {
        $m = $e['m'];
        $world = array_map(fn ($p) => array_map(fn ($v) => round($v, 6), array_slice(Matrix::apply($m, $p[0], $p[1], 0.0), 0, 2)), $pts);
        $item = ['t' => 'path', 'pts' => $world, 'closed' => $closed];
        if ($stroke) {
            $item['stroke'] = $this->pen($e['attrs']['pen'] ?? 1) + ['lineType' => $this->attributeIndex('LINE_TYPE', $e['attrs']['lineType'] ?? 1)];
        }
        if ($fill !== null) {
            $item['fill'] = $fill;
        }
        if ($role !== null) {
            $item['role'] = $role;
        }

        return $item;
    }

    /** Attributes can be set by index or by name (FILL "Holz", LINE_TYPE "Strichlinie"). */
    private function attributeIndex(string $kind, mixed $ref): int
    {
        return is_string($ref) ? ($this->attributes->indexOf($kind, $ref) ?? 0) : (int) $ref;
    }

    /** @return array{color: string, width: float} */
    private function pen(mixed $pen): array
    {
        $p = is_numeric($pen) ? $this->attributes->pen((int) $pen) : null;

        return ['color' => self::hex($p['color'] ?? [0, 0, 0]), 'width' => $p['width'] ?? 0.18];
    }

    private function fill(array $attrs, ?float $fillPen, ?float $bgPen): array
    {
        $idx = $this->attributeIndex('FILL', $attrs['fill'] ?? 0);

        return [
            'pattern' => $this->attributes->fillPattern($idx),
            'color' => self::hex($this->attributes->pen((int) ($fillPen ?? $attrs['pen'] ?? 1))['color'] ?? [0, 0, 0]),
            'background' => ($bgPen !== null && $bgPen > 0) ? self::hex($this->attributes->pen((int) $bgPen)['color'] ?? [1, 1, 1]) : null,
        ];
    }

    private function text(array $e, float $x, float $y, mixed $value): void
    {
        $style = $this->styles[strtoupper((string) ($e['attrs']['style'] ?? ''))] ?? ['font' => 'Arial', 'size' => 2.5, 'anchor' => 1, 'face' => 0];
        $m = $e['m'];
        [$wx, $wy] = Matrix::apply($m, $x, $y, 0.0);
        $this->items[] = [
            't' => 'text',
            'x' => round($wx, 6),
            'y' => round($wy, 6),
            'text' => is_string($value) ? $value : Values::outputNumber((float) $value),
            // text height: millimetres on paper × drawing scale → metres in the model
            'size' => round($style['size'] / 1000 * $this->scale, 6),
            'font' => $style['font'],
            'anchor' => $style['anchor'],
            'face' => $style['face'],
            // a mirrored system keeps text readable: Archicad turns it half round instead (reference run 6:
            // SYMB_MIRRORED leaves the text of a door/window as it is)
            'angle' => round(rad2deg(atan2($m[4], $m[0])) + ($m[0] * $m[5] - $m[1] * $m[4] < 0 ? 180 : 0), 4),
            'color' => $this->pen($e['attrs']['pen'] ?? 1)['color'],
        ];
    }

    private static function hex(array $rgb): string
    {
        return sprintf('#%02x%02x%02x', (int) round($rgb[0] * 255), (int) round($rgb[1] * 255), (int) round($rgb[2] * 255));
    }
}
