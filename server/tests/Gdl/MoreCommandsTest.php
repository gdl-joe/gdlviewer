<?php

declare(strict_types=1);

namespace GdlWeb\Tests\Gdl;

use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\Geometry\Scene2D;
use GdlWeb\Gdl\Geometry\Scene3D;
use GdlWeb\Gdl\ParameterSet;
use GdlWeb\Gdl\RunResult;
use GdlWeb\Gdl\Ui\DialogBuilder;
use PHPUnit\Framework\TestCase;

/** Commands added 2026-10-07: prism variants, RULED/SWEEP/TUBEA, ARMC/ARME, cut forms, text blocks, UI lists. */
final class MoreCommandsTest extends TestCase
{
    private static function exec(string $src, string $script = '3d'): RunResult
    {
        $r = (new Engine(contextFile: null))->run('', $src, $script, ParameterSet::empty());
        self::assertNull($r->error, json_encode($r->error));

        return $r;
    }

    /** volume of a closed triangle mesh (absolute) */
    private static function volume(array $pos): float
    {
        $v = 0.0;
        for ($i = 0; $i + 8 < count($pos); $i += 9) {
            $v += ($pos[$i] * ($pos[$i + 4] * $pos[$i + 8] - $pos[$i + 5] * $pos[$i + 7])
                - $pos[$i + 1] * ($pos[$i + 3] * $pos[$i + 8] - $pos[$i + 5] * $pos[$i + 6])
                + $pos[$i + 2] * ($pos[$i + 3] * $pos[$i + 7] - $pos[$i + 4] * $pos[$i + 6])) / 6;
        }

        return abs($v);
    }

    public function testPrismVariants(): void
    {
        $square = '0,0,15, 1,0,15, 1,1,15, 0,1,15';
        $s = Scene3D::fromResult(self::exec(
            "SPRISM_ 1,1,1, 4, 0,0, 1,0, 1, 0, $square\n"          // flat top at h = 1
            . "SPRISM_ 1,1,1, 4, 0,0, 1,0, 1, 45, $square\n"       // rising to the left of the x axis: z = 1 + y
            . "FPRISM_ 1,1,1,1, 4, 1, 45, 0.1, $square\n"          // chamfer 0.1 × 0.1 around the top
            . "HPRISM_ 1,1,1,1, 4, 1, 45, 0.1, 1, $square\n"
            . "BPRISM_ 1,1,1, 4, 0.1, 10, $square\n",
        ));
        $b = $s['bodies'];
        self::assertSame([], $s['unsupported']);
        self::assertEqualsWithDelta(1.0, self::volume($b[0]['pos']), 1e-9);
        self::assertEqualsWithDelta(1.5, self::volume($b[1]['pos']), 1e-9);
        // the chamfer removes a triangular prism of 0.005 m² along the mitred outline
        self::assertEqualsWithDelta(1 - 0.005 * 3.8 - 4 * 0.1 * 0.1 * 0.1 / 3, self::volume($b[2]['pos']), 0.002);
        self::assertEqualsWithDelta(self::volume($b[2]['pos']), self::volume($b[3]['pos']), 1e-9);
        // bent around y: volume = area × h × (1 + h / 2R)
        self::assertEqualsWithDelta(0.1 * (1 + 0.1 / 20), self::volume($b[4]['pos']), 1e-3);
    }

