<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\Geometry;

use GdlWeb\Attributes\AttributeTable;
use GdlWeb\Gdl\Matrix;
use GdlWeb\Gdl\RunResult;
use GdlWeb\Gdl\Values;

/**
 * Turns the recorded 3D elements of a run into a scene for the browser:
 * simple bodies in local coordinates + world matrix, and cut volumes
 * (CUTPLANE half-spaces, CUTPOLY prisms) with the bodies they apply to.
 *
 * The browser builds meshes from this and performs the boolean cuts.
 * The scene contains geometry only — no GDL source.
 */
final class Scene3D
{
    /** @var list<array<string, mixed>> */
    private array $bodies = [];

    /** @var list<array<string, mixed>> */
    private array $cuts = [];

    /** @var list<int> ids of the active cuts (CUTEND pops the last) */
    private array $cutStack = [];

    /** @var list<array<string, mixed>> WALLHOLE / WALLNICHE: cut only the wall around a door/window (ModelService) */
    private array $wallCuts = [];

    /** @var list<array{0: float, 1: float, 2: float}> */
    private array $hotspots = [];

    /** @var array<string, int> unsupported command → count */
    private array $unsupported = [];

    /** @var array<string, array{script: string, line: int}> unsupported command → first occurrence */
    private array $unsupportedAt = [];

    /** @var array<string, array{color: array, opacity: float, name: string}> material key → appearance */
    private array $materials = [];

    /** primitives of the current BODY (VERT/TEVE in world coordinates, EDGE, PGON) */
    private array $prim = ['v' => [], 'e' => [], 'p' => [], 'last' => null];

    private const array IDENTITY = [1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0];

    /** @param array<string, array{font: string, size: float, anchor: int, face: int}> $styles DEFINE STYLE */
    private function __construct(private readonly AttributeTable $attributes, private readonly array $styles = [])
    {
    }

    /** @return array<string, mixed> */
    public static function fromResult(RunResult $result, ?AttributeTable $attributes = null): array
    {
        // DEFINE MATERIAL/TEXTURE … of the script over the project attributes
        $scene = new self(($attributes ?? AttributeTable::empty())->withLocal($result->defined), $result->styles);
        foreach ($result->elements as $e) {
            $scene->add($e);
        }
        $scene->flushPrimitives(); // a body without closing BODY statement

        return $scene->toArray();
    }

    /**
     * Command variants {n} with their own syntax that are implemented; any other variant is reported
     * as unknown instead of being drawn with the syntax of the base command.
     */
    private const array VARIANTS = [
        'CPRISM_' => [2, 3, 4], 'SPRISM_' => [2, 3, 4], 'REVOLVE' => [2, 3, 4, 5], 'TUBE' => [2], 'RULED' => [2], 'CUTPLANE' => [2, 3], 'CUTFORM' => [2],
        'COOR' => [2, 3], 'HOTSPOT' => [2], 'COONS' => [2], 'MASS' => [2],
        'EXTRUDEDSHELL' => [2, 3], 'REVOLVEDSHELL' => [2, 3], 'REVOLVEDSHELLANGULAR' => [2, 3],
    ];

