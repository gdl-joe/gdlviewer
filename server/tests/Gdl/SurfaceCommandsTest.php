<?php

declare(strict_types=1);

namespace GdlWeb\Tests\Gdl;

use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\Geometry\Cdt;
use GdlWeb\Gdl\Geometry\Scene3D;
use GdlWeb\Gdl\ParameterSet;
use PHPUnit\Framework\TestCase;

/** BEAM, MESH, MASS{2}, COONS{2} (added 2026-10-08). */
final class SurfaceCommandsTest extends TestCase
{
    private static function scene(string $src): array
    {
        $r = (new Engine(contextFile: null))->run('', $src, '3d', ParameterSet::empty());
        self::assertNull($r->error, json_encode($r->error));
        $s = Scene3D::fromResult($r);
        self::assertSame([], $s['unsupported']);

        return $s;
    }

    /** @return list<array{0: float, 1: float, 2: float}> */
    private static function points(array $body): array
    {
        return array_chunk($body['pos'], 3);
    }

    public function testBeamIsAPrismWithFiveMaterials(): void
    {
        $s = self::scene("BEAM 1, 2, 3, 4, 5, 0.3, 0, 7, 7, 0, 0, 0, 0.1, 0.1, 0.5, 15, 15, 15, 15");
        $b = $s['bodies'][0];
        self::assertTrue($b['closed']);
        $p = self::points($b);
        self::assertEqualsWithDelta([0, 7, 0, 0.1, 0, 0.3], [min(array_column($p, 0)), max(array_column($p, 0)), min(array_column($p, 1)),
            max(array_column($p, 1)), min(array_column($p, 2)), max(array_column($p, 2))], 1e-9);
        // bottom, top, right (1–2), vertical, left (3–4)
        self::assertSame(['m:5', 'm:4', 'm:2', 'm:3', 'm:1'], $b['mats']);
    }

    public function testMeshGridWithBottomAndSides(): void
    {
        // 3 × 2 heights over 2 × 1: 4 top triangles, 2 bottom, 6 border segments × 2
        $s = self::scene("MESH 2, 1, 3, 2, 1+4, 0, 0.5, 0, 0.2, 0.7, 0.2");
        self::assertCount(18, array_chunk(self::points($s['bodies'][0]), 3));
        self::assertTrue($s['bodies'][0]['closed']);
        self::assertEqualsWithDelta(0.7, max(array_column(self::points($s['bodies'][0]), 2)), 1e-9);
        // without bottom and sides: an open surface
        self::assertFalse(self::scene("MESH 2, 1, 2, 2, 0, 0, 0, 0, 1")['bodies'][0]['closed']);
    }

    public function testCoonsPatchMeetsItsBorders(): void
    {
        $s = self::scene("COONS 3, 2, 64, 0,0,0, 1,0,0.5, 2,0,0,  0,1,0, 1,1,0.5, 2,1,0,  0,0,0, 0,1,0,  2,0,0, 2,1,0\n"
            . "COONS{2} 2, 2, 0, 0,0,0, 1,0,0, 0,1,0, 1,1,0, 0,0,0, 0,1,0, 1,0,0, 1,1,0");
        $p = self::points($s['bodies'][0]);
        self::assertCount(12, $p);                                         // 2 × 1 cells, 2 triangles each
        self::assertContains([1.0, 0.0, 0.5], array_map(fn ($q) => array_map('floatval', $q), $p));
        self::assertFalse($s['bodies'][0]['closed']);
        self::assertCount(2, $s['bodies']);
    }

    public function testMassFollowsItsRidge(): void
    {
        $s = self::scene("MASS{2} 1, 2, 3, 5, 3, 1+4, -0.5,\n 0,0,0,15, 4,0,0,15, 4,3,0,15, 0,3,0,15, 0,0,0,-1,\n 1,1.5,1,0, 2,1.5,1.5,0, 3,1.5,1,-1");
        $b = $s['bodies'][0];
        self::assertTrue($b['closed']);
        self::assertSame(['m:1', 'm:2', 'm:3'], $b['mats']);
        $tris = array_chunk(self::points($b), 3);
        $top = array_values(array_filter($tris, fn ($t) => min(array_column($t, 2)) > -0.25));
        self::assertCount(8, $top);
        // both ridge segments are triangle edges of the top surface
        $edge = fn (array $a, array $b2) => count(array_filter($top, fn ($t) => in_array($a, $t) && in_array($b2, $t))) > 0;
        self::assertTrue($edge([1.0, 1.5, 1.0], [2.0, 1.5, 1.5]));
        self::assertTrue($edge([2.0, 1.5, 1.5], [3.0, 1.5, 1.0]));
        self::assertEqualsWithDelta(-0.5, min(array_column(self::points($b), 2)), 1e-9);  // skirt
    }

    public function testConstrainedTriangulationForcesAnEdge(): void
    {
        // a long thin rectangle with two inner points: Delaunay would not connect 4–5 across the diagonals
        $pts = [[0, 0], [10, 0], [10, 1], [0, 1], [1, 0.5], [9, 0.5]];
        $tris = Cdt::triangulate($pts, [0, 1, 2, 3], [[4, 5]]);
        self::assertCount(6, $tris);
        self::assertNotEmpty(array_filter($tris, fn ($t) => in_array(4, $t, true) && in_array(5, $t, true)));
    }
}