    public function testRuledSweepTubeaArms(): void
    {
        $s = Scene3D::fromResult(self::exec(
            "RULED 4, 1+2+4, 0,0,0, 1,0,0, 1,1,0, 0,1,0, 0,0,2, 1,0,2, 1,1,2, 0,1,2\n"
            . "SWEEP 4, 3, 90, 2, 1+2+4, 0,0,0, 1,0,0, 1,1,0, 0,1,0, 0,0,0, 0,0,1, 0,0,2\n"
            . "TUBEA 3, 4, 3, 0,0,0, 1,0,0, 0,1,0, -1,0,0, 0,0,0, 2,0,0, 3,0,0\n"
            . "ARMC 0.075, 0.04, 0.5, 0, 0, 75\n"
            . "ARME 6, 4, 0.5, 3, 2\n",
        ));
        [$ruled, $sweep, $tubea, $armc, $arme] = $s['bodies'];
        self::assertEqualsWithDelta(2.0, self::volume($ruled['pos']), 1e-9);
        self::assertTrue($ruled['closed']);
        // SWEEP: section rotated by 90° and scaled by 2 per node
        self::assertSame('tube', $sweep['t']);
        self::assertCount(3, $sweep['rings']);
        self::assertEqualsWithDelta(0.0, $sweep['rings'][1][1][0], 1e-9);
        self::assertEqualsWithDelta(2.0, $sweep['rings'][1][1][1], 1e-9);
        self::assertEqualsWithDelta(4.0, abs($sweep['rings'][2][1][0]), 1e-9);
        // TUBEA: sections at the inner path points, polygon unchanged in the vertical plane
        self::assertCount(2, $tubea['rings']);
        self::assertEqualsWithDelta(1.0, $tubea['rings'][0][2][2], 1e-9);
        self::assertFalse($armc['closed']);
        // ARME: tube top at z = l
        self::assertEqualsWithDelta(6.0, max(array_filter($arme['pos'], fn ($v, $i) => $i % 3 === 2, ARRAY_FILTER_USE_BOTH)), 1e-9);
    }

    public function testTubeWithCircleSectionFromStatusCodes(): void
    {
        // two section points: centre 901 + full circle 4001 (door handles in hewi.gsm, AC_Wido DoorHandle …)
        $s = Scene3D::fromResult(self::exec(
            "RESOL 12\nTUBE 2, 4, 63, 0,0,901, 0.01,360,4001, -1,0,0,0, 0,0,0,0, 1,0,0,0, 2,0,0,0\n",
        ));
        self::assertCount(1, $s['bodies']);
        $tube = $s['bodies'][0];
        self::assertSame('tube', $tube['t']);
        self::assertGreaterThanOrEqual(12, count($tube['cross']));
        foreach ($tube['cross'] as [$u, $w]) {
            self::assertEqualsWithDelta(0.01, hypot($u, $w), 1e-9);
        }
    }

    public function testCutFormsAndCommandsWithoutVisibleEffect(): void
    {
        $s = Scene3D::fromResult(self::exec(
            "CUTPOLYA 4, 0, 0.5, 0,0,15, 1,0,15, 1,1,15, 0,1,15\n"
            . "CUTFORM 3, 2, 32 + 24, 0,0,2, 0, 0,0,15, 1,0,15, 0,1,15\n"   // infinite pyramid, keep the intersection
            . "CUTSHAPE -1\n"
            . "BLOCK 1,1,1\n"
            . "WALLHOLE 4, 0, 0,0,15, 1,0,15, 1,1,15, 0,1,15\n"
            . "HOTLINE 0,0,0, 1,0,0, 1\n"
            . "LIGHT 1,1,1, 0, 0,0,0, 0, 0,1, 0\n"
            . "XFORM 2,0,0,1, 0,1,0,0, 0,0,1,0\nBLOCK 1,1,1\n",
        ));
        self::assertSame([], $s['unsupported']);
        [$polya, $form, $shape] = $s['cuts'];
        self::assertSame(['loft', 'prism', 0.5, null], [$polya['t'], $polya['kind'], $polya['s0'], $polya['s1']]);
        self::assertSame([0.0, 0.0, 1.0], $polya['dir']);
        self::assertSame(['pyramid', 0.0, null, 'isect'], [$form['kind'], $form['s0'], $form['s1'], $form['op']]);
        self::assertSame(['shape', -1.0], [$shape['t'], $shape['x']]);
        self::assertSame([0, 1, 2], $s['bodies'][0]['cuts']);
        self::assertSame([2.0, 0.0, 0.0, 1.0], array_slice($s['bodies'][1]['m'], 0, 4));
    }

