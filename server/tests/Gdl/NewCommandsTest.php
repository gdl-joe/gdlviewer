<?php

declare(strict_types=1);

namespace GdlWeb\Tests\Gdl;

use GdlWeb\Attributes\AttributeTable;
use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\Geometry\Scene2D;
use GdlWeb\Gdl\Geometry\Scene3D;
use GdlWeb\Gdl\ParameterSet;
use PHPUnit\Framework\TestCase;

/** Commands added 2026-10-06 (evening): planar shapes, primitives, SLAB, ELBOW, groups, WALL…2. */
final class NewCommandsTest extends TestCase
{
    private static function scene(string $src): array
    {
        $r = (new Engine(contextFile: null))->run('', $src, '3d', ParameterSet::empty());
        self::assertNull($r->error, json_encode($r->error));

        return Scene3D::fromResult($r);
    }

    /** sum of triangle areas of a mesh body */
    private static function area(array $pos): float
    {
        $s = 0.0;
        for ($i = 0; $i + 8 < count($pos); $i += 9) {
            $u = [$pos[$i + 3] - $pos[$i], $pos[$i + 4] - $pos[$i + 1], $pos[$i + 5] - $pos[$i + 2]];
            $v = [$pos[$i + 6] - $pos[$i], $pos[$i + 7] - $pos[$i + 1], $pos[$i + 8] - $pos[$i + 2]];
            $s += 0.5 * sqrt(($u[1] * $v[2] - $u[2] * $v[1]) ** 2 + ($u[2] * $v[0] - $u[0] * $v[2]) ** 2 + ($u[0] * $v[1] - $u[1] * $v[0]) ** 2);
        }

        return $s;
    }

    public function testPlanarShapesAndLines(): void
    {
        $b = self::scene("RECT 2, 3\nPOLY 4, 0,0, 1,0, 1,1, 0,1\nPLANE 3, 0,0,0, 1,0,0, 0,0,1\nCIRCLE 1\nARC 1, 0, 90\nLIN_ 0,0,0, 1,1,1\n")['bodies'];
        self::assertSame(['mesh', 'mesh', 'mesh', 'mesh', 'mesh', 'lines'], array_column($b, 't'));
        self::assertEqualsWithDelta(6.0, self::area($b[0]['pos']), 1e-9);
        self::assertEqualsWithDelta(1.0, self::area($b[1]['pos']), 1e-9);
        self::assertEqualsWithDelta(0.5, self::area($b[2]['pos']), 1e-9);
        self::assertEqualsWithDelta(M_PI, self::area($b[3]['pos']), 0.02);
        self::assertEqualsWithDelta(M_PI / 4, self::area($b[4]['pos']), 0.01);
        self::assertSame([0.0, 0.0, 0.0, 1.0, 1.0, 1.0], $b[5]['pos']);
    }

    public function testPolygonWithHole(): void
    {
        $b = self::scene("POLY_ 10, 0,0,1, 4,0,1, 4,4,1, 0,4,1, 0,0,-1, 1,1,1, 3,1,1, 3,3,1, 1,3,1, 1,1,-1\n")['bodies'];
        self::assertEqualsWithDelta(16.0 - 4.0, self::area($b[0]['pos']), 1e-9);
    }

    public function testPrimitivesFormABody(): void
    {
        // unit square face from VERT / EDGE / PGON, moved by ADDX (world coordinates)
        $src = "ADDX 5\nVERT 0,0,0\nVERT 1,0,0\nVERT 1,1,0\nVERT 0,1,0\nEDGE 1,2,1,0,0\nEDGE 2,3,1,0,0\nEDGE 3,4,1,0,0\nEDGE 4,1,1,0,0\nPGON 4, 0, 0, 1, 2, 3, 4\nBODY -1\nDEL 1\n";
        $b = self::scene($src)['bodies'];
        self::assertCount(1, $b);
        self::assertSame('mesh', $b[0]['t']);
        self::assertEqualsWithDelta(1.0, self::area($b[0]['pos']), 1e-9);
        self::assertEqualsWithDelta(5.0, min(array_filter($b[0]['pos'], fn ($k) => $k % 3 === 0, ARRAY_FILTER_USE_KEY)), 1e-9);
    }

    public function testSlabAndElbow(): void
    {
        $b = self::scene("SLAB 4, 1, 0,0,0, 2,0,0, 2,2,0, 0,2,0\nELBOW 1, 90, 0.2\n")['bodies'];
        self::assertTrue($b[0]['closed']);
        self::assertEqualsWithDelta(2 * 4 + 4 * 2, self::area($b[0]['pos']), 1e-9); // 2 bases + 4 sides
        $pos = $b[1]['pos'];
        $xs = array_values(array_filter($pos, fn ($k) => $k % 3 === 0, ARRAY_FILTER_USE_KEY));
        $zs = array_values(array_filter($pos, fn ($k) => $k % 3 === 2, ARRAY_FILTER_USE_KEY));
        // starts at the origin (z from 0), ends at x = r1 (centre of the ring at (r1, 0, 0))
        self::assertEqualsWithDelta(1.0, max($xs), 1e-6);
        self::assertEqualsWithDelta(0.0, min($zs), 1e-6);
        self::assertEqualsWithDelta(1.2, max($zs), 1e-6);
    }

