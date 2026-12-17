<?php

declare(strict_types=1);

namespace GdlWeb\Tests\Gdl;

use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\ParameterSet;
use GdlWeb\Gdl\Ui\DialogBuilder;
use PHPUnit\Framework\TestCase;

final class DialogTest extends TestCase
{
    private const string XML = <<<'XML'
        <ParamSection><Parameters>
          <Integer Name="seite"><Value>2</Value></Integer>
          <Boolean Name="b_side"><ArrayValues FirstDimension="3" SecondDimension="0"><AVal Row="1">1</AVal><AVal Row="2">0</AVal><AVal Row="3">1</AVal></ArrayValues></Boolean>
          <Integer Name="art"><Value>1</Value></Integer>
        </Parameters></ParamSection>
        XML;

    public function testColorPickerSliderPushCheckAndPopupListItem(): void
    {
        $src = <<<'GDL'
            UI_COLORPICKER "r", "g", "b", 30, 150
            UI_COLORPICKER{2} farbe[1][1], farbe[1][2], farbe[1][3], 30, 200, 50, 50
            UI_SLIDER "art", 30, 210, 200, 20, 10, 1
            UI_SLIDER{2} b_side[2], 30, 240, 20, 100
            UI_PICT_PUSHCHECKBUTTON "b_on", "An", 0, 1, 10, 10, 40, 40 UI_TOOLTIP "Schalter"
            UI_PICT_PUSHCHECKBUTTON{2} b_side[3], "Drei", "bild.png", 0, 60, 10, 40, 40
            UI_LISTFIELD 1, 10, 300, 300, 100
            UI_CUSTOM_POPUP_LISTITEM 2, 1, "art", 0, "", "Art", 0, 1, 1, "", "Holz", "Stahl"
            UI_CUSTOM_POPUP_LISTITEM{2} 1, 1, b_side[1], 1, "", "", 1, 1, 1, "", 0, "nein", 1, "ja"
            GDL;
        $xml = str_replace('</Parameters>', '<RealNum Name="r"><Value>1</Value></RealNum><RealNum Name="g"><Value>0.5</Value></RealNum><RealNum Name="b"><Value>0</Value></RealNum>'
            . '<Boolean Name="b_on"><Value>1</Value></Boolean></Parameters>', self::XML);
        $r = (new Engine(contextFile: null))->run('', $src, 'ui', ParameterSet::fromXml($xml));
        self::assertNull($r->error);
        $d = DialogBuilder::fromResult($r);
        self::assertSame([], $d['unsupported']);
        [$c1, $c2, $s1, $s2, $p1, $p2, $list] = $d['elements'];
        self::assertSame(['type' => 'color', 'x' => 30.0, 'y' => 150.0, 'w' => 35.0, 'h' => 20.0],
            array_intersect_key($c1, ['type' => 1, 'x' => 1, 'y' => 1, 'w' => 1, 'h' => 1]));
        self::assertSame(['R', 'G', 'B'], array_column($c1['params'], 'name'));
        self::assertSame([['name' => 'FARBE', 'idx' => [1, 1]], ['name' => 'FARBE', 'idx' => [1, 2]], ['name' => 'FARBE', 'idx' => [1, 3]]], $c2['params']);
        self::assertSame(['slider', 'ART', 10, 1], [$s1['type'], $s1['param']['name'], $s1['segments'], $s1['style']]);
        self::assertSame(['name' => 'B_SIDE', 'idx' => [2]], $s2['param']);
        self::assertSame(['pushcheck', 'B_ON', 'An', true, 'Schalter'], [$p1['type'], $p1['param']['name'], $p1['text'], $p1['frame'], $p1['tooltip']]);
        self::assertSame(['name' => 'B_SIDE', 'idx' => [3]], $p2['param']);
        // list rows sorted by id; the values are chosen in popups (hidden id + text with storeHiddenId)
        self::assertSame(['B_SIDE', 'ART'], array_map(fn ($it) => $it['param']['name'], $list['items']));
        self::assertSame([['value' => 0.0, 'path' => ['nein']], ['value' => 1.0, 'path' => ['ja']]], $list['items'][0]['popup']['options']);
        self::assertSame([['value' => 'Holz', 'path' => ['Holz']], ['value' => 'Stahl', 'path' => ['Stahl']]], $list['items'][1]['popup']['options']);
        self::assertSame('Art', $list['items'][1]['text']);
    }