    public function testText3dAndPicture(): void
    {
        $s = Scene3D::fromResult(self::exec("DEFINE STYLE \"t\" \"Arial\", 200, 5, 1\nSET STYLE \"t\"\nTEXT 0.02, 0, \"Größe\"\nPICTURE \"logo\", 2, 1, 0\n"));
        [$text, $pic] = $s['bodies'];
        self::assertSame(['text3d', 'Größe', 0.2, 5, 1], [$text['t'], $text['text'], $text['size'], $text['anchor'], $text['face']]);
        self::assertSame(['picture', 'logo', 2.0, 1.0], [$pic['t'], $pic['image'], $pic['a'], $pic['b']]);
    }

    public function testParagraphTextblockRichtext(): void
    {
        $r = self::exec(<<<'GDL'
            DEFINE STYLE{2} "s1" "Arial", 2.5, 0
            DEFINE STYLE{2} "s2" "Arial", 2.5, 1
            word = "Hallo"
            FOR i = 1 TO 1
                PARAGRAPH "p" + STR(i, 1, 0) 1, 0, 0, 0, 1
                    STYLE "s1"
                    word
                    " Welt, das ist ein längerer Text "
                    SET STYLE "s2"
                    "fett"
                ENDPARAGRAPH
                TEXTBLOCK "tb" + STR(i, 1, 0) 20, 1, 0, 1, 1, 1, "p1"
            NEXT i
            n = REQUEST("TEXTBLOCK_INFO", "tb1", w, h)
            PRINT n, w, h
            RICHTEXT2 0, 0, "tb1"
            GDL, '2d');
        self::assertSame('2 20 7.5', $r->prints[0]['text']); // 3 lines × 2.5 mm, width as given
        $items = Scene2D::fromResult($r, null, 50.0)['items'];
        self::assertSame(['Hallo Welt, das', 'ist ein längerer', 'Text ', 'fett'], array_column($items, 'text'));
        self::assertEqualsWithDelta(0.125, $items[0]['size'], 1e-9);      // 2.5 mm at 1:50
        self::assertEqualsWithDelta(-0.25, $items[2]['y'], 1e-9);         // third line, y up
        self::assertSame(1, $items[3]['face']);
    }

    public function testSplinesAndPicture2(): void
    {
        $items = Scene2D::fromResult(self::exec(
            "SPLINE2A 2, 0, 0,0,0,0.5,0.5, 2,0,0,0.5,0.5\nSPLINE2 3, 1, 0,0,0, 1,1,0, 2,0,0\nPICTURE2 3, 1, 0.5, 0\n",
            '2d',
        ))['items'];
        // straight tangents along x: the Bézier stays on the x axis from (0,0) to (2,0)
        $first = $items[0]['pts'];
        self::assertSame([0.0, 0.0], $first[0]);
        self::assertEqualsWithDelta(2.0, $first[count($first) - 1][0], 1e-9);
        self::assertEqualsWithDelta(0.0, max(array_map(fn ($p) => abs($p[1]), $first)), 1e-9);
        // closed spline returns to its start
        $second = $items[1]['pts'];
        self::assertEqualsWithDelta(0.0, $second[count($second) - 1][0], 1e-9);
        self::assertSame(['t' => 'image', 'image' => '3', 'p0' => [0.0, 0.0], 'pa' => [1.0, 0.0], 'pb' => [0.0, 0.5], 'src' => ['2d', 3]], $items[2]);
    }

