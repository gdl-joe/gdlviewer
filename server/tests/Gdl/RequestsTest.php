<?php

declare(strict_types=1);

namespace GdlWeb\Tests\Gdl;

use GdlWeb\Attributes\AttributeImporter;
use GdlWeb\Attributes\AttributeTable;
use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\ParameterSet;
use PHPUnit\Framework\TestCase;

/** REQUEST/REQ answers measured with the AC 27 compiler (-checkall, 2026-10-19) or taken from selfGDL. */
final class RequestsTest extends TestCase
{
    /** @return array{prints: list<string>, warnings: list<string>} */
    private function run2d(string $src): array
    {
        $table = new AttributeTable(AttributeImporter::fromXml((string) file_get_contents(dirname(__DIR__) . '/fixtures/attributes-mini.xml'), 'Test S/W'));
        $r = (new Engine(contextFile: null, attributes: $table))->run('', $src, '2d', ParameterSet::empty());

        return ['prints' => array_column($r->prints, 'text'), 'warnings' => array_column($r->warnings, 'message')];
    }

    public function testMeasuredEnvironmentRequests(): void
    {
        $r = $this->run2d(<<<'GDL'
            PRINT REQ("GDL_Version"), REQ("Program")
            n = REQUEST("View_Rotangle", "", w)
            PRINT n, w
            n = REQUEST("Zone_relations", "", c1, c2, c3, c4)
            m = REQUEST("ASSOCLP_PARVALUE", "A", pa, ty, st, d1, d2, v)
            PRINT n, m
            GDL);
        self::assertSame(['2.701 1', '1 0', '0 0'], $r['prints']);
        self::assertSame([], $r['warnings']);
    }

    public function testPenAndMaterialColoursInTheRequestText(): void
    {
        // pen 2 of the fixture is red; material 14 "Holz Kiefer" 0.8549, 0.7922, 0.6784
        $r = $this->run2d(<<<'GDL'
            PRINT REQ("Red_of_pen 2"), REQ("Green_of_pen 2"), REQ("Blue_of_pen " + STR("%.0", 2))
            PRINT REQ("Red_of_material Holz Kiefer"), REQ("Blue_of_material holz kiefer")
            GDL);
        self::assertSame(['1 0 0', '0.8549 0.6784'], $r['prints']);
    }

    public function testMaterialInfo(): void
    {
        $r = $this->run2d(<<<'GDL'
            n = REQUEST{2}("Material_info", "Holz Kiefer", "gs_mat_surface_rgb", r, g, b)
            PRINT n, r, g, b
            n = REQUEST{2}("Material_info", 14, "gs_mat_ambient", a)
            PRINT n, a
            n = REQUEST{2}("Material_info", 14, "gs_mat_texture", t, w, h, mask, ang)
            PRINT n, t, w, h, mask, ang
            n = REQUEST{2}("Material_info", "gibt es nicht", "gs_mat_ambient", a2)
            PRINT n
            GDL);
        self::assertSame(['3 0.8549 0.7922 0.6784', '1 0.7', '5 Holz - Kiefer 1.2 0.6 0 0', '0'], $r['prints']);
    }

    public function testHeightOfStyleFontsDateAndFileDependence(): void
    {
        $r = $this->run2d(<<<'GDL'
            FILE_DEPENDENCE "irgendwas.gsm"
            DEFINE STYLE "st1" "Arial", 2.5, 5, 0
            n = REQUEST("Height_of_style", "st1", sh, ul, za)
            m = REQUEST("Height_of_style", "nichtda", sh2)
            PRINT n, sh, m
            DIM f[]
            n = REQUEST("FONTNAMES_LIST", "", f)
            PRINT n, VARDIM1(f), f[1]
            n = REQUEST("DateTime", "%Y", jahr)
            PRINT n, STRLEN(jahr)
            GDL);
        self::assertSame(['3 2.5 0', '9 9 Arial', '1 4'], $r['prints']);
        self::assertSame([], $r['warnings']);
    }
}