    private function add(array $e): void
    {
        $suffix = $e['suffix'] ?? null;
        if (!empty($e['unknown']) || ($suffix !== null && !in_array($suffix, self::VARIANTS[$e['cmd']] ?? [], true))) {
            if (Scene2D::isPlanCommand($e['cmd']) || str_starts_with($e['cmd'], 'UI_')) {
                return; // belongs to the floor plan / the dialog
            }
            $key = $e['cmd'] . ($suffix !== null ? '{' . $suffix . '}' : '');
            $this->missing($key, $e);
            return;
        }
        $a = $e['args'];
        $m = $e['m'];
        $resol = max(6, (int) ($e['attrs']['resol'] ?? 36));
        $num = fn (int $i): float => is_float($a[$i] ?? null) ? $a[$i] : (float) ($a[$i] ?? 0);

        switch ($e['cmd']) {
            case 'BLOCK':
            case 'BRICK':
                $this->body($e, ['t' => 'box', 'size' => [$num(0), $num(1), $num(2)]]);
                return;
            case 'CYLIND':
                $this->body($e, ['t' => 'cyl', 'h' => $num(0), 'r1' => $num(1), 'r2' => $num(1), 'seg' => $resol]);
                return;
            case 'CONE':
                $this->body($e, ['t' => 'cyl', 'h' => $num(0), 'r1' => $num(1), 'r2' => $num(2), 'seg' => $resol]);
                return;
            case 'SPHERE':
                $this->body($e, ['t' => 'sphere', 'r' => $num(0), 'seg' => $resol]);
                return;
            case 'ELLIPS':
                $this->body($e, ['t' => 'ellips', 'h' => $num(0), 'r' => $num(1), 'seg' => $resol]);
                return;
            case 'PRISM':
                $n = (int) $num(0);
                $this->extrusion($e, $num(1), $this->points($a, 2, $n, false), $resol);
                return;
            case 'PRISM_':
                $n = (int) $num(0);
                $this->extrusion($e, $num(1), $this->points($a, 2, $n, true), $resol);
                return;
            case 'CPRISM_':
                if (($e['suffix'] ?? null) !== null) {
                    $this->cprismVariant($e, $resol);
                    return;
                }
                $n = (int) $num(3);
                $this->extrusion($e, $num(4), $this->points($a, 5, $n, true), $resol, [$a[0] ?? 0.0, $a[1] ?? 0.0, $a[2] ?? 0.0]);
                return;
            case 'SPRISM_':
                if (($e['suffix'] ?? null) !== null) {
                    $this->sprismVariant($e, $resol);
                    return;
                }
                // top_mat, bottom_mat, side_mat, n, xb, yb, xe, ye, h, angle, x, y, s …
                $contours = Polyline::decode($this->points($a, 10, (int) $num(3), true), $resol);
                if ($contours !== []) {
                    $this->mesh($e, Shapes::slopedPrism($contours, $num(4), $num(5), $num(6), $num(7), $num(8), $num(9)), true, [$a[0] ?? 0.0, $a[1] ?? 0.0, $a[2] ?? 0.0]);
                }
                return;
            case 'FPRISM_':
            case 'HPRISM_':
                // 4 materials, n, thickness, angle, hill_height [, status (HPRISM_)], x, y, s …
                $from = $e['cmd'] === 'HPRISM_' ? 9 : 8;
                $contours = Polyline::decode($this->points($a, $from, (int) $num(4), true), $resol);
                if ($contours !== []) {
                    $this->mesh($e, Shapes::filletedPrism($contours, $num(5), $num(6), $num(7), $resol), true, [$a[0] ?? 0.0, $a[1] ?? 0.0, $a[2] ?? 0.0]);
                }
                return;
            case 'BPRISM_':
                // 3 materials, n, h, radius, x, y, s …
                $contours = Polyline::decode($this->points($a, 6, (int) $num(3), true), $resol);
                if ($contours !== []) {
                    $this->mesh($e, Shapes::bentPrism($contours, $num(4), $num(5), $resol), true, [$a[0] ?? 0.0, $a[1] ?? 0.0, $a[2] ?? 0.0]);
                }
                return;
            case 'BEAM':
                // left, right, vertical, top, bottom material, height, x1 … x4, y1 … y4, t, mask1 … mask4: a prism
                // over the corners (xi, yi) from 0 to height (Reference: like XWALL_). Left side = the corners 3–4
                // (left of the x axis), right side = 1–2, vertical = 2–3 and 4–1; the masks are not evaluated
                $quad = [[$num(6), $num(10)], [$num(7), $num(11)], [$num(8), $num(12)], [$num(9), $num(13)]];
                $h = $num(5);
                $roles = [];
                $tris = Shapes::prism([$quad], fn () => $h, null, $roles);
                $side = [0 => $a[1] ?? 0.0, 1 => $a[2] ?? 0.0, 2 => $a[0] ?? 0.0, 3 => $a[2] ?? 0.0];
                $this->meshPerTriangle($e, $tris, $roles, fn ($r) => match (true) {
                    $r === 'T' => $a[3] ?? 0.0,
                    $r === 'B' => $a[4] ?? 0.0,
                    default => $side[$r[1]] ?? 0.0,
                });
                return;
            case 'MESH':
                // a, b, m, n, mask, z11 … z1m, … zn1 … znm: heights over an m × n grid on the rectangle a × b,
                // first index along y (selfGDL); mask 1 bottom face, 4 side faces
                $mx = (int) $num(2);
                $ny = (int) $num(3);
                if ($mx >= 2 && $ny >= 2) {
                    $mask = (int) $num(4);
                    $grid = [];
                    for ($j = 0; $j < $ny; $j++) {
                        for ($i = 0; $i < $mx; $i++) {
                            $grid[$j][$i] = [$num(0) * $i / ($mx - 1), $num(1) * $j / ($ny - 1), $num(5 + $j * $mx + $i)];
                        }
                    }
                    $tris = Shapes::grid($grid);
                    $closed = ($mask & 5) === 5;
                    if ($mask & 1) {
                        array_push($tris, ...Triangulate::polygon3d([[0.0, 0.0, 0.0], [0.0, $num(1), 0.0], [$num(0), $num(1), 0.0], [$num(0), 0.0, 0.0]]));
                    }
                    if ($mask & 4) {
                        array_push($tris, ...Shapes::skirt($grid, 0.0));
                    }
                    $this->mesh($e, $tris, $closed);
                }
                return;
            case 'MASS':
                // top, bottom, side material, n, m, mask, h, then n outline and m ridge nodes x, y, z, status:
                // the Mesh tool of Archicad ({2}: more mask bits, same data). Outline status as PRISM_
                // (arcs), ridges end at status -1. Archicad triangulates itself (undocumented) — here a
                // constrained Delaunay triangulation (ASSUMPTION). Skirt down to z = h (selfGDL: "negative,
                // else it grows upwards"); mask 1 bottom face, 4 side faces
                $this->mass($e, $a, $num, $resol);
                return;
            case 'COONS':
                // n, m, mask, curve 1 and 2 (n points each), curves 3 and 4 (m points each): a Coons patch;
                // the interpolation is not documented (selfGDL) — bilinearly blended (ASSUMPTION). {2}: same data
                $n = (int) $num(0);
                $mm = (int) $num(1);
                if ($n >= 2 && $mm >= 2) {
                    $pt = fn (int $k): array => [$num(3 + 3 * $k), $num(4 + 3 * $k), $num(5 + 3 * $k)];
                    $c = [array_map($pt, range(0, $n - 1)), array_map($pt, range($n, 2 * $n - 1)),
                        array_map($pt, range(2 * $n, 2 * $n + $mm - 1)), array_map($pt, range(2 * $n + $mm, 2 * $n + 2 * $mm - 1))];
                    $this->mesh($e, Shapes::grid(Shapes::coons($c[0], $c[1], $c[2], $c[3])), false);
                }
                return;
            case 'RULED':
                // n, mask, u, v, s …, x, y, z … (RULED{2}: same data, checks the directions)
                $n = (int) $num(0);
                $mask = (int) $num(1);
                $base = [];
                $top = [];
                for ($i = 0; $i < $n; $i++) {
                    $base[] = [$num(2 + 3 * $i), $num(3 + 3 * $i)];
                    $top[] = [$num(2 + 3 * $n + 3 * $i), $num(3 + 3 * $n + 3 * $i), $num(4 + 3 * $n + 3 * $i)];
                }
                if ($n >= 3) {
                    $this->mesh($e, Shapes::ruled($base, $top, $mask), ($mask & 7) === 7);
                }
                return;
            case 'SWEEP':
                // n, m, alpha, scale, mask, u, v, s …, x, y, z …
                [$n, $mm, $mask] = [(int) $num(0), (int) $num(1), (int) $num(4)];
                $cross = Polyline::decode($this->points($a, 5, $n, true), $resol)[0] ?? null;
                $path = [];
                for ($i = 0; $i < $mm; $i++) {
                    $path[] = [$num(5 + 3 * $n + 3 * $i), $num(6 + 3 * $n + 3 * $i), $num(7 + 3 * $n + 3 * $i)];
                }
                if ($cross !== null && $mm >= 2) {
                    $this->body($e, ['t' => 'tube', 'rings' => self::roundRings(Shapes::sweepRings($cross, $path, $num(2), $num(3))),
                        'cross' => $cross, 'caps' => [($mask & 1) === 1, ($mask & 2) === 2]]);
                }
                return;
            case 'TUBEA':
                // n, m, mask, u, w, s …, x, y, z … (first and last path point: directions only)
                [$n, $mm, $mask] = [(int) $num(0), (int) $num(1), (int) $num(2)];
                $raw = $this->points($a, 3, $n, true);
                $cross = Polyline::decode($raw, $resol)[0] ?? null;
                $path = [];
                for ($i = 0; $i < $mm; $i++) {
                    $path[] = [$num(3 + 3 * $n + 3 * $i), $num(4 + 3 * $n + 3 * $i), $num(5 + 3 * $n + 3 * $i)];
                }
                if ($cross !== null && $mm >= 3) {
                    $open = abs($raw[0][0] - $raw[$n - 1][0]) > 1e-9 || abs($raw[0][1] - $raw[$n - 1][1]) > 1e-9;
                    $t = Shapes::tubeaRings($cross, $open, $path);
                    $this->body($e, ['t' => 'tube', 'rings' => self::roundRings($t['rings']), 'cross' => $t['cross'],
                        'caps' => [($mask & 1) === 1, ($mask & 2) === 2]]);
                }
                return;
            case 'ARMC':
                $this->mesh($e, Shapes::armc($num(0), $num(1), $num(2), $num(3), $num(4), $num(5), $resol), false);
                return;
            case 'ARME':
                $this->mesh($e, Shapes::arme($num(0), $num(1), $num(2), $num(3), $num(4), $resol), false);
                return;
            case 'EXTRUDE':
                $n = (int) $num(0);
                $contours = Polyline::decode($this->points($a, 5, $n, true), $resol);
                if ($contours !== []) {
                    $this->body($e, ['t' => 'extrude', 'contours' => $contours, 'd' => [$num(1), $num(2), $num(3)]]);
                }
                return;
            case 'REVOLVE':
                if (($e['suffix'] ?? null) !== null) {
                    $this->revolveVariant($e, $resol);
                    return;
                }
                $n = (int) $num(0);
                $raw = $this->points($a, 3, $n, true);
                $contours = Polyline::decode($raw, $resol);
                if ($contours !== []) {
                    // REVOLVE turns a polyline (Reference 28: "rotating a polyline") — it is closed only where the
                    // script repeats the first point at the end. decode() drops that repetition (contours close by
                    // themselves), the turned surface does not: without it the closing segment went missing — the
                    // whole outer wall of the round basin (KEUCO colorboards, compared with Archicad)
                    $profile = $contours[0];
                    $first = $raw[0];
                    $last = $raw[count($raw) - 1];
                    if (count($profile) > 2 && abs($first[0] - $last[0]) < 1e-9 && abs($first[1] - $last[1]) < 1e-9 && $profile[0] !== $profile[count($profile) - 1]) {
                        $profile[] = $profile[0];
                    }
                    // mask 1 / 2: closing disc at the first / last point, 4 / 8: side face in the profile plane / at the
                    // end of the turn; the bits for edges (16 …) have no effect on the shape
                    $mask = (int) $num(2);
                    $caps = array_map(fn (int $bit): bool => ($mask & $bit) !== 0, [1, 2, 4, 8]);
                    $this->body($e, ['t' => 'revolve', 'profile' => $profile, 'alpha' => $num(1), 'seg' => $resol, 'caps' => $caps]);
                }
                return;
            case 'EXTRUDEDSHELL':
            case 'REVOLVEDSHELL':
            case 'REVOLVEDSHELLANGULAR':
                $this->shell($e, $resol);
                return;
            case 'TUBE':
                // TUBE{2}: top, bottom and cut material first, a material per cross-section point
                $tube = ($e['suffix'] ?? null) === 2 ? Tube::build($a, $resol, 3, 4) : Tube::build($a, $resol);
                if ($tube !== null) {
                    $this->body($e, ['t' => 'tube'] + $tube);
                }
                return;
            case 'CUTPLANE':
                $this->cutPlane($e);
                return;
            case 'CUTPOLY':
                $this->cutPoly($e);
                return;
            case 'CUTPOLYA':
                // n, status, d, x, y, mask … [, dx, dy, dz]: d = 0 infinite both ways, otherwise the tube
                // ends at distance d along the direction and is open in that direction (selfGDL CUTPOLYA)
                $n = (int) $num(0);
                $dir = count($a) >= 3 + 3 * $n + 3 ? [$num(3 + 3 * $n), $num(4 + 3 * $n), $num(5 + 3 * $n)] : [0.0, 0.0, 1.0];
                $d = $num(2);
                $this->addCut($e, ['t' => 'loft', 'kind' => 'prism', 'contours' => Polyline::decode($this->points($a, 3, $n, true), $resol), 'dir' => $dir,
                    's0' => $d == 0.0 ? null : $d, 's1' => null]);
                return;
            case 'CUTFORM':
                $this->cutForm($e);
                return;
            case 'CUTSHAPE':
                // U (x > 0) or L (x < 0) shaped cut, infinite in y and +z; x = 0: like CUTPLANE (selfGDL CUTSHAPE)
                $this->addCut($e, ['t' => 'shape', 'x' => $num(0)]);
                return;
            case 'TEXT':
                // TEXT d, 0, expression: letters as prisms of thickness d in the x-y plane; height from
                // DEFINE STYLE in millimetres = metres / 1000 (selfGDL TEXT). Outlines are made in the browser.
                $style = $this->styles[strtoupper((string) ($e['attrs']['style'] ?? ''))] ?? ['font' => 'Arial', 'size' => 2.5, 'anchor' => 1, 'face' => 0];
                $value = $a[2] ?? '';
                $text = is_string($value) ? $value : Values::outputNumber((float) $value);
                if ($text !== '') {
                    $this->body($e, ['t' => 'text3d', 'text' => $text, 'd' => $num(0), 'size' => $style['size'] / 1000,
                        'font' => $style['font'], 'anchor' => $style['anchor'], 'face' => $style['face']]);
                }
                return;
            case 'PICTURE':
                // PICTURE expression, a, b, mask: image (library name or index) on an a × b rectangle in the x-y plane
                if ($num(1) > 0 && $num(2) > 0) {
                    $this->body($e, ['t' => 'picture', 'image' => (string) \GdlWeb\Gdl\PictureRef::qualify(is_string($a[0] ?? null) ? $a[0] : (string) (int) $num(0), (string) $e['script']),
                        'a' => $num(1), 'b' => $num(2)]);
                }
                return;
            case 'WALLHOLE':
                // n, status, x, y, mask … [, dx, dy, dz]: endless tube along z (or the given direction) through
                // the wall the opening sits in — not through the object (GDL Reference WALLHOLE)
                $n = (int) $num(0);
                $dir = count($a) >= 2 + 3 * $n + 3 ? [$num(2 + 3 * $n), $num(3 + 3 * $n), $num(4 + 3 * $n)] : [0.0, 0.0, 1.0];
                $this->wallCuts[] = ['t' => 'loft', 'kind' => 'prism', 'contours' => Polyline::decode($this->points($a, 2, $n, true), $resol),
                    'dir' => $dir, 's0' => null, 's1' => null, 'm' => $this->round($e['m'])];
                return;
            case 'WALLNICHE':
                // same syntax as CUTFORM (selfGDL/Reference WALLNICHE); status 32 has no "keep" meaning here
                $niche = $this->formCut($e);
                unset($niche['op']);
                $this->wallCuts[] = $niche + ['m' => $this->round($e['m'])];
                return;
            case 'HOTLINE':
            case 'HOTARC':
                return; // snap lines/arcs: no visible geometry
            case 'CUTEND':
                array_pop($this->cutStack);
                return;
            case 'HOTSPOT':
                $this->hotspots[] = Hotspot::describe(array_slice(Matrix::apply($m, $num(0), $num(1), $num(2)), 0, 3), $e, 5);
                return;
            case 'BODY':
                $this->flushPrimitives(); // primitives VERT/EDGE/PGON → one body
                return;
            case 'BASE':
                $this->flushPrimitives(); // restart of the primitive numbering
                return;

            // ---- planar shapes: faces in the x-y plane (ARC/CIRCLE: sector/disc in shaded views)
            case 'RECT':
                $this->face($e, [[0, 0, 0], [$num(0), 0, 0], [$num(0), $num(1), 0], [0, $num(1), 0]]);
                return;
            case 'POLY':
                $this->faceContours($e, Polyline::decode($this->points($a, 1, (int) $num(0), false), $resol));
                return;
            case 'POLY_':
                $this->faceContours($e, Polyline::decode($this->points($a, 1, (int) $num(0), true), $resol));
                return;
            case 'CIRCLE':
                $this->faceContours($e, [self::arcPoints(0, 0, $num(0), 0, 360, $resol, false)]);
                return;
            case 'ARC':
                $this->faceContours($e, [array_merge([[0.0, 0.0]], self::arcPoints(0, 0, $num(0), $num(1), $num(2), $resol, true))]);
                return;
            case 'PLANE':
            case 'PLANE_':
                $n = (int) $num(0);
                $stride = $e['cmd'] === 'PLANE_' ? 4 : 3;
                $pts = [];
                for ($i = 0; $i < $n; $i++) {
                    $o = 1 + $i * $stride;
                    if (isset($a[$o + 2])) {
                        $pts[] = [(float) $a[$o], (float) $a[$o + 1], (float) $a[$o + 2]];
                    }
                }
                $this->face($e, $pts);
                return;
            case 'LIN_':
                $this->lines($e, [[$num(0), $num(1), $num(2)], [$num(3), $num(4), $num(5)]]);
                return;

            // ---- primitives
            case 'VERT':
            case 'TEVE':
                $this->prim['v'][] = array_slice(Matrix::apply($m, $num(0), $num(1), $num(2)), 0, 3);
                $this->prim['last'] = $e;
                return;
            case 'EDGE':
                $this->prim['e'][] = [(int) $num(0), (int) $num(1)];
                return;
            case 'PGON':
                $this->prim['p'][] = array_map('intval', array_slice($a, 3, (int) $num(0)));
                $this->prim['last'] = $e;
                return;
            case 'PIPG':
                $this->prim['p'][] = array_map('intval', array_slice($a, 7, (int) $num(4)));
                $this->prim['last'] = $e;
                return;
            case 'VECT':
            case 'COOR':
                return; // normals are recalculated; texture mapping projection not used

            // ---- bodies
            case 'SLAB':
            case 'SLAB_':
            case 'CSLAB_':
                $off = $e['cmd'] === 'CSLAB_' ? 3 : 0;
                $this->slab($e, (int) $num($off), $num($off + 1), $a, $off + 2, $e['cmd'] !== 'SLAB', $resol, $off === 3 ? [$a[0] ?? 0.0, $a[1] ?? 0.0, $a[2] ?? 0.0] : null);
                return;
            case 'ELBOW':
                $this->elbow($e, $num(0), $num(1), $num(2), $resol);
                return;
            case 'PYRAMID':
                // PYRAMID n, h, mask, x, y, s …: base polyline in the x-y plane, peak at (0, 0, h);
                // mask +1 = base surface present (Reference / selfGDL PYRAMID)
                $this->pyramid($e, Polyline::decode($this->points($a, 3, (int) $num(0), true), $resol), $num(1), ((int) $num(2) & 1) === 1);
                return;
            case 'CSGOP':
                // ADDGROUP / SUBGROUP / ISECTGROUP: operands as body lists, placed by $m
                $operand = function (array $list) use ($m): array {
                    $sub = new self($this->attributes, $this->styles);
                    foreach ($list as $el) {
                        $el['m'] = Matrix::multiply($m, $el['m']);
                        $sub->add($el);
                    }
                    $sub->flushPrimitives();
                    $this->materials += $sub->materials;
                    foreach ($sub->unsupported as $cmd => $n) {
                        $this->unsupported[$cmd] = ($this->unsupported[$cmd] ?? 0) + $n; // also report what a group could not draw
                        $this->unsupportedAt[$cmd] ??= $sub->unsupportedAt[$cmd];
                    }
                    // cuts inside a group (e.g. sloped CUTPLANEs on tall prisms) act on its bodies: the
                    // sub-scene's cut volumes join this scene's list, the references are shifted
                    $offset = count($this->cuts);
                    array_push($this->cuts, ...$sub->cuts);

                    return array_map(fn (array $b): array => self::shiftCuts($b, $offset), $sub->bodies);
                };
                $csg = ['t' => 'csg', 'op' => (string) ($a[0] ?? 'add'), 'a' => $operand($e['a']), 'b' => $operand($e['b']),
                    'm' => self::IDENTITY, 'mat' => '', 'pen' => 1, 'src' => [(string) ($e['script'] ?? ''), (int) $e['line']]];
                if (isset($e['v'])) {
                    // SWEEPGROUP: the vector placed like the bodies (direction only)
                    $v = $e['v'];
                    $csg['v'] = [$m[0] * $v[0] + $m[1] * $v[1] + $m[2] * $v[2], $m[4] * $v[0] + $m[5] * $v[1] + $m[6] * $v[2], $m[8] * $v[0] + $m[9] * $v[1] + $m[10] * $v[2]];
                    $csg['method'] = (int) ($e['method'] ?? 0);
                }
                if ($this->cutStack !== []) {
                    $csg['cuts'] = $this->cutStack; // CUTPLANE … PLACEGROUP … CUTEND cuts the placed result
                }
                $this->bodies[] = $csg;
                return;
        }
        // 2D commands draw only in the floor plan; in the 3D script AC27 skips them without a message
        // (measured with -checkall: HOTSPOT2, LINE2, POLY2 in Script_3D)
        if (Scene2D::isPlanCommand($e['cmd'])) {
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

    /** Cut references of a body (and of the operands of a group operation) moved by $offset. */
    private static function shiftCuts(array $b, int $offset): array
    {
        if (isset($b['cuts'])) {
            $b['cuts'] = array_map(fn (int $i) => $i + $offset, $b['cuts']);
        }
        if ($b['t'] === 'csg') {
            $b['a'] = array_map(fn ($x) => self::shiftCuts($x, $offset), $b['a']);
            $b['b'] = array_map(fn ($x) => self::shiftCuts($x, $offset), $b['b']);
        }

        return $b;
    }

    /**
     * CPRISM_{2} top, bottom, side, n, h, x, y, alpha, s, mat …
     * CPRISM_{3}/{4} top, bottom, side, mask, n, h, x, y, alpha, s, mat … (selfGDL / Reference 28):
     * side faces lean by alpha (one angle per contour, taken from its first point); side material
     * of the first point.
     */
    private function cprismVariant(array $e, int $resol): void
    {
        $a = $e['args'];
        $off = $e['suffix'] === 2 ? 3 : 4;
        $n = (int) ($a[$off] ?? 0);
        $h = (float) ($a[$off + 1] ?? 0);
        $raw = [];
        $alphas = [];
        $newContour = true;
        for ($i = 0; $i < $n; $i++) {
            $o = $off + 2 + 5 * $i;
            if (!isset($a[$o + 3])) {
                break;
            }
            $status = (float) $a[$o + 3];
            $raw[] = [(float) $a[$o], (float) $a[$o + 1], $status];
            if ($newContour) {
                $alphas[] = (float) $a[$o + 2];
            }
            $newContour = $status == -1.0;
        }
        $contours = Polyline::decode($raw, $resol);
        if ($contours === []) {
            return;
        }
        $sideMat = $a[$off + 6] ?? ($a[2] ?? 0.0); // material of the first edge
        $this->mesh($e, Shapes::taperedPrism($contours, $h, count($alphas) === count($contours) ? $alphas : [$alphas[0] ?? 0.0]), true,
            [$a[0] ?? 0.0, $a[1] ?? 0.0, $sideMat]);
    }

    /**
     * SPRISM_{2} / {3} / {4} (selfGDL): top and bottom both sloped — each with reference line, height and
     * angle — and a material per side face: x, y, status, material per point, the material belongs to the
     * segment after the point. {3} / {4} add a mask after the materials (edge clean-up, smoothing: no
     * effect on the shape); {4} allows materials defined in the script (no difference here).
     */
    private function sprismVariant(array $e, int $resol): void
    {
        $a = $e['args'];
        $num = fn (int $i): float => (float) ($a[$i] ?? 0);
        $o = $e['suffix'] === 2 ? 3 : 4; // position of n
        $n = (int) $num($o);
        $top = Shapes::slopedPlane($num($o + 1), $num($o + 2), $num($o + 3), $num($o + 4), $num($o + 5), $num($o + 6));
        $bottom = Shapes::slopedPlane($num($o + 7), $num($o + 8), $num($o + 9), $num($o + 10), $num($o + 11), $num($o + 12));
        $from = $o + 13;
        $raw = [];
        $mats = [];
        for ($i = 0; $i < $n && isset($a[$from + 4 * $i + 2]); $i++) {
            $raw[] = [$num($from + 4 * $i), $num($from + 4 * $i + 1), $num($from + 4 * $i + 2)];
            $mats[] = $a[$from + 4 * $i + 3] ?? ($a[2] ?? 0.0);
        }
        $contours = Polyline::decode($raw, $resol, $src);
        if ($contours === []) {
            return;
        }
        $tris = Shapes::prism($contours, $top, $bottom, $roles);
        $this->meshPerTriangle($e, $tris, $roles, fn ($r) => match (true) {
            $r === 'T' => $a[0] ?? 0.0,
            $r === 'B' => $a[1] ?? 0.0,
            default => $mats[$src[$r[0]][($r[1] + 1) % count($contours[$r[0]])]] ?? ($a[2] ?? 0.0),
        });
    }

    /**
     * REVOLVE{2} (selfGDL): n, start, angle, mask, side material, then x, y, status, material per point;
     * {3} / {4} / {5}: n, start, angle, snap1, snap2, mask, side material, points. The profile is closed
     * (holes allowed), there are no base / top faces; mask 4 / 8 = side face at the start / end angle.
     * Material per point: the surface made by the segment after it. Snap angles (vertices exactly on the
     * circle at given angles, only visible at a low resolution) are not followed: the steps start at the
     * start angle — ASSUMPTION. Mask bits for edges and smoothing have no effect on the shape.
     */
    private function revolveVariant(array $e, int $resol): void
    {
        $a = $e['args'];
        $num = fn (int $i): float => (float) ($a[$i] ?? 0);
        $n = (int) $num(0);
        $long = $e['suffix'] >= 3;
        $mask = (int) $num($long ? 5 : 3);
        $side = $a[$long ? 6 : 4] ?? 0.0;
        $from = $long ? 7 : 5;
        $raw = [];
        $mats = [];
        for ($i = 0; $i < $n && isset($a[$from + 4 * $i + 2]); $i++) {
            $raw[] = [$num($from + 4 * $i), abs($num($from + 4 * $i + 1)), $num($from + 4 * $i + 2)];
            $mats[] = $a[$from + 4 * $i + 3] ?? $side;
        }
        $contours = Polyline::decode($raw, $resol, $src);
        if ($contours === []) {
            return;
        }
        $angle = $num(2);
        $tris = Shapes::revolved($contours, $num(1), $angle, $resol, ($mask & 4) === 4, ($mask & 8) === 8, $roles);
        $closed = abs($angle) >= 360 - 1e-9 || ($mask & 12) === 12;
        $this->meshPerTriangle($e, $tris, $roles, fn ($r) => is_array($r)
            ? ($mats[$src[$r[0]][($r[1] + 1) % count($contours[$r[0]])]] ?? $side)
            : $side, $closed);
    }

    /**
     * EXTRUDEDSHELL / REVOLVEDSHELL / REVOLVEDSHELLANGULAR (+ {2}/{3}: status after n — edge visibility, no
     * effect on the shape). Materials: top/bottom faces of the extrusion topMat/bottomMat, all other faces
     * sideMat_1 — ASSUMPTION, the four side materials were not measured. Shape rules: Geometry\Shells.
     */
    private function shell(array $e, int $resol): void
    {
        $a = $e['args'];
        $num = fn (int $i): float => (float) ($a[$i] ?? 0);
        $kind = $e['cmd'];
        $n = (int) $num(7);
        $o = 7 + (($e['suffix'] ?? 0) >= 2 ? 1 : 0); // offset, thickness, flipped, trimmingBody follow
        $offset = max(0.0, $num($o + 1));
        $thick = max(0.0, $num($o + 2));
        $sign = (int) $num($o + 3) === 1 ? -1.0 : 1.0;
        $trim = (int) $num($o + 4) === 1;
        $from = $o + 5;
        $planes = null;
        $turn = null;
        if ($kind === 'EXTRUDEDSHELL') {
            $planes = array_map($num, range($from, $from + 11));
            $from += 12;
        } else {
            $turn = [$num($from), $num($from + 1)];
            $from += 2;
            if ($kind === 'REVOLVEDSHELLANGULAR') {
                $turn[] = (int) $num($from);
                $turn[] = (int) $num($from + 1);
                $from += 2;
            }
        }
        $tran = array_map($num, range($from, $from + 11));
        $from += 12;
        if ($n < 2) {
            return;
        }
        // x, y, s per point; REVOLVEDSHELLANGULAR{3} also a material (selfGDL) — told apart by the count
        $stride = (count($a) - $from) >= 4 * $n ? 4 : 3;
        $raw = [];
        for ($i = 0; $i < $n && isset($a[$from + $stride * $i + 1]); $i++) {
            $raw[] = [$num($from + $stride * $i), $num($from + $stride * $i + 1), $num($from + $stride * $i + 2)];
        }
        $profile = Polyline::decode($raw, $resol, open: true)[0] ?? [];
        if (count($profile) < 2) {
            return;
        }
        $d1 = $sign * $offset;
        $d2 = $sign * ($offset + $thick);
        $contour = $trim ? Shells::ccw(Shells::clean($profile)) : Shells::band($profile, $d1, $d2);
        $side = $a[2] ?? 0.0;
        if ($kind === 'EXTRUDEDSHELL') {
            if (count($contour) < 3) {
                // no volume (trimming body of a straight line, thickness 0): the extruded polyline as a face
                $this->shellFace($e, $profile, $planes, $tran);
                return;
            }
            // the planes fall left of their reference line for angle > 0 (measured): SPRISM_ sense negated
            $top = Shapes::slopedPlane($planes[0], $planes[1], $planes[2], $planes[3], $planes[4], -$planes[5]);
            $bottom = Shapes::slopedPlane($planes[6], $planes[7], $planes[8], $planes[9], $planes[10], -$planes[11]);
            $tris = Shapes::prism([$contour], $top, $bottom, $roles);
            $this->meshPerTriangle($e, Shells::transform($tris, $tran), $roles, fn ($r) => match ($r) {
                'T' => $a[0] ?? 0.0, 'B' => $a[1] ?? 0.0, default => $side,
            });
            return;
        }
        [$start, $alpha] = [$turn[0], $turn[1]];
        if ($kind === 'REVOLVEDSHELLANGULAR') {
            $tris = Shells::angular($profile, $d1, $d2, $trim, $start, $alpha, $turn[2], $turn[3]);
        } else {
            if (count($contour) < 3) {
                return;
            }
            if ($alpha < 0) {
                [$start, $alpha] = [$start + $alpha, -$alpha];
            }
            $tris = Shapes::revolved([$contour], $start, min(360.0, $alpha), $resol, true, true);
        }
        $this->meshPerTriangle($e, Shells::transform($tris, $tran), array_fill(0, count($tris), 'S'), fn ($r) => $side);
    }

    /** Extruded polyline without thickness: one face per segment between the bottom and top plane. */
    private function shellFace(array $e, array $profile, array $planes, array $tran): void
    {
        $top = Shapes::slopedPlane($planes[0], $planes[1], $planes[2], $planes[3], $planes[4], -$planes[5]);
        $bottom = Shapes::slopedPlane($planes[6], $planes[7], $planes[8], $planes[9], $planes[10], -$planes[11]);
        $tris = [];
        for ($i = 0; $i + 1 < count($profile); $i++) {
            [$x1, $y1] = $profile[$i];
            [$x2, $y2] = $profile[$i + 1];
            $b1 = [$x1, $y1, $bottom($x1, $y1)];
            $b2 = [$x2, $y2, $bottom($x2, $y2)];
            $t1 = [$x1, $y1, $top($x1, $y1)];
            $t2 = [$x2, $y2, $top($x2, $y2)];
            array_push($tris, [$b1, $b2, $t2], [$b1, $t2, $t1]);
        }
        $this->mesh($e, Shells::transform($tris, $tran), false);
    }

    private function mass(array $e, array $a, callable $num, int $resol): void
    {
        $n = (int) $num(3);
        $m = (int) $num(4);
        $mask = (int) $num(5);
        $h = $num(6);
        $node = fn (int $i): array => [$num(7 + 4 * $i), $num(8 + 4 * $i), $num(9 + 4 * $i), $num(10 + 4 * $i)];
        $outline = array_map($node, range(0, max(0, $n - 1)));
        // the closing point repeats the first one (status -1)
        $last = end($outline);
        if (count($outline) > 3 && abs($last[0] - $outline[0][0]) < 1e-9 && abs($last[1] - $outline[0][1]) < 1e-9) {
            array_pop($outline);
        }
        $contours = Polyline::decode(array_map(fn ($q) => [$q[0], $q[1], $q[3] < 0 ? 15.0 : $q[3]], $outline), $resol);
        if ($contours === [] || count($contours[0]) < 3) {
            return;
        }
        // heights of the outline points: the node they meet, between nodes (arcs) along the way
        $ring = $contours[0];
        $zOf = [];
        foreach ($ring as $k => $q) {
            foreach ($outline as $o) {
                if (abs($o[0] - $q[0]) < 1e-7 && abs($o[1] - $q[1]) < 1e-7) {
                    $zOf[$k] = $o[2];
                    break;
                }
            }
        }
        $known = array_keys($zOf);
        $cnt = count($ring);
        foreach ($ring as $k => $q) {
            if (isset($zOf[$k]) || $known === []) {
                continue;
            }
            $prev = $k;
            while (!isset($zOf[$prev])) {
                $prev = ($prev - 1 + $cnt) % $cnt;
            }
            $next = $k;
            while (!isset($zOf[$next])) {
                $next = ($next + 1) % $cnt;
            }
            $span = ($next - $prev + $cnt) % $cnt ?: $cnt;
            $zOf[$k] = $zOf[$prev] + ($zOf[$next] - $zOf[$prev]) * (($k - $prev + $cnt) % $cnt) / $span;
        }
        $pts = array_map(fn ($q, $k) => [$q[0], $q[1], $zOf[$k] ?? 0.0], $ring, array_keys($ring));
        $outlineIdx = range(0, $cnt - 1);
        // ridges: polylines of the m further nodes, each ended by status -1
        $edges = [];
        $prevIdx = null;
        for ($i = 0; $i < $m; $i++) {
            $q = $node($n + $i);
            $idx = null;
            foreach ($pts as $k => $p) {
                if (abs($p[0] - $q[0]) < 1e-7 && abs($p[1] - $q[1]) < 1e-7) {
                    $idx = $k;
                    break;
                }
            }
            if ($idx === null) {
                $idx = count($pts);
                $pts[] = [$q[0], $q[1], $q[2]];
            }
            if ($prevIdx !== null) {
                $edges[] = [$prevIdx, $idx];
            }
            $prevIdx = $q[3] < 0 ? null : $idx;
        }
        $tris = [];
        $roles = [];
        foreach (Cdt::triangulate(array_map(fn ($p) => [$p[0], $p[1]], $pts), $outlineIdx, $edges) as $t) {
            $tris[] = [$pts[$t[0]], $pts[$t[1]], $pts[$t[2]]];
            $roles[] = 'T';
        }
        if ($mask & 1) {
            foreach (Triangulate::polygon2d($ring) as $t) {
                $tris[] = [[$t[0][0], $t[0][1], $h], [$t[2][0], $t[2][1], $h], [$t[1][0], $t[1][1], $h]];
                $roles[] = 'B';
            }
        }
        if ($mask & 4) {
            $cw = Triangulate::area($ring) < 0;
            for ($k = 0; $k < $cnt; $k++) {
                $t1 = $pts[$k];
                $t2 = $pts[($k + 1) % $cnt];
                if ($cw) { // top and bottom always turn the same way, the sides follow the outline as given
                    [$t1, $t2] = [$t2, $t1];
                }
                array_push($tris, [[$t1[0], $t1[1], $h], [$t2[0], $t2[1], $h], $t2], [[$t1[0], $t1[1], $h], $t2, $t1]);
                array_push($roles, 'S', 'S');
            }
        }
        $this->meshPerTriangle($e, $tris, $roles, fn ($r) => match ($r) {
            'T' => $a[0] ?? 0.0,
            'B' => $a[1] ?? 0.0,
            default => $a[2] ?? 0.0,
        }, ($mask & 5) === 5);
    }

    /**
     * Mesh with a material per triangle: refOf(role) gives the material reference (index or name; 0 = the
     * current material) of each triangle; the body carries the distinct materials (mats) and per triangle
     * the position in that list (triMat).
     */
    private function meshPerTriangle(array $e, array $tris, array $roles, callable $refOf, bool $closed = true): void
    {
        if ($tris === []) {
            return;
        }
        $refs = [];
        $triRef = [];
        foreach ($roles as $r) {
            $ref = $refOf($r);
            $key = is_string($ref) ? "s:$ref" : 'n:' . (float) $ref;
            if (!isset($refs[$key])) {
                $refs[$key] = [count($refs), $ref];
            }
            $triRef[] = $refs[$key][0];
        }
        $this->body($e, ['t' => 'mesh', 'pos' => self::flat($tris), 'closed' => $closed,
            'faceRefs' => array_column(array_values($refs), 1), 'triRef' => $triRef]);
    }

    /** Triangle mesh body (closed = solid, otherwise both sides are drawn). */
    private function mesh(array $e, array $tris, bool $closed, ?array $faceRefs = null): void
    {
        if ($tris !== []) {
            $this->body($e, ['t' => 'mesh', 'pos' => self::flat($tris), 'closed' => $closed] + ($faceRefs !== null ? ['faceRefs' => $faceRefs] : []));
        }
    }

    private static function roundRings(array $rings): array
    {
        return array_map(fn ($r) => array_map(fn ($p) => array_map(fn ($v) => round($v, 9), $p), $r), $rings);
    }

    /** Face from one planar 3D outline (local coordinates). */
    private function face(array $e, array $pts): void
    {
        $tris = Triangulate::polygon3d($pts);
        if ($tris !== []) {
            $this->body($e, ['t' => 'mesh', 'pos' => self::flat($tris)]);
        }
    }

    /** Face in the x-y plane from decoded contours (first = outline, further = holes). */
    private function faceContours(array $e, array $contours): void
    {
        if ($contours === []) {
            return;
        }
        $tris = Triangulate::polygon2d($contours[0], array_slice($contours, 1));
        if ($tris !== []) {
            $this->body($e, ['t' => 'mesh', 'pos' => self::flat(array_map(fn ($t) => array_map(fn ($q) => [$q[0], $q[1], 0.0], $t), $tris))]);
        }
    }

    /** 3D lines (LIN_) in the current pen colour. */
    private function lines(array $e, array $pts): void
    {
        $pen = $this->attributes->pen((int) round((float) ($e['attrs']['pen'] ?? 1)));
        $c = $pen['color'] ?? [0, 0, 0];
        $this->body($e, ['t' => 'lines', 'pos' => self::flat([$pts]), 'color' => sprintf('#%02x%02x%02x', (int) round($c[0] * 255), (int) round($c[1] * 255), (int) round($c[2] * 255))]);
    }

    /** @return list<array{0: float, 1: float}> */
    private static function arcPoints(float $cx, float $cy, float $r, float $a0, float $a1, int $resol, bool $open): array
    {
        $sweep = $a1 - $a0;
        if ($sweep <= 0) {
            $sweep += 360;
        }
        $steps = max(3, (int) ceil($resol * $sweep / 360));
        $out = [];
        for ($k = 0; $k <= ($open ? $steps : $steps - 1); $k++) {
            $t = deg2rad($a0 + $sweep * $k / $steps);
            $out[] = [$cx + $r * cos($t), $cy + $r * sin($t)];
        }

        return $out;
    }

    /** VERT/EDGE/PGON of the current body → one mesh in world coordinates. */
    private function flushPrimitives(): void
    {
        ['v' => $v, 'e' => $edges, 'p' => $pgons, 'last' => $last] = $this->prim;
        $this->prim = ['v' => [], 'e' => [], 'p' => [], 'last' => null];
        if ($pgons === [] || $last === null) {
            return;
        }
        $tris = [];
        foreach ($pgons as $list) {
            // loops separated by 0; first loop = outline, further = holes
            $loops = [[]];
            foreach ($list as $k) {
                if ($k === 0) {
                    if ($loops[count($loops) - 1] !== []) {
                        $loops[] = [];
                    }
                    continue;
                }
                $edge = $edges[abs($k) - 1] ?? null;
                if ($edge === null) {
                    continue;
                }
                $vi = $k > 0 ? $edge[0] : $edge[1];
                if (isset($v[$vi - 1])) {
                    $loops[count($loops) - 1][] = $v[$vi - 1];
                }
            }
            $loops = array_values(array_filter($loops, fn ($l) => count($l) >= 3));
            if ($loops !== []) {
                array_push($tris, ...Triangulate::polygon3d($loops[0], array_slice($loops, 1)));
            }
        }
        if ($tris !== []) {
            $this->body($last, ['t' => 'mesh', 'pos' => self::flat($tris)], self::IDENTITY);
        }
    }

    /**
     * SLAB / SLAB_ / CSLAB_: polygon (x, y, z) on an inclined plane, side faces vertical,
     * second base h above (selfGDL/Reference SLAB).
     */
    private function slab(array $e, int $n, float $h, array $a, int $from, bool $withStatus, int $resol, ?array $faceRefs = null): void
    {
        $stride = $withStatus ? 4 : 3;
        $p3 = [];
        $p2 = [];
        for ($i = 0; $i < $n; $i++) {
            $o = $from + $i * $stride;
            if (!isset($a[$o + 2])) {
                break;
            }
            $p3[] = [(float) $a[$o], (float) $a[$o + 1], (float) $a[$o + 2]];
            $p2[] = [(float) $a[$o], (float) $a[$o + 1], $withStatus ? (float) ($a[$o + 3] ?? 15) : 15.0];
        }
        if (count($p3) < 3) {
            return;
        }
        // plane z = ax + by + c through the first three non-collinear points
        $plane = self::planeOf($p3);
        $contours = Polyline::decode($p2, $resol);
        if ($contours === [] || $plane === null) {
            return;
        }
        $z = fn (array $q) => $plane[0] * $q[0] + $plane[1] * $q[1] + $plane[2];
        $tris = Shapes::prism($contours, fn (float $x, float $y): float => $z([$x, $y]) + $h, fn (float $x, float $y): float => $z([$x, $y]));
        $this->body($e, ['t' => 'mesh', 'pos' => self::flat($tris), 'closed' => true] + ($faceRefs !== null ? ['faceRefs' => $faceRefs] : []));
    }

    /** @return array{0: float, 1: float, 2: float}|null */
    private static function planeOf(array $p): ?array
    {
        $n = count($p);
        for ($i = 0; $i < $n - 2; $i++) {
            [$x1, $y1, $z1] = $p[$i];
            [$x2, $y2, $z2] = $p[$i + 1];
            [$x3, $y3, $z3] = $p[$i + 2];
            $det = ($x2 - $x1) * ($y3 - $y1) - ($x3 - $x1) * ($y2 - $y1);
            if (abs($det) > 1e-12) {
                $a = (($z2 - $z1) * ($y3 - $y1) - ($z3 - $z1) * ($y2 - $y1)) / $det;
                $b = (($x2 - $x1) * ($z3 - $z1) - ($x3 - $x1) * ($z2 - $z1)) / $det;

                return [$a, $b, $z1 - $a * $x1 - $b * $y1];
            }
        }

        return null;
    }

    /**
     * ELBOW r1, alpha, r2: ring segment, start at the origin, axis in the x-z plane, centre of the
     * ring at (r1, 0, 0) (selfGDL ELBOW); end faces radial.
     */
    private function elbow(array $e, float $r1, float $alpha, float $r2, int $resol): void
    {
        if ($r2 <= 0 || $r1 <= 0 || $alpha == 0.0) {
            return;
        }
        $steps = max(2, (int) ceil($resol * abs($alpha) / 360));
        $seg = max(6, $resol);
        $ring = function (float $t) use ($r1, $r2, $seg): array {
            $th = deg2rad($t);
            // centre line point and frame: tangent (sin, 0, cos), radial (−cos, 0, sin) towards outside
            $cx = $r1 - $r1 * cos($th);
            $cz = $r1 * sin($th);
            $nx = -cos($th);
            $nz = sin($th);
            $pts = [];
            for ($k = 0; $k < $seg; $k++) {
                $phi = 2 * M_PI * $k / $seg;
                $pts[] = [$cx + $r2 * cos($phi) * $nx, $r2 * sin($phi), $cz + $r2 * cos($phi) * $nz];
            }

            return $pts;
        };
        $rings = [];
        for ($i = 0; $i <= $steps; $i++) {
            $rings[] = $ring($alpha * $i / $steps);
        }
        $tris = [];
        for ($i = 0; $i < $steps; $i++) {
            for ($k = 0; $k < $seg; $k++) {
                $a0 = $rings[$i][$k];
                $b0 = $rings[$i][($k + 1) % $seg];
                $a1 = $rings[$i + 1][$k];
                $b1 = $rings[$i + 1][($k + 1) % $seg];
                $tris[] = [$a0, $a1, $b1];
                $tris[] = [$a0, $b1, $b0];
            }
        }
        foreach ([0, $steps] as $end) {
            $c = $rings[$end];
            for ($k = 1; $k < $seg - 1; $k++) {
                $tris[] = $end === 0 ? [$c[0], $c[$k], $c[$k + 1]] : [$c[0], $c[$k + 1], $c[$k]];
            }
        }
        $this->body($e, ['t' => 'mesh', 'pos' => self::flat($tris), 'closed' => true]);
    }

    private function pyramid(array $e, array $contours, float $h, bool $base): void
    {
        if ($contours === [] || $h == 0.0) {
            return;
        }
        $c = $contours[0];
        $n = count($c);
        $apex = [0.0, 0.0, $h];
        $tris = [];
        for ($i = 0; $i < $n; $i++) {
            $p = $c[$i];
            $q = $c[($i + 1) % $n];
            $tris[] = [[$p[0], $p[1], 0.0], [$q[0], $q[1], 0.0], $apex];
        }
        if ($base) {
            // polygon2d() always turns counter-clockwise, the sides follow the points as given
            $ccw = Triangulate::area($c) > 0;
            foreach (Triangulate::polygon2d($c) as $t) {
                $tris[] = array_map(fn ($v) => [$v[0], $v[1], 0.0], $ccw ? [$t[0], $t[2], $t[1]] : $t);
            }
        }
        // closed solid with base (orientation fixed in the viewer), otherwise an open shell
        $this->body($e, ['t' => 'mesh', 'pos' => self::flat($tris), 'closed' => $base]);
    }

    /** @param list<list<array{0: float, 1: float, 2: float}>> $tris */
    private static function flat(array $tris): array
    {
        $out = [];
        foreach ($tris as $t) {
            foreach ($t as $p) {
                $out[] = round((float) $p[0], 6);
                $out[] = round((float) $p[1], 6);
                $out[] = round((float) $p[2], 6);
            }
        }

        return $out;
    }

    private function extrusion(array $e, float $h, array $points, int $resol, ?array $faceRefs = null): void
    {
        $contours = Polyline::decode($points, $resol);
        if ($contours !== []) {
            $this->body($e, ['t' => 'extrude', 'contours' => $contours, 'd' => [0.0, 0.0, $h]] + ($faceRefs !== null ? ['faceRefs' => $faceRefs] : []));
        }
    }

    /** @return list<array{0: float, 1: float, 2: float}> */
    private function points(array $a, int $from, int $n, bool $withStatus): array
    {
        $stride = $withStatus ? 3 : 2;
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $o = $from + $i * $stride;
            if (!isset($a[$o], $a[$o + 1])) {
                break;
            }
            $out[] = [(float) $a[$o], (float) $a[$o + 1], $withStatus ? (float) ($a[$o + 2] ?? 15) : 15.0];
        }

        return $out;
    }

    private function body(array $e, array $shape, ?array $m = null): void
    {
        $attrs = $e['attrs'];
        $bm = $attrs['buildingMaterial'] ?? 0.0;
        $shape['m'] = $this->round($m ?? $e['m']);
        $shape['mat'] = (!empty($attrs['surfaceFromBm']) && $bm !== 0.0 && $bm !== '')
            ? $this->materialKey('bm', $bm)
            : $this->materialKey('m', $attrs['material'] ?? 0.0);
        // CPRISM_ & co.: own materials for top, bottom and sides (0 = current material — assumption)
        if (isset($shape['faceRefs'])) {
            $shape['mats'] = array_map(fn ($r) => ($r === 0.0 || $r === '' || $r === null) ? $shape['mat'] : $this->materialKey('m', $r), $shape['faceRefs']);
            unset($shape['faceRefs']);
            if (array_unique($shape['mats']) === [$shape['mat']]) {
                unset($shape['mats'], $shape['triRef']); // all faces like the body
            } elseif (isset($shape['triRef'])) {
                $shape['triMat'] = $shape['triRef']; // material per triangle (index into mats)
                unset($shape['triRef']);
            }
        }
        $cut = $this->cutSurfaceKey($bm);
        if ($cut !== null) {
            $shape['cut'] = $cut;
        }
        $shape['pen'] = $attrs['pen'] ?? 1;
        if ($this->cutStack !== []) {
            $shape['cuts'] = $this->cutStack;
        }
        // source: script ("3d", "master", "Makro <name>: 3d") and line — ModelService passes it on only
        // for open sources (click on a body jumps to its line in VS Code)
        $shape['src'] = [(string) ($e['script'] ?? ''), (int) $e['line']];
        $this->bodies[] = $shape;
    }

    /**
     * CUTPLANE (selfGDL "CUTPLANE"): 0 args → remove z > 0; 1 arg (or CUTPLANE{2}) → rotated
     * about x by the angle; 2 args → vertical plane through (x,0,0),(0,y,0), removes the side
     * away from the z axis; 3–5 args → plane through the axis points, side 0 removes the side
     * without the origin, side 1 the side with it.
     */
    private function cutPlane(array $e): void
    {
        $a = array_map('floatval', array_filter($e['args'], 'is_float'));
        $n = count($e['args']);
        if ($e['suffix'] === 2 || $n === 1) {
            $n = 1;
        }
        $local = null; // [point, normal pointing into the removed half]
        if ($n === 0) {
            $local = [[0.0, 0.0, 0.0], [0.0, 0.0, 1.0]];
        } elseif ($n === 1) {
            $rad = deg2rad($a[0] ?? 0.0);
            $local = [[0.0, 0.0, 0.0], [0.0, -sin($rad), cos($rad)]]; // ROTX angle applied to +z
        } else {
            [$x, $y] = [$a[0] ?? 0.0, $a[1] ?? 0.0];
            $z = $n >= 3 ? ($a[2] ?? 0.0) : 0.0;
            $side = $n >= 4 ? (int) ($a[3] ?? 0) : 0;
            if ($n === 2) {
                if ($x == 0.0 || $y == 0.0) {
                    return; // "Ist eine Ordinate 0, wird keine Schnittebene erzeugt"
                }
                $normal = [1 / $x, 1 / $y, 0.0];
                $local = [[$x, 0.0, 0.0], $normal];
            } else {
                $zeros = (int) ($x == 0.0) + (int) ($y == 0.0) + (int) ($z == 0.0);
                if ($zeros >= 2) {
                    return;
                }
                if ($zeros === 1) {
                    // axis plane of the two non-zero axes; removes the positive side of the zero axis
                    $normal = [(float) ($x == 0.0), (float) ($y == 0.0), (float) ($z == 0.0)];
                    $local = [[0.0, 0.0, 0.0], $normal];
                } else {
                    $normal = [1 / $x, 1 / $y, 1 / $z]; // points away from the origin
                    $local = [[$x, 0.0, 0.0], $normal];
                }
                if ($side === 1) {
                    $local[1] = [-$local[1][0], -$local[1][1], -$local[1][2]];
                }
            }
        }
        $this->cuts[] = [
            't' => 'plane',
            'mat' => $this->materialKey('m', $e['attrs']['material'] ?? 0.0),
            'point' => Matrix::apply($e['m'], ...$local[0]),
            'normal' => self::transformNormal($e['m'], $local[1]),
            'section' => self::sectionFaces($e),
        ];
        $this->cutStack[] = count($this->cuts) - 1;
    }

    /** CUTPOLY n, x1, y1, … [, dx, dy, dz]: removes the inside of an infinite prism. */
    private function cutPoly(array $e): void
    {
        $a = $e['args'];
        $n = (int) ($a[0] ?? 0);
        $pts = [];
        for ($i = 0; $i < $n; $i++) {
            $pts[] = [(float) ($a[1 + 2 * $i] ?? 0), (float) ($a[2 + 2 * $i] ?? 0)];
        }
        $dir = count($a) >= 2 * $n + 4
            ? [(float) $a[2 * $n + 1], (float) $a[2 * $n + 2], (float) $a[2 * $n + 3]]
            : [0.0, 0.0, 1.0];
        $this->cuts[] = [
            't' => 'poly',
            'pts' => $pts,
            'dir' => $dir,
            'm' => $this->round($e['m']),
            'mat' => $this->materialKey('m', $e['attrs']['material'] ?? 0.0),
            'section' => true,
        ];
        $this->cutStack[] = count($this->cuts) - 1;
    }

    /** Common part of all cut volumes: placement, material, stack. */
    private function addCut(array $e, array $cut): void
    {
        $this->cuts[] = $cut + [
            'm' => $this->round($e['m']),
            'mat' => $this->materialKey('m', $e['attrs']['material'] ?? 0.0),
            'section' => self::sectionFaces($e),
        ];
        $this->cutStack[] = count($this->cuts) - 1;
    }

    /**
     * Faces made by this cut count as cut polygons (PROJECT2{3} status 1/2) unless status bit 2 is set —
     * "Polygone werden wie Schnittflächen / wie normale Oberflächen behandelt" (selfGDL CUTPLANE, CUTPLANE{2},
     * CUTPOLYA, CUTFORM, CUTSHAPE). CUTPOLY has no status: cut faces.
     */
    private static function sectionFaces(array $e): bool
    {
        $at = match ($e['cmd']) {
            'CUTPLANE' => ($e['suffix'] ?? null) === 2 ? 1 : 4,
            'CUTPOLYA', 'CUTSHAPE' => 1,
            'CUTFORM' => 2,
            default => null,
        };
        $status = $at === null ? 0 : (int) ($e['args'][$at] ?? 0);

        return ($status & 2) === 0;
    }

    /**
     * CUTFORM n, method, status, rx, ry, rz, d, x, y, mask [, mat] … (selfGDL CUTFORM):
     * method 1 prism along (rx, ry, rz), 2 pyramid with apex (rx, ry, rz), 3 wedge with a ridge
     * parallel to y through (rx, *, rz). status 16 = one side infinite (bounded by the plane at
     * distance d, open against the direction), 24 = infinite, else between z = 0 and that plane;
     * 32 = keep the intersection instead of removing; 256 = own material per edge (4 values per point).
     */
    private function cutForm(array $e): void
    {
        $this->addCut($e, $this->formCut($e));
    }

    /** CUTFORM / WALLNICHE cutting body (see cutForm). */
    private function formCut(array $e): array
    {
        $a = $e['args'];
        $num = fn (int $i): float => (float) ($a[$i] ?? 0);
        $n = (int) $num(0);
        $method = (int) $num(1);
        $status = (int) $num(2);
        $r = [$num(3), $num(4), $num(5)];
        $d = $num(6);
        // points with their mask as status code (−1 ends a contour → holes, arcs …)
        $stride = ($status & 256) !== 0 ? 4 : 3;
        $raw = [];
        for ($i = 0; $i < $n && isset($a[7 + $stride * $i + 2]); $i++) {
            $o = 7 + $stride * $i;
            $raw[] = [(float) $a[$o], (float) $a[$o + 1], (float) $a[$o + 2]];
        }
        $pts = Polyline::decode($raw, max(6, (int) ($e['attrs']['resol'] ?? 36)));
        $len = sqrt($r[0] ** 2 + $r[1] ** 2 + $r[2] ** 2);
        $ends = $status & 24;
        if ($method === 1) {
            [$s0, $s1] = match ($ends) { 24 => [null, null], 16 => [null, $d], default => [min(0.0, $d), max(0.0, $d)] };
            $cut = ['t' => 'loft', 'kind' => 'prism', 'contours' => $pts, 'dir' => $r, 's0' => $s0, 's1' => $s1];
        } else {
            // s = 0 at the apex/ridge, 1 in the x-y plane; the bounding plane lies at z = d·rz/|r|
            $sAt = fn (float $z): float => abs($r[2]) < 1e-12 ? 1.0 : 1 - $z / $r[2];
            $sb = $sAt($len > 0 ? $d * $r[2] / $len : 0.0);
            [$s0, $s1] = match ($ends) { 24 => [0.0, null], 16 => [$sb, null], default => [min(1.0, $sb), max(1.0, $sb)] };
            $cut = ['t' => 'loft', 'kind' => $method === 2 ? 'pyramid' : 'wedge', 'contours' => $pts, 'dir' => $r, 's0' => $s0, 's1' => $s1];
        }
        if (($status & 32) !== 0) {
            $cut['op'] = 'isect';
        }

        return $cut;
    }

    /**
     * Resolve BUILDING_MATERIAL (→ its surface) or MATERIAL (index or name) to a key
     * and remember the appearance for the browser.
     */
    private function materialKey(string $kind, float|string $ref): string
    {
        $surface = null;
        if ($kind === 'bm') {
            $idx = is_string($ref) ? $this->attributes->indexOf('BUILDING_MATERIAL', $ref) : (int) $ref;
            $bm = $idx === null ? null : $this->attributes->buildingMaterial($idx);
            $surface = $bm['surface'] ?? null;
        } else {
            $surface = is_string($ref) ? $this->attributes->indexOf('MATERIAL', $ref) : (int) $ref;
        }
        $m = $surface === null ? null : $this->attributes->material($surface);
        if ($m === null) {
            // unknown attribute: neutral grey, keep the reference visible
            $key = $kind . ':' . $ref;
            $this->materials[$key] ??= ['color' => [0.75, 0.75, 0.75], 'opacity' => 1.0, 'name' => "unbekannt ($key)"];
            return $key;
        }
        $key = 's:' . $surface;
        $this->materials[$key] ??= [
            'color' => $m['color'],
            'opacity' => round(1 - $m['transparency'] / 100, 3),
            // reflection in the browser (sceneBuilder): Archicad specular 0–100 and shine 0–10000 as 0…1
            'specular' => round(max(0.0, min(100.0, (float) ($m['specular'] ?? 0))) / 100, 3),
            'shine' => round(max(0.0, min(10000.0, (float) ($m['shine'] ?? 0))) / 10000, 3),
            'diffuse' => round(max(0.0, min(100.0, (float) ($m['diffuse'] ?? 70))) / 100, 3),
            'name' => $m['name'],
            'texture' => isset($m['texture']['file']) ? [
                'url' => $m['texture']['file'],
                'size' => $m['texture']['size'],
                'rotation' => $m['texture']['rotation'],
            ] : (isset($m['texture']['image']) && $m['texture']['image'] !== '' ? [
                // DEFINE TEXTURE: a picture of the library — the browser asks for it like PICTURE
                'image' => (string) $m['texture']['image'],
                'size' => $m['texture']['size'],
                'rotation' => $m['texture']['rotation'],
            ] : null),
        ];

        return $key;
    }

    /**
     * Surface of the cut faces in live 3D sections: the surface of the body's building material
     * (Archicad shows cut elements in the surface of their building material). Null without one.
     */
    private function cutSurfaceKey(float|string $ref): ?string
    {
        if ($ref === 0.0 || $ref === '') {
            return null;
        }
        $idx = is_string($ref) ? $this->attributes->indexOf('BUILDING_MATERIAL', $ref) : (int) $ref;

        return $idx !== null && $this->attributes->buildingMaterial($idx) !== null ? $this->materialKey('bm', $idx) : null;
    }

    /** Normals transform with the inverse transpose of the 3×3 part. */
    private static function transformNormal(array $m, array $n): array
    {
        [$a, $b, $c, $d, $e, $f, $g, $h, $i] = [$m[0], $m[1], $m[2], $m[4], $m[5], $m[6], $m[8], $m[9], $m[10]];
        $inv = [
            $e * $i - $f * $h, $c * $h - $b * $i, $b * $f - $c * $e,
            $f * $g - $d * $i, $a * $i - $c * $g, $c * $d - $a * $f,
            $d * $h - $e * $g, $b * $g - $a * $h, $a * $e - $b * $d,
        ];
        // (M^-1)^T · n  (the determinant only scales the result)
        $r = [
            $inv[0] * $n[0] + $inv[3] * $n[1] + $inv[6] * $n[2],
            $inv[1] * $n[0] + $inv[4] * $n[1] + $inv[7] * $n[2],
            $inv[2] * $n[0] + $inv[5] * $n[1] + $inv[8] * $n[2],
        ];
        $det = $a * $inv[0] + $b * $inv[3] + $c * $inv[6];
        $len = sqrt($r[0] ** 2 + $r[1] ** 2 + $r[2] ** 2) ?: 1.0;
        $s = ($det < 0 ? -1 : 1) / $len;

        return [$r[0] * $s, $r[1] * $s, $r[2] * $s];
    }

    private function round(array $m): array
    {
        return array_map(fn ($v) => round($v, 9), $m);
    }

    /** @return array<string, mixed> */
    private function toArray(): array
    {
        return [
            'bodies' => $this->bodies,
            'cuts' => $this->cuts,
            'hotspots' => $this->hotspots,
            'materials' => $this->materials,
            'unsupported' => $this->unsupported,
            'unsupportedAt' => $this->unsupportedAt,
            'wallCuts' => $this->wallCuts,
        ];
    }
}