    public function testDialogListsPopupsPictureButtonsAndTooltipLines(): void
    {
        $r = self::exec(<<<'GDL'
            DIM opts[4]
            opts[1] = "a" : opts[2] = "Alpha" : opts[3] = "b" : opts[4] = "Beta"
            UI_LISTITEM{2} 2, 7, x_w[2], 1, "", "Breite 2"
            UI_LISTFIELD 7, 5, 80, 300, 150, 0, "Knoten", "Wert"
            UI_LISTITEM{2} 1, 7, x_w[1], 0, "", "Breite 1"
            UI_LISTFIELD 8, 5, 80, 300, 150
            UI_CUSTOM_POPUP_INFIELD{2} txt[3], 10, 20, 100, 18,
                1, 1, 1, "", opts
            UI_PICT_BUTTON UI_FUNCTION, "x", "icon", 1, 2, 30, 30, 5
            UI_PICT_RADIOBUTTON "gs_ui_current_page", 2, "Seite 2", "nav", 0, 40, 100, 20
            UI_TOOLTIP "Zur Seite 2"
            GDL, 'ui');
        self::assertSame([], $r->warnings);
        $el = DialogBuilder::fromResult($r)['elements'];
        self::assertSame(['list', 'popup', 'button', 'radio'], array_column($el, 'type')); // empty list 8 is dropped
        self::assertSame([['name' => 'X_W', 'idx' => [1]], ['name' => 'X_W', 'idx' => [2]]], array_column($el[0]['items'], 'param'));
        self::assertSame(['name' => 'TXT', 'idx' => [3]], $el[1]['param']);
        self::assertSame([['value' => 'a', 'path' => ['Alpha']], ['value' => 'b', 'path' => ['Beta']]], $el[1]['options']);
        self::assertSame(['icon', 5.0], [$el[2]['picture'], $el[2]['id']]);
        self::assertSame(['nav', 'Zur Seite 2'], [$el[3]['picture'], $el[3]['tooltip']]);
    }

    public function testCutsInsideGroupOperandsAreKept(): void
    {
        // flat roof object: tall prisms inside a group, cut by sloped planes before SUBGROUP
        $s = Scene3D::fromResult(self::exec(
            "CUTPLANE\nGROUP \"a\"\nADDZ 0.5\nCUTPLANE\nDEL 1\nBLOCK 1, 1, 10\nCUTEND\nENDGROUP\nGROUP \"b\"\nENDGROUP\nPLACEGROUP SUBGROUP(\"a\", \"b\")\nCUTEND\n",
        ));
        $csg = $s['bodies'][0];
        self::assertSame([0], $csg['cuts']);                  // CUTPLANE before PLACEGROUP: the result
        self::assertSame([1], $csg['a'][0]['cuts']);          // CUTPLANE inside the group: the operand
        self::assertEqualsWithDelta(0.5, $s['cuts'][1]['point'][2], 1e-9);
    }

    public function testPoly2BVariantsAndCutpolyaHoles(): void
    {
        $items = Scene2D::fromResult(self::exec(
            // {6}: n, frame_fill, category, distortion, fill pen, background pen, origin x/y, matrix, inner radius, then x, y, s, pen, line type
            "POLY2_B{6} 4, 1, 0, 0, 1, 2, 0, 0, 1, 0, 0, 1, 0, 0,0,1,1,1, 5,0,1,1,1, 5,6,1,1,1, 0,6,1,1,1\n"
            . "POLY2_B{3} 3, 1, 1, 2, 0, 0, 1, 0, 0, 1, 0,0,1, 1,0,1, 0,1,1\n",
            '2d',
        ))['items'];
        self::assertSame([[0.0, 0.0], [5.0, 0.0], [5.0, 6.0], [0.0, 6.0]], $items[0]['pts']);
        self::assertSame([[0.0, 0.0], [1.0, 0.0], [0.0, 1.0]], $items[1]['pts']);
        $cut = Scene3D::fromResult(self::exec("CUTPOLYA 10, 0, 0, -1,-1,15, 6,-1,15, 6,7,15, -1,7,15, -1,-1,-1, 0,0,15, 5,0,15, 5,6,15, 0,6,15, 0,0,-1\nBLOCK 1,1,1\n"))['cuts'][0];
        self::assertCount(2, $cut['contours']); // outline and hole (status -1 ends a contour)
    }

    public function testStoryRequests(): void
    {
        $r = self::exec("DIM info[]\nn = REQUEST(\"STORY_INFO\", \"\", nr, info)\nx = REQUEST(\"Home_story\", \"\", gi, gn)\ny = REQUEST(\"Story_info\", gi, nst, gind, gnam, gelev, ghei)\nPRINT nr, info[2], gi, gn, gelev, ghei\n", '2d');
        self::assertSame('3 UG 0 EG 0 2.7', $r->prints[0]['text']); // resources/project.json: 2,70 m stories
    }

