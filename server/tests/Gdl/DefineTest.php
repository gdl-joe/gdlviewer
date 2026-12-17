<?php

declare(strict_types=1);

namespace GdlWeb\Tests\Gdl;

use GdlWeb\Attributes\AttributeTable;
use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\Geometry\Scene2D;
use GdlWeb\Gdl\Geometry\Scene3D;
use GdlWeb\Gdl\ParameterSet;
use GdlWeb\Gdl\RunResult;
use PHPUnit\Framework\TestCase;

/** Inline attribute definitions: DEFINE MATERIAL, TEXTURE, FILL …, LINE_TYPE … (Gdl\InlineAttributes). */
final class DefineTest extends TestCase
{
    private static function gdl(string $src, string $type = '3d'): RunResult
    {
        $r = (new Engine(contextFile: null))->run('', $src, $type, ParameterSet::empty());
        self::assertNull($r->error, json_encode($r->error));

        return $r;
    }

    public function testMaterialTypesAndNegativeIndices(): void
    {
        $r = self::gdl(<<<'GDL'
            FOR i = 1 TO 2
                DEFINE MATERIAL "matt" 2, 2 - i, i - 1, 0
                PRINT IND(MATERIAL, "matt")
            NEXT i
            DEFINE MATERIAL "glas" 5, 0, 0, 1
            DEFINE MATERIAL "einfach" 1, 0, 1, 0, 0.5, 0.5, 0.2, 0.25, 40, 2
            DEFINE MATERIAL "allgemein_2" 10, 0.2, 0.3, 0.4, 0.5, 0.5, 0.2, 0.1, 40, 2, 0.6, 0.6, 0.6, 0.1, 0.1, 0.1, 32, 7
            PRINT IND(MATERIAL, "matt"), IND(MATERIAL, "GLAS"), IND(MATERIAL, "einfach")
            MATERIAL "matt"
            BLOCK 1, 1, 1
            MATERIAL IND(MATERIAL, "einfach")
            BLOCK 1, 1, 1
            MATERIAL "glas"
            BLOCK 1, 1, 1
            GDL);
        self::assertSame(['-1', '-1', '-1 -2 -3'], array_column($r->prints, 'text'));  // run 7a: -1, -2 … per kind; a statement run again keeps its index
        self::assertSame([0.2, 0.3, 0.4], $r->defined['materials']['ALLGEMEIN_2']['color']);
        self::assertSame(7, $r->defined['materials']['ALLGEMEIN_2']['fill']);
        $s = Scene3D::fromResult($r);
        $mats = array_map(fn ($b) => $s['materials'][$b['mat']], $s['bodies']);
        self::assertSame([0.0, 1.0, 0.0], $mats[0]['color']);                       // the later definition
        self::assertEqualsWithDelta(0.75, $mats[1]['opacity'], 1e-9);               // transparent_ce 0.25
        self::assertEqualsWithDelta(0.1, $mats[2]['opacity'], 1e-9);                // glass: about 90 %, estimated (run 7b)
    }

    public function testSameNameTwiceIsAnError(): void
    {
        // run 7a (AC 27 compiler): two statements with one name are an error, even in excluding branches and in
        // another case; the same name for another kind is allowed
        $r = (new Engine(contextFile: null))->run('', "IF 0 THEN DEFINE MATERIAL \"m\" 2, 1, 0, 0\nDEFINE FILL \"m\" 1, 2, 4, 8, 16, 32, 64, 128, 0.1, 45, 1, 1, 0, 0, 0, 0\nDEFINE MATERIAL \"M\" 2, 0, 1, 0", '3d', ParameterSet::empty());
        self::assertNotNull($r->error);
        self::assertStringContainsString('schon in Zeile 1', $r->error['message']);
        self::assertSame(3, $r->error['line']);
    }