    public function testPagesElementsReferencesAndTooltips(): void
    {
        $src = <<<'GDL'
            UI_DIALOG "Test", 480, 280
            UI_CURRENT_PAGE seite
            UI_BUTTON UI_FUNCTION, "Seite 1", 2, 2, 70, 20, -1
            UI_PAGE 1, -1, "Geometrie", ""
            UI_STYLE 0, 1
            UI_OUTFIELD "Breite", 10, 40, 100, 16, 1
            UI_PAGE 2, -1, "Wangen", ""
            FOR i = 1 TO 3
                UI_INFIELD{2} b_side[i], 20 * i, 80, 20, 20 UI_TOOLTIP "Seite " + STR(i, 1, 0)
            NEXT i
            UI_INFIELD{3} "art", 340, 40, 130, 16, 8, "", 0, 0, 0, 0, 0, 0, "", "Holz", 1, "", "Stahl", 2
            UI_TEXTSTYLE_INFIELD "art", 7, 240, 112, 25, 16
            GDL;
        $r = (new Engine(contextFile: null))->run('', $src, 'ui', ParameterSet::fromXml(self::XML));
        self::assertNull($r->error);
        $d = DialogBuilder::fromResult($r);

        self::assertSame(['Test', 480, 280, 2], [$d['title'], $d['width'], $d['height'], $d['currentPage']]);
        self::assertSame(['Geometrie', 'Wangen'], [$d['pages'][1]['title'], $d['pages'][2]['title']]);

        $button = $d['elements'][0];
        self::assertSame([0, 'button', 'UI_FUNCTION', -1.0], [$button['page'], $button['type'], $button['kind'], $button['id']]);

        $out = $d['elements'][1];
        self::assertSame([1, 'Breite', 1, ['size' => 0, 'face' => 1]], [$out['page'], $out['text'], $out['align'], $out['style']]);

        $refs = array_values(array_filter($d['elements'], fn ($e) => $e['type'] === 'in' && $e['variant'] === 2));
        self::assertCount(3, $refs);
        self::assertSame(['name' => 'B_SIDE', 'idx' => [2]], $refs[1]['param']);
        self::assertSame('Seite 2', $refs[1]['tooltip']);

        $list = array_values(array_filter($d['elements'], fn ($e) => $e['type'] === 'in' && $e['variant'] === 3))[0];
        self::assertSame([['picture' => '', 'text' => 'Holz', 'value' => 1.0], ['picture' => '', 'text' => 'Stahl', 'value' => 2.0]], $list['items']);
        self::assertSame(8, $list['method']);

        $ts = array_values(array_filter($d['elements'], fn ($e) => $e['type'] === 'textstyle'))[0];
        self::assertSame([7, 240.0, 112.0, 25.0, 16.0], [$ts['mask'], $ts['x'], $ts['y'], $ts['w'], $ts['h']]);
    }

    public function testDialogIsAtLeastTheArchicadArea(): void
    {
        // measured in Archicad 30 (2026-12-17): the settings area is at least 480 × 266 — the drawing stamp of the
        // AC 30 library declares 444 × 296 and places its style buttons up to x = 455
        $size = function (string $dialog): array {
            $r = (new Engine(contextFile: null))->run('', "$dialog\nUI_OUTFIELD \"x\", 5, 5, 50, 15\n", 'ui', ParameterSet::fromXml(self::XML));
            $d = DialogBuilder::fromResult($r);

            return [$d['width'], $d['height']];
        };
        self::assertSame([480, 296], $size('UI_DIALOG "Stempel", 444, 296'));
        self::assertSame([480, 266], $size('UI_DIALOG "Alt", 310, 200'));
        self::assertSame([600, 410], $size('UI_DIALOG "Groß", 600, 410'));
        self::assertSame([480, 266], $size('UI_DIALOG "Ohne Größe"'));
    }
}