    public function testMeasuredRulesForDictionariesAndArrays(): void
    {
        // AC 27 compiler (-checkall), 2026-10-07: dictionary keys ignore case; reading a dynamic array past
        // its size warns and gives an uninitialised value, a fixed DIM array is an error
        $r = self::exec("DICT d\nd.Wohnungsstempel = \"x\"\nd.abc = 1\nd.ABC = 2\nDIM t[][]\nt[7][2] = \"b\"\nk = 3\nPRINT d.wohnungsstempel, d.Abc, t[7][k]\n", '2d');
        self::assertSame('x 2 0', $r->prints[0]['text']);
        $fixed = (new Engine(contextFile: null))->run('', "DIM f[2]\nk = 5\nx = f[k]\n", '2d', ParameterSet::empty());
        self::assertNotNull($fixed->error);
    }

    public function testDictionaryParameterAndLabelRequests(): void
    {
        $params = ParameterSet::fromXml('<ParamSection><Parameters><Dictionary Name="words"><Description><![CDATA[""]]></Description>'
            . '<Value><String Name="SOLL"><![CDATA["Soll = Ist"]]></String><Dictionary Name="SUB"><String Name="A"><![CDATA["a"]]></String></Dictionary></Value>'
            . '</Dictionary></Parameters></ParamSection>');
        $r = (new Engine(contextFile: null))->run('', "n = REQUEST(\"ASSOCLP_NAME\", \"\", lp)\nm = REQUEST(\"Zone_category\", \"\", cn, cc)\nPRINT words.soll, words.sub.a, lp + \"|\" + cn\n", '2d', $params);
        self::assertNull($r->error, json_encode($r->error));
        self::assertSame('Soll = Ist a |Raum', $r->prints[0]['text']);
    }

    /** <Array> inside a Dictionary parameter (Graphisoft furniture macros, Archicad 28+): a list from index 1. */
    public function testArrayInsideADictionaryParameter(): void
    {
        $params = ParameterSet::fromXml('<ParamSection><Parameters><Dictionary Name="panelSizeData"><Description><![CDATA[""]]></Description>'
            . '<Value><Integer Name="nMaxPanelSize">1</Integer><Array Name="segment">'
            . '<Dictionary Index="1"><RealNum Name="panelWidth">0.6</RealNum></Dictionary>'
            . '<Dictionary Index="2"><RealNum Name="panelWidth">0.4</RealNum></Dictionary></Array>'
            . '<Array Name="steps"><RealNum Index="1">1.5</RealNum><RealNum Index="3">2.5</RealNum></Array></Value>'
            . '</Dictionary></Parameters></ParamSection>');
        $r = (new Engine(contextFile: null))->run('', "PRINT VARDIM1(panelSizeData.segment), panelSizeData.segment[2].panelWidth, VARDIM1(panelSizeData.steps), panelSizeData.steps[3]\n", '2d', $params);
        self::assertNull($r->error, json_encode($r->error));
        self::assertSame('2 0.4 3 2.5', $r->prints[0]['text']);
    }