    public function testTextureMaterialAndBasedOn(): void
    {
        $r = self::gdl(<<<'GDL'
            DEFINE TEXTURE "tex" "holz.jpg", 0.5, 0.25, 1, 30
            DEFINE MATERIAL "mit_textur" 22, 1, 1, 1, 0, 61, IND(TEXTURE, "tex")
            DEFINE MATERIAL "rot" BASED_ON "mit_textur" PARAMETERS gs_mat_surface_r = 0.8, gs_mat_surface_g = 0, gs_mat_texture_ind = 0, ADDITIONAL_DATA x = 1
            MATERIAL "mit_textur"
            BLOCK 1, 1, 1
            MATERIAL "rot"
            BLOCK 1, 1, 1
            GDL);
        $s = Scene3D::fromResult($r);
        $mats = array_map(fn ($b) => $s['materials'][$b['mat']], $s['bodies']);
        self::assertSame(['image' => 'holz.jpg', 'size' => [0.5, 0.25], 'rotation' => 30.0], $mats[0]['texture']);
        self::assertSame([0.8, 0.0, 1.0], $mats[1]['color']);
        self::assertNull($mats[1]['texture']);
    }

    public function testFillsAndLineTypesInThePlan(): void
    {
        $r = self::gdl(<<<'GDL'
            DEFINE FILL "f1" 1, 2, 4, 8, 16, 32, 64, 128, 0.1, 45, 1, 1, 0, 0, 0, 0
            DEFINE FILLA "fa", FILLTYPES_MASK 7, 8, 142, 128, 232, 8, 142, 128, 232, 0.5, 0.5, 0, 2, 2, 1, 90, 0, 0, 2, 1, 1, 1, 2, 0, 0, 0, 2, 1, 3
            DEFINE EMPTY_FILL "leer"
            DEFINE SOLID_FILL "voll", FILLTYPES_MASK 1
            DEFINE IMAGE_FILL "bild" "fliese.jpg", 255, 0, 255, 0, 255, 0, 255, 0, 0.3, 0.3, 0, 0
            DEFINE LINE_TYPE "strich" 0.001, 4, 3, 1, 0, 1
            SET FILL "f1"
            POLY2_ 4, 2, 0, 0, 1, 1, 0, 1, 1, 1, 1, 0, 1, 1
            SET FILL IND(FILL, "fa")
            POLY2_ 4, 2, 0, 0, 1, 1, 0, 1, 1, 1, 1, 0, 1, 1
            SET FILL "leer"
            POLY2_ 4, 2, 0, 0, 1, 1, 0, 1, 1, 1, 1, 0, 1, 1
            SET FILL "voll"
            POLY2_ 4, 2, 0, 0, 1, 1, 0, 1, 1, 1, 1, 0, 1, 1
            SET FILL "bild"
            POLY2_ 4, 2, 0, 0, 1, 1, 0, 1, 1, 1, 1, 0, 1, 1
            SET LINE_TYPE "strich"
            LINE2 0, 0, 1, 0
            PRINT IND(LINE_TYPE, "strich"), IND(FILL, "voll"), IND(FILL, "Gibt es nicht")
            GDL, '2d');
        self::assertSame('-1 -4 0', $r->prints[0]['text']);
        $plan = Scene2D::fromResult($r, AttributeTable::empty());
        $fills = array_map(fn ($it) => $it['fill']['pattern'] ?? null, array_slice($plan['items'], 0, 5));
        self::assertSame(['0102040810204080', '088E80E8088E80E8', '0000000000000000', 'FFFFFFFFFFFFFFFF', 'FF00FF00FF00FF00'], $fills);
        self::assertSame(-1, $plan['items'][5]['stroke']['lineType']);
        // 3 mm dash, 1 mm gap, dot, 1 mm gap (spacing 0.001: millimetres on paper)
        self::assertEqualsWithDelta(['kind' => 'DashedLine', 'period' => 5.0, 'items' => [['t' => 'dash', 'b' => 0.0, 'l' => 3.0], ['t' => 'dash', 'b' => 4.0, 'l' => 0.0]]],
            array_intersect_key($plan['lineTypes'][0], ['kind' => 1, 'period' => 1, 'items' => 1]), 1e-9);
    }

