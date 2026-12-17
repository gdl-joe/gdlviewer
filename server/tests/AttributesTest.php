<?php

declare(strict_types=1);

namespace GdlWeb\Tests;

use GdlWeb\Attributes\AttributeImporter;
use GdlWeb\Attributes\AttributeTable;
use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\Geometry\Scene3D;
use GdlWeb\Gdl\ParameterSet;
use PHPUnit\Framework\TestCase;

final class AttributesTest extends TestCase
{
    private static function table(): AttributeTable
    {
        return new AttributeTable(AttributeImporter::fromXml((string) file_get_contents(__DIR__ . '/fixtures/attributes-mini.xml'), 'Test S/W'));
    }

    public function testImport(): void
    {
        $t = self::table();
        self::assertSame('Holz Kiefer', $t->material(14)['name']);
        self::assertSame([0.8549, 0.7922, 0.6784], $t->material(14)['color']);
        self::assertSame('Holz - Kiefer', $t->material(14)['texture']['name']);
        self::assertSame(80.0, $t->material(30)['transparency']);
        self::assertSame(14, $t->buildingMaterial(41)['surface']);
        self::assertSame(0.25, $t->pen(2)['width']);
        self::assertSame(12, $t->indexOf('PROFILE', 'holz handlauf'));
    }

    public function testIndAndRequestsInScripts(): void
    {
        $engine = new Engine(contextFile: null, attributes: self::table());
        $src = <<<'GDL'
            n = REQUEST("RGB_OF_MATERIAL", "Glas", r, g, b)
            k = REQUEST("NAME_OF_BUILDING_MATERIAL", 41, bmname)
            u = REQUEST("RGB_OF_MATERIAL", "gibt es nicht", r2, g2, b2)
            PRINT IND(MATERIAL, "Holz Kiefer"), IND(FILL, "Holz"), n, r, g, b, k, bmname, u, r2
            GDL;
        $r = $engine->run('', $src, '2d', ParameterSet::empty());
        self::assertSame('14 89 3 0 0.5 1 1 Bauholz 3 -1', $r->prints[0]['text']);
    }

    public function testSceneResolvesBuildingMaterialToSurfaceAndCutMaterial(): void
    {
        $t = self::table();
        $engine = new Engine(contextFile: null, attributes: $t);
        $r = $engine->run('', "MATERIAL 30\nCUTPLANE\nBUILDING_MATERIAL 41\nBLOCK 1, 1, 1\nCUTEND\nMATERIAL \"Glas\"\nBLOCK 1, 1, 1", '3d', ParameterSet::empty());
        $scene = Scene3D::fromResult($r, $t);

        self::assertSame('s:14', $scene['bodies'][0]['mat']);
        self::assertSame('s:30', $scene['bodies'][1]['mat']);
        self::assertSame('s:30', $scene['cuts'][0]['mat']);
        self::assertSame(0.2, $scene['materials']['s:30']['opacity']);
    }

    public function testDashedLineKeepsEveryDashOfThePeriod(): void
    {
        // Archicad writes all dashes of a period as Begin/Length pairs in ONE item (Strichzweipunktlinie)
        $t = AttributeImporter::fromXml((string) file_get_contents(__DIR__ . '/fixtures/attributes-mini.xml'), 'Test S/W');
        $items = array_values(array_filter($t['lineTypes'], fn ($l) => ($l['name'] ?? '') === 'Strichzweipunktlinie'))[0]['items'];

        self::assertSame([[0.0, 4.0], [4.5, 0.25], [5.25, 0.25]], array_map(fn ($it) => [$it['b'], $it['l']], $items));
    }
}
