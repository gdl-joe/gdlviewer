<?php

declare(strict_types=1);

namespace GdlWeb\Tests\Gdl;

use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\Geometry\Polyline;
use GdlWeb\Gdl\Geometry\Scene3D;
use GdlWeb\Gdl\ParameterSet;
use PHPUnit\Framework\TestCase;

final class GeometryTest extends TestCase
{
    private static function last(array $contour): array
    {
        return array_map(fn ($v) => round($v, 6), $contour[count($contour) - 1]);
    }

    public function testPlainPolygonAndHole(): void
    {
        $c = Polyline::decode([[0, 0, 15], [2, 0, 15], [2, 2, 15], [0, 2, 15], [0, 0, -1], [0.5, 0.5, 15], [1, 0.5, 15], [1, 1, 15], [0.5, 0.5, -1]]);
        self::assertCount(2, $c);
        self::assertCount(4, $c[0]);
        self::assertCount(3, $c[1]);
    }

    public function testRelativeAndLengthAngle(): void
    {
        $c = Polyline::decode([[0, 0, 15], [1, 0, 115], [1, 90, 215]]);
        self::assertSame([1.0, 1.0], self::last($c[0]));
    }

    public function testFullCircleAroundCentre(): void
    {
        $c = Polyline::decode([[2, 3, 900], [0.5, 360, 4015]], 36);
        self::assertCount(1, $c);
        self::assertCount(36, $c[0]);
        foreach ($c[0] as [$x, $y]) {
            self::assertEqualsWithDelta(0.5, hypot($x - 2, $y - 3), 1e-9);
        }
    }

    public function testArcAroundCentreByAngle(): void
    {
        $c = Polyline::decode([[0, 0, 900], [1, 0, 15], [0, 90, 4015], [0, 0, 15]]);
        self::assertContains([0.0, 1.0], array_map(fn ($p) => [round($p[0], 6) + 0.0, round($p[1], 6) + 0.0], $c[0]));
    }

    public function testTangentialArcs(): void
    {
        // heading +x from (0,0): tangential arc to (1,1) is a quarter circle around (0,1)
        $c = Polyline::decode([[-1, 0, 15], [0, 0, 15], [1, 1, 1015], [-1, 1, 15]]);
        foreach ($c[0] as [$x, $y]) {
            if ($x > 0 && $y > 0 && $y < 1) {
                self::assertEqualsWithDelta(1.0, hypot($x, $y - 1), 1e-9);
            }
        }
        // radius 1, +90°: same end point
        $c2 = Polyline::decode([[-1, 0, 15], [0, 0, 15], [1, 90, 2015], [-1, 1, 15]]);
        self::assertContains([1.0, 1.0], array_map(fn ($p) => [round($p[0], 6) + 0.0, round($p[1], 6) + 0.0], $c2[0]));
    }

    public function testCutPlaneOrientationAndCutStack(): void
    {
        $src = "CUTPLANE\nBLOCK 1, 1, 1\nCUTPLANE 180\nBLOCK 1, 1, 1\nCUTEND\nCUTEND\nBLOCK 1, 1, 1\nROTZ 90\nCUTPLANE 1, 1, 0\nBLOCK 1, 1, 1\nCUTEND";
        $r = (new Engine(contextFile: null))->run('', $src, '3d', ParameterSet::empty());
        $scene = Scene3D::fromResult($r);

        self::assertSame([0.0, 0.0, 1.0], array_map(fn ($v) => round($v, 9) + 0.0, $scene['cuts'][0]['normal']));
        self::assertSame([0.0, 0.0, -1.0], array_map(fn ($v) => round($v, 9) + 0.0, $scene['cuts'][1]['normal']));
        self::assertSame([0], $scene['bodies'][0]['cuts']);
        self::assertSame([0, 1], $scene['bodies'][1]['cuts']);
        self::assertArrayNotHasKey('cuts', $scene['bodies'][2]);
        // "1, 1, 0" = xy plane, removes +z — unaffected by ROTZ
        self::assertSame([0.0, 0.0, 1.0], array_map(fn ($v) => round($v, 9) + 0.0, $scene['cuts'][2]['normal']));
    }

    public function testStrictLessThanForTinyValues(): void
    {
        // stair object: ABS(-1.1E-16) < 0.00001 must be true
        $r = (new Engine(contextFile: null))->run('', "x = 0.45 - 0.45000000000000001\nPRINT ABS(-1.1E-16) < 0.00001, 0.000009 < 0.00001, 1 > 0.9999999", '2d', ParameterSet::empty());
        self::assertSame('1 1 1', $r->prints[0]['text']);
    }

    /** Status 3000 takes the shorter arc (Archicad 27, Lauf 5: ray (0, 1) quarter counter-clockwise, ray (0, -1) quarter clockwise). */
    public function testStatus3000TakesTheShorterArc(): void
    {
        foreach ([[1.0, 1], [-1.0, -1]] as [$ray, $side]) {
            $c = \GdlWeb\Gdl\Geometry\Polyline::decode([[0, 0, 1], [1, 0, 1], [0, 0, 900], [0, $ray, 3001], [0, 0, 1]], 36)[0];
            $ys = array_column($c, 1);
            $xs = array_column($c, 0);
            self::assertGreaterThanOrEqual(-1e-9, min($xs));                 // never left of the centre: a quarter
            self::assertEqualsWithDelta($side > 0 ? 1.0 : 0.0, max($ys), 1e-9);
            self::assertEqualsWithDelta($side > 0 ? 0.0 : -1.0, min($ys), 1e-9);
        }
    }
}
