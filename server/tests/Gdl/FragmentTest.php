<?php

declare(strict_types=1);

namespace GdlWeb\Tests\Gdl;

use GdlWeb\Attributes\AttributeTable;
use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\Geometry\Scene2D;
use GdlWeb\Gdl\Geometry\Symbol2D;
use GdlWeb\Gdl\MacroLibrary;
use GdlWeb\Gdl\ParameterSet;
use GdlWeb\Gdl\RunResult;
use PHPUnit\Framework\TestCase;

/** FRAGMENT2 and the drawn 2D symbol (Handbook 2.13, Reference 28 FRAGMENT2). */
final class FragmentTest extends TestCase
{
    private string $tmp;

    /** Layer 1: a line in pen 5 and a hatch with a quarter-circle edge; layer 2: a hotspot and a text. */
    private const string DRAWING = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <Symbol IsPlaceable="true">
        <Script_2D><![CDATA[]]></Script_2D>
        <Drawing Ordering="DrawQueue" SectVersion="36" SectionFlags="0" SubIdent="0">
        	<Line><DrawIndex>9</DrawIndex><Pen>5</Pen><Layer>1</Layer><Pattern>2</Pattern><InIndex>0</InIndex>
        		<BegX>0</BegX><BegY>0</BegY><EndX>2</EndX><EndY>0</EndY><IsContour>true</IsContour></Line>
        	<Hatch><DrawIndex>6</DrawIndex><FillPen>33</FillPen><Layer>1</Layer><FillPat>24</FillPat><ContPen>3</ContPen>
        		<ContVis>true</ContVis><ContLType>1</ContLType><FillBkgPen>0</FillBkgPen>
        		<Polygons><Contour>
        			<V><X>0</X><Y>1</Y><ArcAngle>1.57079632679</ArcAngle></V>
        			<V><X>-1</X><Y>0</Y></V>
        			<V><X>0</X><Y>0</Y></V>
        		</Contour></Polygons></Hatch>
        	<Hotspot><DrawIndex>9</DrawIndex><Pen>1</Pen><Layer>2</Layer><HotspotType>0</HotspotType><CoordX>3</CoordX><CoordY>4</CoordY></Hotspot>
        	<RichText><DrawIndex>10</DrawIndex><Layer>2</Layer><LocX>1</LocX><LocY>2</LocY><Ang>0</Ang><Anchor>7</Anchor>
        		<Content><Paragraph><TextStyles><TStyle><Size>2</Size><PenInd>4</PenInd><L><![CDATA["Etikett"]]></L></TStyle></TextStyles></Paragraph></Content></RichText>
        </Drawing>
        </Symbol>
        XML;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/gdlweb-fragment-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    private function part(string $name, string $script2d, bool $withDrawing): void
    {
        mkdir("$this->tmp/$name");
        file_put_contents("$this->tmp/$name/3-2D-Script.gdl", $script2d);
        file_put_contents("$this->tmp/$name/Parameters.xml", '<ParamSection><Parameters/></ParamSection>');
        if ($withDrawing) {
            file_put_contents("$this->tmp/$name/" . Symbol2D::FILE, (string) Symbol2D::extract(self::DRAWING));
        }
    }

    private function run2d(string $object, string $script): RunResult
    {
        $engine = new Engine(contextFile: null);
        $engine->useMacros(new MacroLibrary(['Obj' => "$this->tmp/Obj", 'Mak' => "$this->tmp/Mak"]));
        $engine->objectName = $object;
        $r = $engine->run('', $script, '2d', ParameterSet::empty());
        self::assertNull($r->error, json_encode($r->error));

        return $r;
    }

    public function testExtractFindsTheDrawingOnlyWithElements(): void
    {
        self::assertStringStartsWith("<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<Drawing", (string) Symbol2D::extract(self::DRAWING));
        self::assertNull(Symbol2D::extract('<Symbol><Drawing Ordering="DrawQueue"></Drawing></Symbol>'));
        self::assertNull(Symbol2D::extract('<Symbol/>'));
    }

    public function testLayerAttributesAndTransformation(): void
    {
        $this->part('Obj', '', true);
        $this->part('Mak', '', false);
        // layer 1 with the drawn attributes, moved by ADD2; DrawQueue: hatch (index 6) before line (9)
        $r = $this->run2d('Obj', "ADD2 10, 0\nFRAGMENT2 1, 0\n");
        self::assertSame(['POLY2_B', 'LINE2'], array_column($r->elements, 'cmd'));
        [$hatch, $line] = $r->elements;
        self::assertSame([0.0, 0.0, 2.0, 0.0], $line['args']);
        self::assertSame(5.0, $line['attrs']['pen']);
        self::assertSame(2.0, $line['attrs']['lineType']);
        self::assertSame(10.0, $line['m'][3]);
        self::assertSame(24.0, $hatch['attrs']['fill']);
        self::assertSame(33.0, $hatch['args'][2]);
        // quarter circle around the origin from (0, 1) to (−1, 0): every arc point 1 m from the centre
        $pts = array_chunk(array_slice($hatch['args'], 4), 3);
        foreach (array_slice($pts, 0, -3) as $p) {
            self::assertEqualsWithDelta(1.0, hypot($p[0], $p[1]), 1e-9);
        }
        self::assertSame(-1.0, end($pts)[2]); // end of contour

        // flag 1: the script's settings
        $r = $this->run2d('Obj', "PEN 7\nFRAGMENT2 1, 1\n");
        self::assertSame(7.0, $r->elements[1]['attrs']['pen']);
    }

    public function testAllLayersHotspotAndTextIntoThePlan(): void
    {
        $this->part('Obj', '', true);
        $this->part('Mak', '', false);
        $r = $this->run2d('Obj', "FRAGMENT2 ALL, 0\n");
        self::assertSame(['POLY2_B', 'LINE2', 'HOTSPOT2', 'TEXT2'], array_column($r->elements, 'cmd'));
        $plan = Scene2D::fromResult($r, AttributeTable::empty());
        self::assertCount(1, $plan['hotspots']);
        $text = array_values(array_filter($plan['items'], fn ($i) => $i['t'] === 'text'))[0];
        self::assertSame('Etikett', $text['text']);
        self::assertSame([1.0, 2.0], [$text['x'], $text['y']]);
        self::assertSame([], $plan['unsupported']);
    }

    public function testEmptyScriptShowsTheSymbolCommentsDoNot(): void
    {
        $this->part('Obj', '', true);
        $this->part('Mak', '', false);
        self::assertCount(4, $this->run2d('Obj', '')->elements);
        // a 2D script with comments only is a script: the symbol only through FRAGMENT2 (Archicad, 2026-10-10)
        self::assertCount(0, $this->run2d('Obj', "! nichts\n")->elements);
    }

    public function testMacroUsesItsOwnDrawing(): void
    {
        $this->part('Obj', '', false);
        $this->part('Mak', "FRAGMENT2 2, 0\n", true);
        $r = $this->run2d('Obj', "CALL \"Mak\"\nFRAGMENT2 ALL, 0\n");
        // the macro inserts its layer 2; the object itself has no drawing
        self::assertSame(['HOTSPOT2', 'TEXT2'], array_column($r->elements, 'cmd'));
    }
}
