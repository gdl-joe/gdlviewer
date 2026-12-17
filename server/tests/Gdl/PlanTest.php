<?php

declare(strict_types=1);

namespace GdlWeb\Tests\Gdl;

use GdlWeb\Attributes\AttributeImporter;
use GdlWeb\Attributes\AttributeTable;
use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\Geometry\Scene2D;
use GdlWeb\Gdl\ParameterSet;
use PHPUnit\Framework\TestCase;

final class PlanTest extends TestCase
{
    public function testPrimitivesTransformsStylesAndProjection(): void
    {
        $attributes = new AttributeTable(AttributeImporter::fromXml((string) file_get_contents(__DIR__ . '/../fixtures/attributes-mini.xml'), 'Test S/W'));
        $src = <<<'GDL'
            DEFINE STYLE "Nr" "Arial", 2.5, 5, 1
            PEN 2
            LINE2 0, 0, 1, 0
            ADD2 1, 1
            ROT2 90
            RECT2 0, 0, 1, 0.5
            SET STYLE "Nr"
            TEXT2 0, 0, "A"
            DEL 2
            FILL "Holz"
            POLY2_B 4, 1+2, 1, 0, 0, 0, 1, 2, 0, 1, 2, 2, 1, 0, 2, 1
            ARC2 0, 0, 1, 0, 90
            PROJECT2 3, 270, 2
            GDL;
        $r = (new Engine(contextFile: null, attributes: $attributes))->run('', $src, '2d', ParameterSet::empty());
        self::assertNull($r->error, json_encode($r->error));
        $plan = Scene2D::fromResult($r, $attributes, 50.0);
        [$line, $rect, $text, $poly, $arc] = $plan['items'];

        self::assertSame([[0.0, 0.0], [1.0, 0.0]], $line['pts']);
        self::assertSame('#ff0000', $line['stroke']['color']); // pen 2 of the test pen table
        // RECT2 after ADD2 1,1 + ROT2 90: (1,0.5) → (0.5,2)
        self::assertEqualsWithDelta([0.5, 2.0], $rect['pts'][2], 1e-9);
        self::assertTrue($rect['closed']);
        self::assertSame(['A', 0.125, 5, 1, 90.0], [$text['text'], $text['size'], $text['anchor'], $text['face'], $text['angle']]);
        self::assertSame('80403C02C1300E01', $poly['fill']['pattern'] ?? null);
        self::assertEqualsWithDelta([0.0, 1.0], $arc['pts'][count($arc['pts']) - 1], 1e-9);
        $pr = $plan['projections'];
        self::assertCount(1, $pr);
        self::assertEquals(['method' => 3, 'angle' => 270.0, 'mask' => 2, 'pen' => 2.0], array_intersect_key($pr[0], array_flip(['method', 'angle', 'mask', 'pen'])));
        self::assertNull($pr[0]['status']); // plain PROJECT2: all view edges (ProjectionTest covers placement and PROJECT2{3})
    }

    public function testHotspotsWithTypeVisibilityAndParameter(): void
    {
        $xml = '<ParamSection><Parameters><Length Name="A"><Description><![CDATA["A"]]></Description><Value>1</Value></Length></Parameters></ParamSection>';
        $src = "ADD2 2, 0\nHOTSPOT2 0, 0, 1\nHOTSPOT2 1, 0, 2, A, 2\nHOTSPOT2 0, 0, 3, A, 1+128\nHOTSPOT2 0, 0, 4, A, 3\nDEL 1\n";
        $r = (new Engine(contextFile: null))->run('', $src, '2d', ParameterSet::fromXml($xml));
        $h = Scene2D::fromResult($r)['hotspots'];
        self::assertSame([2.0, 0.0], $h[0]['p']);
        self::assertSame(['p' => [3.0, 0.0], 'type' => 2, 'hidden' => false, 'param' => 'A'], $h[1]);
        self::assertTrue($h[2]['hidden'], '128 = hidden');
        self::assertTrue($h[3]['hidden'], 'reference point is always hidden');
    }
}
