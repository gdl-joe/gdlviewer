<?php

declare(strict_types=1);

namespace GdlWeb\Tests\Gdl;

use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\Geometry\Scene3D;
use GdlWeb\Gdl\Locale;
use GdlWeb\Gdl\ParameterSet;
use GdlWeb\Gdl\StrFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** STR(format, value) / STR{2} — examples of selfGDL STR and STR{2} (German separators). */
final class StrFormatTest extends TestCase
{
    public static function examples(): array
    {
        return [
            ['%.3m', 2.54, '2,540'], ['%.1cm', 2.54, '254,0'], ['%.0mm', 2.54, '2.540'], ['%.2fi', 2.54, '100"'],
            ['%.2di', 2.54, '100,00"'], ['%.4df', 2.54, "8,3333'"], ['%.0sqcm', 1, '10.000'], ['%.4sqf', 1, '10,7639'],
            ['%.0cucm', 0.5, '500.000'], ['%.1cui', 0.5, '30.511,9'], ['%.1gal', 0.5, '132,1'], ['%7.4rad', 180, ' 3,1416R ' /* measured AC 27, lauf 3 (selfGDL: "3,1416R") */],
            ['%-8', 12.75, '12,750  '], ['%8.0', 12.75, '      13'], ['%.3', 0.1815, '0,182'], ['%+.2', 12.75, '+12,75'],
            ['%#.2', 0.75, '75'], ['%#.4', 0.75, '7.500'], ['%^10.2', 1275, '   1275.00'], ['%10.2', 1275, '   1.275,00'],
            ['%', 0, '0,000'], ['%~', 0, '0'], ['', 0.5, '500'], ['%~0.2mm', 1.5, '1.500'], ['%0.64fi', 0.0127, '1/2"'],
        ];
    }

    #[DataProvider('examples')]
    public function testFormat(string $format, float $value, string $expected): void
    {
        self::assertSame($expected, StrFormat::format($format, $value, Locale::german(), 0)[0]);
    }

    public function testIntervalsAndRequests(): void
    {
        $r = (new Engine(contextFile: null))->run('', <<<'GDL'
            s1 = STR{2}("%*25.1", 1.2738, iv1)
            s2 = STR{2}("%*45.1", 1.2738, iv2)
            n = REQUEST("Linear_dimension", "", fmt)
            PRINT s1 + "|" + iv1 + "|" + s2 + "|" + iv2 + "|" + STR(fmt, 1.25)
            GDL, '2d', ParameterSet::empty());
        self::assertNull($r->error);
        // the unit format comes from resources/units.json (default "%.2m")
        self::assertSame('  1,2|75|  1,2|74|1,25', $r->prints[0]['text']);
    }

    public function testPlanCommandsOfTheMasterScriptAreNoMissing3dCommands(): void
    {
        $r = (new Engine(contextFile: null))->run("TEXT2 0, 0, \"x\"\n", "BLOCK 1, 1, 1\n", '3d', ParameterSet::empty());
        self::assertSame([], Scene3D::fromResult($r)['unsupported']);
    }

    public function testUnclosedStringEndsAtTheLineEnd(): void
    {
        // measured with the AC 27 compiler (-checkall): the string closes at the line end, trailing blanks dropped
        $r = (new Engine(contextFile: null))->run('', "t = \"A\"\nt = t + \"XY  \nt = t + \"B\"\nPRINT t\n", '2d', ParameterSet::empty());
        self::assertNull($r->error);
        self::assertSame('AXYB', $r->prints[0]['text']);
    }
}
