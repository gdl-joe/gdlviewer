<?php

declare(strict_types=1);

namespace GdlWeb\Tests;

use GdlWeb\Attributes\AttributeImporter;
use GdlWeb\Attributes\AttributeTable;
use GdlWeb\Attributes\ProfileGeometry;
use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\ParameterSet;
use PHPUnit\Framework\TestCase;

/** Profiles from the attribute export and the PROFILE_… requests (Reference 28; stair handrail). */
final class ProfileRequestsTest extends TestCase
{
    private static function prints(string $src): array
    {
        $table = new AttributeTable(AttributeImporter::fromXml((string) file_get_contents(__DIR__ . '/fixtures/attributes-mini.xml'), 'Test S/W'));
        $r = (new Engine(contextFile: null, attributes: $table))->run('', $src, '3d', ParameterSet::empty());
        self::assertNull($r->error, json_encode($r->error));

        return array_column($r->prints, 'text');
    }

    public function testImportKeepsComponentsContoursAndArcs(): void
    {
        $t = AttributeImporter::fromXml((string) file_get_contents(__DIR__ . '/fixtures/attributes-mini.xml'), 'Test S/W');
        $c = $t['profiles'][13]['components'];
        self::assertCount(2, $c);
        self::assertSame([[-0.05, 0.0, 0.0], [0.05, 0.0, 0.0], [0.05, 0.05, 3.14159265358979], [-0.05, 0.05, 0.0]], $c[0]['contours'][0]);
        self::assertCount(2, $c[1]['contours']);                     // outline and hole
        self::assertSame([41, 0, 2, 1], [$c[0]['bmat'], $c[0]['surface'], $c[0]['pen'], $c[0]['showOutline']]);
        self::assertCount(2, $t['profiles'][12]['components']);     // Holz Handlauf from the AC 27 export
    }

    public function testComponentsBoundingBoxAndGeometry(): void
    {
        $out = self::prints(<<<'GDL'
            n = 0
            DIM t[]
            r = REQUEST{2} ("Profile_components", 13, n, t)
            PRINT r, n, t[1], t[2]
            r = REQUEST ("Profile_default_boundingbox", "Test Halbrund", x1, y1, x2, y2)
            PRINT r, x1, y1, x2, y2
            DIM g[]
            r = REQUEST ("Profile_default_geometry", 13, g)
            PRINT g[1], g[2], g[3], g[4], g[5], g[6], g[7]
            k = 3 + 5 * (g[1] - 1)
            PRINT g[k], g[k + 1], g[k + 2], g[k + 3], g[k + 4]
            PRINT REQUEST ("Profile_components", 99, n)
            GDL);
        self::assertSame('3 2 1 1', $out[0]);                         // {2} as in a stair object: n and the types (run 8: 1)
        self::assertSame('4 -0.05 0 0.2 0.1', $out[1]);               // the half circle reaches y = 0.1
        // 3 nodes + arc as centre (900) and angle (4000) + closing node; component 2: two contours of 4 + closing node
        self::assertSame('6 10 -0.05 0 1 1 0', $out[2]);
        self::assertSame('-0.05 0 0 0 -1', $out[3]);                  // closing node, status -1
        self::assertSame('0', $out[4]);                               // unknown profile
    }

    public function testHandrailGeometryMatchesArchicad(): void
    {
        // run 8: every row of PROFILE_DEFAULT_GEOMETRY for "Holz Handlauf" (Archicad prints 6 significant digits)
        $expected = [];
        foreach (file(dirname(__DIR__, 2) . '/reference/expected/archicad_ref_lauf8_prof_2026-10-08.txt') ?: [] as $l) {
            $f = explode("\t", trim($l));
            if ($f[0] === 'P06') {
                $expected[] = array_map('floatval', array_slice($f, 2));
            }
        }
        $table = new AttributeTable(AttributeImporter::fromXml((string) file_get_contents(__DIR__ . '/fixtures/attributes-mini.xml'), 'Test S/W'));
        $rows = [];
        foreach ($table->profile(12)['components'] as $c) {
            array_push($rows, ...ProfileGeometry::nodes($c));
        }
        self::assertCount(36, $expected);
        self::assertCount(36, $rows);
        foreach ($expected as $i => $e) {
            foreach ($e as $k => $v) {
                self::assertEqualsWithDelta($v, $rows[$i][$k], max(1e-5, abs($v) * 1e-5), "Zeile $i, Wert $k");
            }
        }
        self::assertEqualsWithDelta([-0.0169041, 0.0, 0.0169041, 0.0300167], ProfileGeometry::boundingBox($table->profile(12)), 1e-6);
    }

    public function testComponentInfoWithSuffix3And4(): void
    {
        $out = self::prints(<<<'GDL'
            r = REQUEST{3} ("Profile_component_info", 13, 1, "gs_profile_bmat", b)
            r = REQUEST{3} ("Profile_component_info", 13, 1, "gs_profile_surface", s1)
            r = REQUEST{4} ("Profile_component_info", 13, 2, "gs_profile_surface", s2)
            r = REQUEST{3} ("Profile_component_info", 13, 2, "gs_profile_outlinepen", pn)
            DIM e[]
            r = REQUEST{3} ("Profile_component_info", 13, 2, "gs_profile_comp_surfaces", e)
            PRINT b, s1, s2, pn, r, e[1]
            GDL);
        // surface: override of component 2, else the surface of the building material (Bauholz → 14)
        self::assertSame('41 14 14 3 10 14', $out[0]);
    }
}