    /** Values measured on an Archicad screenshot of the two auto scripts (2026-11-08). */
    public function testGradientFillsFollowOriginAndMatrix(): void
    {
        $r = self::gdl(<<<'GDL'
            DEFINE LINEAR_GRADIENT_FILL "linear"
            DEFINE RADIAL_GRADIENT_FILL "radial"
            FILL "radial"
            POLY2_B{5} 5, 2, 0, 12, 1, 0,
                21.83807831787, 3.74174158793, 1, 0, 0, 0.5, 0.5,
                18.13349056202, 0.77828475536, 1, 25.54266607372, 0.77828475536, 1,
                25.54266607372, 5.705198420501, 1, 18.13349056202, 5.705198420501, 1, 18.13349056202, 0.77828475536, 1
            FILL "linear"
            POLY2_B{5} 5, 2, 0, 8, 1, 0,
                29.24725382957, 3.24174158793, 1, 0, 0, 1, 0,
                25.54266607372, 0.77828475536, 1, 32.95184158542, 0.77828475536, 1,
                32.95184158542, 5.705198420501, 1, 25.54266607372, 5.705198420501, 1, 25.54266607372, 0.77828475536, 1
            MUL2 2, 1
            POLY2_B{3} 5, 1+2+8, 1, 0, 5, 4, 1, 0, 0.7, 0.7, 0, 0, 1, 8, 0, 1, 8, 6, 1, 0, 6, 1, 0, 0, -1
            DEL 1
            ADD2 3, 2
            ROT2 30
            FILL "linear"
            POLY2_ 4, 1+2+4, -1, 2, 1, 3, 2, 1, 3, 4, 1, -1, 4, 1
            FILL "radial"
            POLY2_ 4, 1+2+4, -1.5, -1.5, 1, 1.5, -1.5, 1, 1.5, 1.5, 1, -1.5, 1.5, 1
            GDL, '2d');
        $items = Scene2D::fromResult($r, AttributeTable::empty())['items'];
        $g = array_map(fn ($it) => $it['fill']['gradient'] ?? null, $items);
        $bg = array_values(array_map(fn ($it) => $it['fill']['background'], array_filter($items, fn ($it) => isset($it['fill']['gradient']))));
        // POLY2_B… with background pen 0 fades out, POLY2_ (no background pen) ends opaque on the white paper
        self::assertSame([null, null, null, '#ffffff', '#ffffff'], $bg);
        self::assertEqualsWithDelta(['t' => 'radial', 'cx' => 21.838078, 'cy' => 3.241742, 'r' => 1.0, 'fr' => 0.5], $g[0], 1e-6);
        self::assertEqualsWithDelta(['t' => 'linear', 'x1' => 29.247254, 'y1' => 3.241742, 'x2' => 30.247254, 'y2' => 3.241742], $g[1], 1e-6);
        // B{3} without 128: x direction, 1 m; the MUL2 stretches origin and vector
        self::assertEqualsWithDelta(['t' => 'linear', 'x1' => 10.0, 'y1' => 4.0, 'x2' => 12.0, 'y2' => 4.0], $g[2], 1e-6);
        // without local orientation: project origin, global x axis, 1 m — moving and turning change nothing
        $last = array_values(array_filter($g));
        self::assertSame(['t' => 'linear', 'x1' => 0.0, 'y1' => 0.0, 'x2' => 1.0, 'y2' => 0.0], $last[count($last) - 2]);
        self::assertSame(['t' => 'radial', 'cx' => 0.0, 'cy' => 0.0, 'r' => 1.0, 'fr' => 0.0], $last[count($last) - 1]);
    }

    public function testSymbolLineIsDrawnSolid(): void
    {
        // DEFINE SYMBOL_LINE: the library part along the line is not drawn — a solid line instead
        $r = self::gdl("DEFINE SOLID_FILL \"a\"\nDEFINE SYMBOL_LINE \"s\" 1, 0.5, \"Makro\" PARAMETERS a = 1\nPRINT IND(FILL, \"a\"), IND(LINE_TYPE, \"s\")", '2d');
        self::assertSame('-1 -1', $r->prints[0]['text']);
        self::assertSame('SolidLine', $r->defined['lineTypes']['S']['kind']);
    }
}
