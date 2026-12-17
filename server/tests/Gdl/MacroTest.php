<?php

declare(strict_types=1);

namespace GdlWeb\Tests\Gdl;

use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\MacroLibrary;
use GdlWeb\Gdl\ParameterSet;
use GdlWeb\Gdl\RunResult;
use PHPUnit\Framework\TestCase;

final class MacroTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/gdlweb-macro-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    /** @param array<string, string> $scripts type → source; $params: name → [type, value] */
    private function part(string $name, array $scripts, array $params): string
    {
        $dir = "$this->tmp/$name";
        mkdir($dir);
        $files = ['master' => '1-Master-Script.gdl', '2d' => '3-2D-Script.gdl', '3d' => '4-3D-Script.gdl', 'parameter' => '2-Parameter-Script.gdl'];
        foreach ($scripts as $type => $src) {
            file_put_contents("$dir/{$files[$type]}", $src);
        }
        file_put_contents("$dir/Parameters.xml", self::xml($params));

        return $dir;
    }

    private static function xml(array $params): string
    {
        $out = '<ParamSection><Parameters>';
        foreach ($params as $name => [$type, $value]) {
            $out .= "<$type Name=\"$name\"><Description><![CDATA[\"$name\"]]></Description><Value>" . ($type === 'String' ? "<![CDATA[\"$value\"]]>" : $value) . "</Value></$type>";
        }

        return $out . '</Parameters></ParamSection>';
    }

    private function exec(string $script, array $params = ['A' => ['Length', '1'], 'B' => ['Length', '1']], string $type = '3d', bool $expectError = false): RunResult
    {
        $engine = new Engine(contextFile: null);
        $engine->useMacros(new MacroLibrary([
            'Leg' => $this->part('Leg', [
                'master' => "h = zzyzx * 2\n",
                '3d' => "BLOCK a, b, h\nPEN 7\nADDZ 1\nBLOCK 1, 1, 1\nDEL TOP\nBLOCK 2, 2, 2\nEND a * 10, txt\n",
            ], ['A' => ['Length', '0.1'], 'B' => ['Length', '0.2'], 'ZZYZX' => ['Length', '1'], 'txt' => ['String', 'leg']]),
            'Calc' => $this->part('Calc', [
                '3d' => "DIM r[2][2]\nr[1][1] = 1 : r[1][2] = 2 : r[2][1] = 3 : r[2][2] = 4\nEND r, 99\n",
            ], ['A' => ['Length', '0']]),
            'Self' => $this->part('Self', ['3d' => "CALL \"Self\"\n"], []),
            'Words' => $this->part('Words', ['master' => "DICT w\nw.de.tuer = \"Tür\"\nEND w\n"], []),
            'Empty' => $this->part('Empty', ['3d' => "DIM e[], two[]\ntwo[1] = 1 : two[2] = 2\nIF rt = 0 THEN END e\nEND two\n"], ['rt' => ['RealNum', '0']]),
        ]));
        $result = $engine->run('', $script, $type, ParameterSet::fromXml(self::xml($params)));
        if (!$expectError) {
            self::assertNull($result->error, json_encode($result->error));
        }

        return $result;
    }

    private static function blocks(RunResult $r): array
    {
        return array_values(array_map(fn ($e) => [$e['args'], $e['attrs']['pen'], round($e['m'][3], 6), round($e['m'][11], 6)], array_filter($r->elements, fn ($e) => $e['cmd'] === 'BLOCK')));
    }

    public function testNamedParametersDefaultsAndCallerCoordinates(): void
    {
        $r = $this->exec("ADDX 5\nCALL \"Leg\" PARAMETERS a = 0.5\nBLOCK 9, 9, 9\n");
        $b = self::blocks($r);
        // macro: a from the call, b and zzyzx from its own defaults, master ran first (h = 2)
        self::assertSame([[0.5, 0.2, 2.0], 1.0, 5.0, 0.0], $b[0]);
        // ADDZ inside the macro, DEL TOP returns to the caller's system (x = 5), not to the origin
        self::assertSame(1.0, $b[1][3]);
        self::assertSame([[2.0, 2.0, 2.0], 7.0, 5.0, 0.0], $b[2]);
        // caller: macro's PEN 7 does not leak, caller's ADDX still active
        self::assertSame([[9.0, 9.0, 9.0], 1.0, 5.0, 0.0], $b[3]);
    }

    public function testParametersAllAndOverride(): void
    {
        $r = $this->exec("a = 0.7\nCALL \"Leg\" PARAMETERS ALL b = 0.3\n");
        self::assertEqualsWithDelta([0.7, 0.3, 2.0], self::blocks($r)[0][0], 1e-12); // literals as Archicad reads them
    }

    public function testReturnedParameters(): void
    {
        $r = $this->exec("CALL \"Leg\" PARAMETERS a = 0.5 RETURNED_PARAMETERS x, s, z\nPRINT x, s, z\n");
        self::assertSame('5 leg 0', $r->prints[0]['text']);
    }

    public function testReturnedArrayFlattensIntoDynamicArray(): void
    {
        $r = $this->exec("DIM v[]\nCALL \"Calc\" PARAMETERS RETURNED_PARAMETERS v\nPRINT v[1], v[4], v[5], VARDIM1(v)\n");
        self::assertSame('1 4 99 5', $r->prints[0]['text']);
    }

    public function testReturnedDictionary(): void
    {
        $r = $this->exec("DICT d\nCALL \"Words\" PARAMETERS RETURNED_PARAMETERS d\nPRINT d.de.tuer\n");
        self::assertSame('Tür', $r->prints[0]['text']);
    }

    public function testOldFormLetters(): void
    {
        $r = $this->exec("CALL \"Leg\", 0.4, , 3\n");
        $b = self::blocks($r);
        self::assertSame([0.4, 0.0, 2.0], $b[0][0]);
        self::assertNotEmpty(array_filter($r->warnings, fn ($w) => str_contains($w['message'], 'kein Parameter C')));
    }

    /** AC 27: values without names after PARAMETERS stop the script ("Missing parameter name(s)", -checkall 2026-10-08). */
    public function testParametersWithoutNamesAreAnError(): void
    {
        $r = $this->exec("CALL \"Leg\" PARAMETERS 0.6, DEFAULT, 2\n", expectError: true);
        self::assertStringContainsString('Fehlende Parameternamen', $r->error['message'] ?? '');
        self::assertSame(1, $r->error['line'] ?? null);
    }

    public function testLibraryGlobalFromTableAndFromLibraryPart(): void
    {
        $engine = new Engine(contextFile: null);
        $engine->useMacros(new MacroLibrary(['My_MVO' => $this->part('My_MVO', [], ['int_lod' => ['Integer', '50']])]));
        $r = $engine->run('', "ok1 = LIBRARYGLOBAL(\"LG_DWSymbSettings\", \"iDoorMVODetlevel3D\", d3)\n"
            . "ok2 = LIBRARYGLOBAL(\"My_MVO\", \"int_lod\", lod)\nok3 = LIBRARYGLOBAL(\"Fehlt\", \"x\", y)\nPRINT ok1, d3, ok2, lod, ok3\n", '3d', ParameterSet::empty());
        self::assertSame('1 2 1 50 0', $r->prints[0]['text']);
    }

    public function testMissingMacroWarnsAndRecursionStops(): void
    {
        $r = $this->exec("CALL \"Gibtsnicht\" PARAMETERS a = 1\nBLOCK 1, 1, 1\n");
        self::assertCount(1, self::blocks($r));
        self::assertStringContainsString('nicht gefunden', $r->warnings[0]['message']);

        $engine = new Engine(contextFile: null);
        $engine->useMacros(new MacroLibrary(['Self' => "$this->tmp/Self"]));
        $res = $engine->run('', "CALL \"Self\"\n", '3d', ParameterSet::empty());
        self::assertStringContainsString('zu tief verschachtelt', $res->error['message']);
        self::assertStringContainsString('Makro Self', $res->error['script']);
    }

    /**
     * Measured with the AC 27 compiler (2026-10-09, door library): an empty return leaves the target array as it
     * was, returned values replace it; "PARAMETERS ALL, name = value" (comma after ALL) is valid.
     */
    public function testEmptyReturnKeepsArrayAndCommaAfterAll(): void
    {
        $r = $this->exec("DIM arr[], typ[]\narr[1] = \"noPages\"\ntyp[1] = 7 : typ[2] = 8 : typ[3] = 9\n"
            . "CALL \"Empty\" PARAMETERS ALL, rt = 0, RETURNED_PARAMETERS arr\nPRINT VARDIM1(arr), arr[1]\n"
            . "CALL \"Empty\" PARAMETERS ALL, rt = 1, RETURNED_PARAMETERS typ\nPRINT VARDIM1(typ), typ[1], typ[2]\n");
        self::assertSame(['1 noPages', '2 1 2'], array_map(fn ($p) => $p['text'], $r->prints));
    }
}