    public function testCprismAngleVariantsAndUnknownVariants(): void
    {
        // CPRISM_{2}: the polygon is the top face, alpha 45° widens the bottom → frustum 1,5 × 1,5 → 1 × 1, h = 0,25;
        // outline and hole given the same way lean the same way → wall of constant thickness (pipe muffs)
        $s = Scene3D::fromResult(self::exec(
            "CPRISM_{2} 1,1,1, 4, 0.25, 0,0,45,15,1, 1,0,45,15,1, 1,1,45,15,1, 0,1,45,15,1\n"
            . "CPRISM_{2} 1,1,1, 10, 0.25, -2,-2,45,15,1, 2,-2,45,15,1, 2,2,45,15,1, -2,2,45,15,1, -2,-2,45,-1,1,"
            . " -1,-1,45,15,1, 1,-1,45,15,1, 1,1,45,15,1, -1,1,45,15,1, -1,-1,45,-1,1\n"
            . "TUBE{3} 2, 4, 0, 0,0,0, 1,0,0, 0,0,1,0, 0,0,2,0, 0,0,3,0, 0,0,4,0\n" // variant the viewer does not know
            . "HOTSPOT2 0, 0\nLINE2 0, 0, 1, 1\n", // 2D commands in the 3D script: skipped by AC27 without a message
        ));
        self::assertEqualsWithDelta(0.25 / 3 * (2.25 + 1 + 1.5), self::volume($s['bodies'][0]['pos']), 1e-9);
        // outline 4,5 → 4 and hole 2,5 → 2 (both grow at the bottom): frustum minus frustum
        self::assertEqualsWithDelta(0.25 / 3 * ((20.25 + 16 + 18) - (6.25 + 4 + 5)), self::volume($s['bodies'][1]['pos']), 1e-9);
        self::assertCount(2, $s['bodies']);
        self::assertSame(['TUBE{3}' => 1], $s['unsupported']);

        // TUBE{2}: three materials first, cross-section points u, w, s, material; 1 × 1 square along z over 2 m
        // (vertical from the first node: no previous W → horizontal fallback, the rings must not collapse)
        $t = Scene3D::fromResult(self::exec("TUBE{2} 1,1,1, 4, 4, 3, 0,0,0,1, 1,0,0,1, 1,1,0,1, 0,1,0,1, 0,0,-1,0, 0,0,0,0, 0,0,2,0, 0,0,3,0\n"));
        self::assertSame([], $t['unsupported']);
        $rings = $t['bodies'][0]['rings'];
        self::assertCount(2, $rings);
        self::assertEqualsWithDelta(2.0, $rings[1][0][2] - $rings[0][0][2], 1e-9);
        self::assertEqualsWithDelta(sqrt(2), hypot($rings[0][2][0] - $rings[0][0][0], $rings[0][2][1] - $rings[0][0][1]), 1e-9);

        // commands the parser does not know at all are listed too, in the view they belong to
        $mass = Scene3D::fromResult(self::exec("CROOF_ 1,1,1, 3,0,0\nNURBSCURVE2D 1, 2\nBLOCK 1,1,1\n"));
        self::assertSame(['CROOF_' => 1, 'NURBSCURVE2D' => 1], $mass['unsupported']); // NURBSCURVE2D: a 3D shape (Reference)
        self::assertSame(['DRAWING3' => 1], Scene2D::fromResult(self::exec("DRAWING3 3, 270, 0\nMASS 1\n", '2d'))['unsupported']);

        $plan = Scene2D::fromResult(self::exec("BLOCK 1,1,1\nCPRISM_{2} 1,1,1, 3, 1, 0,0,0,15,1, 1,0,0,15,1, 0,1,0,15,1\nLINE2 0,0,1,1\n", '2d'));
        self::assertSame([], $plan['unsupported']);
        self::assertCount(1, $plan['items']);
    }
    public function testArgumentCountsAsMeasuredInArchicad(): void
    {
        // AC 27 -checkall, 2026-10-07: each of these stops the script with an error
        $wrong = [
            ['BLOCK 1, 1', '3d', 'zu wenige'], ['BLOCK 1, 1, 1, 1', '3d', 'zu viele'], ['CONE 1, 1, 1, 90', '3d', 'zu wenige'],
            ['SPHERE 1, 2', '3d', 'zu viele'], ['PRISM_ 3, 1, 0,0,15, 1,0,15', '3d', 'zu wenige'],
            ['PRISM_ 3, 1, 0,0,15, 1,0,15, 0,1', '3d', 'zu wenige'], ['PRISM_ 3, 1, 0,0,15, 1,0,15, 0,1,15, 5,5,15', '3d', 'zu viele'],
            ['SLAB_ 3, 1, 0,0,0,15, 1,0,0,15, 0,1,0', '3d', 'zu wenige'], ['HOTSPOT 0, 0', '3d', 'zu wenige'],
            ['LINE2 0, 0, 1', '2d', 'zu wenige'], ['CIRCLE2 0, 0', '2d', 'zu wenige'], ['POLY2 3, 1, 0,0, 1,0', '2d', 'zu wenige'],
            ['HOTSPOT2 0', '2d', 'zu wenige'],
        ];
        foreach ($wrong as [$src, $script, $text]) {
            $r = (new Engine(contextFile: null))->run('', "$src\n", $script, ParameterSet::empty());
            self::assertNotNull($r->error, $src);
            self::assertStringContainsString($text, $r->error['message'], $src);
            self::assertSame(1, $r->error['line'], $src);
        }
        // accepted by Archicad; PUT/GET values count after evaluation
        self::exec("POLY 3, 0,0, 1,0, 0,1\nSLAB_ 3, 1, 0,0,0,15, 1,0,0,15, 0,1,0,15\nPUT 0,0,15, 1,0,15, 0,1,15\nPRISM_ NSP/3, 1, GET(NSP)\nHOTSPOT 0,0,0, 1\n");
        self::exec("POLY2 3, 1, 0,0, 1,0, 0,1\nHOTSPOT2 0, 0\n", '2d');
    }
    public function testSprismAndRevolveVariants(): void
    {
        $vol = fn (array $pos) => self::volume($pos);
        // SPRISM_{2}: flat top at 1, bottom rising with y (line along x, 45°) → volume ∫(1 − y) = 0,5; material per side face
        $s = Scene3D::fromResult(self::exec("SPRISM_{2} 1,1,1, 4, 0,0,1,0, 1,0, 0,0,1,0, 0,45, 0,0,15,2, 1,0,15,3, 1,1,15,4, 0,1,15,5\n"));
        $b = $s['bodies'][0];
        self::assertSame([], $s['unsupported']);
        self::assertEqualsWithDelta(0.5, $vol($b['pos']), 1e-9);
        self::assertCount(5, $b['mats']);                       // top/bottom 1 + four sides
        self::assertCount(5, array_unique($b['triMat']));
        // SPRISM_{3}: mask before n, same shape
        $s3 = Scene3D::fromResult(self::exec("SPRISM_{3} 1,1,1, 15, 4, 0,0,1,0, 1,0, 0,0,1,0, 0,45, 0,0,15,2, 1,0,15,3, 1,1,15,4, 0,1,15,5\n"));
        self::assertEqualsWithDelta(0.5, $vol($s3['bodies'][0]['pos']), 1e-9);

        // REVOLVE{2}: ring profile x 0…1, y 1…2 (closed automatically), full turn → π (2² − 1²)
        $r = Scene3D::fromResult(self::exec("RESOL 72\nREVOLVE{2} 4, 0, 360, 0, 1, 0,1,0,1, 1,1,0,1, 1,2,0,1, 0,2,0,1\n"));
        self::assertEqualsWithDelta(3 * M_PI, $vol($r['bodies'][0]['pos']), 0.02);
        // half turn with side faces (4 + 8): above the x-y plane (selfGDL: start 0 → shell above)
        $h = Scene3D::fromResult(self::exec("RESOL 72\nREVOLVE{2} 4, 0, 180, 12, 1, 0,1,0,1, 1,1,0,1, 1,2,0,1, 0,2,0,1\n"))['bodies'][0];
        self::assertEqualsWithDelta(1.5 * M_PI, $vol($h['pos']), 0.01);
        self::assertGreaterThanOrEqual(-1e-9, min(array_filter($h['pos'], fn ($k) => $k % 3 === 2, ARRAY_FILTER_USE_KEY)));
        // REVOLVE{3}: profile with a hole
        $q = Scene3D::fromResult(self::exec("RESOL 72\nREVOLVE{3} 10, 0, 360, 0, 0, 0, 1, 0,1,0,1, 2,1,0,1, 2,3,0,1, 0,3,0,1, 0,1,-1,1, 0.5,1.5,0,1, 1.5,1.5,0,1, 1.5,2.5,0,1, 0.5,2.5,0,1, 0.5,1.5,-1,1\n"));
        self::assertSame([], $q['unsupported']);
        self::assertEqualsWithDelta(16 * M_PI - 4 * M_PI, $vol($q['bodies'][0]['pos']), 0.1);
    }
}