    public function testGroupsArePlacedAndCombined(): void
    {
        $src = <<<'GDL'
            GROUP "box"
              BLOCK 1, 1, 1
            ENDGROUP
            GROUP "hole"
              ADD 0.5, 0.5, -1
              CYLIND 3, 0.2
            ENDGROUP
            ADDX 10
            r = SUBGROUP("box", "hole")
            PLACEGROUP r
            PLACEGROUP "box"
            DEL 1
            BLOCK 2, 2, 2
            GDL;
        $b = self::scene($src)['bodies'];
        self::assertSame(['csg', 'box', 'box'], array_column($b, 't'));
        self::assertSame('sub', $b[0]['op']);
        self::assertSame(10.0, $b[0]['a'][0]['m'][3], 'placed with the transformation made after the definition');
        self::assertSame([10.5, 0.5, -1.0], [$b[0]['b'][0]['m'][3], $b[0]['b'][0]['m'][7], $b[0]['b'][0]['m'][11]]);
        self::assertSame(10.0, $b[1]['m'][3]);
        self::assertSame(0.0, $b[2]['m'][3], 'ENDGROUP / DEL restore the coordinate system');
    }

    public function testWallElementsInThePlan(): void
    {
        $r = (new Engine(contextFile: null))->run('', "WALLLINE2 0,0, 1,0\nWALLARC2 0,0, 1, 0, 90\nWALLBLOCK2 4, 1+2, 1, 0, 0, 0, 0, 0,0,1, 1,0,1, 1,1,1, 0,1,1\nWALLHOLE2 4, 1, 1, 0, 0, 0, 0, 0,0,1, 1,0,1, 1,1,1, 0,1,1\n", '2d', ParameterSet::empty());
        $plan = Scene2D::fromResult($r);
        self::assertCount(3, $plan['items']);
        self::assertSame([], $plan['unsupported']);
        self::assertArrayHasKey('fill', $plan['items'][2]);
    }

    public function testPyramidAndUnsupportedInsideGroups(): void
    {
        // square base 2 × 2 around the origin, peak at (0, 0, 3), base present (mask 1)
        $b = self::scene("PYRAMID 4, 3, 1+16, -1,-1,0, 1,-1,0, 1,1,0, -1,1,0\n")['bodies'];
        $side = sqrt(1 + 9); // slant height of a side triangle
        self::assertTrue($b[0]['closed']);
        self::assertEqualsWithDelta(4 + 4 * (2 * $side / 2), self::area($b[0]['pos']), 1e-9);
        // without base (mask 0): open shell, no base area
        $open = self::scene("PYRAMID 4, 3, 0, -1,-1,0, 1,-1,0, 1,1,0, -1,1,0\n")['bodies'][0];
        self::assertFalse($open['closed']);
        // a command the viewer cannot draw yet is reported even when it sits inside a group
        $s = self::scene("GROUP \"a\"\nBLOCK 1,1,1\nGROUP \"b\"\nBLOCK 1,1,1\nENDGROUP\nENDGROUP\nr = ADDGROUP(\"a\", \"b\")\nPLACEGROUP r\n");
        self::assertSame('csg', $s['bodies'][0]['t']);
    }

    /**
     * Points clockwise or counter-clockwise: the same solid with all faces turned the same way. Mixed faces leave
     * parts standing when the body is cut out of another one (SUBGROUP; a vent cone as PYRAMID, 2026-12-20).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('solidsInBothDirections')]
    public function testFacesOfASolidTurnTheSameWay(string $src, float $volume): void
    {
        $b = self::scene("RESOL 24\n$src\n")['bodies'][0];
        self::assertTrue($b['closed']);
        $edges = [];
        $v = 0.0;
        foreach (array_chunk(array_chunk($b['pos'], 3), 3) as [$p, $q, $r]) {
            $v += ($p[0] * ($q[1] * $r[2] - $q[2] * $r[1]) + $p[1] * ($q[2] * $r[0] - $q[0] * $r[2]) + $p[2] * ($q[0] * $r[1] - $q[1] * $r[0])) / 6;
            foreach ([[$p, $q], [$q, $r], [$r, $p]] as [$s, $t]) {
                $k = fn (array $x): string => implode('/', array_map(fn ($c) => (string) (round($c, 5) + 0.0), $x));
                if ($k($s) !== $k($t)) {
                    $edges[$k($s) . '>' . $k($t)] = ($edges[$k($s) . '>' . $k($t)] ?? 0) + 1;
                }
            }
        }
        foreach ($edges as $key => $n) {
            [$s, $t] = explode('>', $key);
            self::assertSame($n, $edges["$t>$s"] ?? 0, "edge $key: neighbouring faces turn against each other");
        }
        self::assertEqualsWithDelta($volume, abs($v), 1e-3);
    }

    /** @return iterable<string, array{0: string, 1: float}> */
    public static function solidsInBothDirections(): iterable
    {
        $square = [[-1, -1], [1, -1], [1, 1], [-1, 1]];
        $hole = [[-0.5, -0.5], [0.5, -0.5], [0.5, 0.5], [-0.5, 0.5]];
        $list = fn (array $pts, string $rest): string => implode(', ', array_map(fn ($p) => "$p[0],$p[1]$rest", $pts));
        foreach (['ccw' => false, 'cw' => true] as $dir => $turn) {
            $q = $turn ? array_reverse($square) : $square;
            yield "PYRAMID $dir" => ['PYRAMID 4, 3, 21, ' . $list($q, ',0'), 4.0];
            yield "SLAB $dir" => ['SLAB 4, 0.5, ' . $list($q, ',1'), 2.0];
            yield "SPRISM_ $dir" => ['SPRISM_ 1,1,1, 4, 0,0, 1,0, 2, 10, ' . $list($q, ',15'), 8.0];
            yield "BPRISM_ $dir" => ['BPRISM_ 1,1,1, 4, 1, 1000, ' . $list($q, ',15'), 4.002];
            yield "RULED $dir" => ['RULED 4, 7, ' . $list($q, ',0') . ', ' . $list($q, ',2'), 8.0];
            yield "MASS $dir" => ['MASS 1,1,1, 4, 0, 5, -0.5, ' . $list($q, ',1,15'), 6.0];
            foreach (['ccw' => false, 'cw' => true] as $dir2 => $turn2) {
                $h = $turn2 ? array_reverse($hole) : $hole;
                yield "SLAB_ $dir, hole $dir2" => ['SLAB_ 10, 0.5, ' . $list($q, ',1,15') . ", {$q[0][0]},{$q[0][1]},1,-1, " . $list($h, ',1,15') . ", {$h[0][0]},{$h[0][1]},1,-1", 1.5];
                yield "SPRISM_ $dir, hole $dir2" => ['SPRISM_ 1,1,1, 10, 0,0, 1,0, 2, 10, ' . $list($q, ',15') . ", {$q[0][0]},{$q[0][1]},-1, " . $list($h, ',15') . ", {$h[0][0]},{$h[0][1]},-1", 6.0];
            }
        }
        // 24-sided section, six straight pieces of 15°
        yield 'ELBOW' => ['ELBOW 2, 90, 0.3', 0.5 * 24 * 0.09 * sin(2 * M_PI / 24) * 2 * 6 * sin(M_PI / 12)];
    }

    public function testBodiesCarryTheSurfaceOfTheirBuildingMaterialForSections(): void
    {
        $attributes = new AttributeTable([
            'materials' => [3 => ['name' => 'Beton', 'color' => [0.5, 0.5, 0.5], 'transparency' => 0], 4 => ['name' => 'Rot', 'color' => [1, 0, 0], 'transparency' => 0]],
            'buildingMaterials' => [5 => ['name' => 'Stahlbeton', 'cutFill' => 2, 'cutFillPen' => 1, 'cutFillBackgroundPen' => 2, 'surface' => 3]],
        ]);
        $r = (new Engine(contextFile: null))->run('', "BLOCK 1,1,1\nBUILDING_MATERIAL 5\nMATERIAL 4\nBLOCK 1,1,1\n", '3d', ParameterSet::empty());
        $s = Scene3D::fromResult($r, $attributes);
        self::assertArrayNotHasKey('cut', $s['bodies'][0]); // no building material: the cut shows the body's own surface
        self::assertSame('s:4', $s['bodies'][1]['mat']);     // MATERIAL after BUILDING_MATERIAL: the body is red …
        self::assertSame('s:3', $s['bodies'][1]['cut']);     // … its cut faces show the building material's surface
        self::assertSame('Beton', $s['materials']['s:3']['name']);
    }

    /** REVOLVE mask: closing discs (1, 2) and side faces (4, 8) reach the viewer, edge bits do not count */
    public function testRevolveMask(): void
    {
        $caps = fn (int $mask): array => self::scene("REVOLVE 3, 90, $mask, 0, 1, 0, 2, 1.5, 0, 3, 0.5, 0\n")['bodies'][0]['caps'];
        self::assertSame([false, false, false, false], $caps(16 + 32 + 64));
        self::assertSame([true, false, false, true], $caps(1 + 8 + 16));
        self::assertSame([false, true, true, false], $caps(2 + 4));
        self::assertSame([true, true, true, true], $caps(63));
    }
}
