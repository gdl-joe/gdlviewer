<?php

declare(strict_types=1);

namespace GdlWeb\Tests\Gdl;

use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\ParameterSet;
use GdlWeb\Gdl\RunResult;
use PHPUnit\Framework\TestCase;

/**
 * Language features found in real libraries (bin/library-scan.php).
 * Each script reports its results via PRINT.
 */
final class InterpreterTest extends TestCase
{
    private function run2d(string $script): RunResult
    {
        $r = (new Engine(contextFile: null))->run('', $script, '2d', ParameterSet::empty());
        self::assertNull($r->error, 'Fehler: ' . json_encode($r->error, JSON_UNESCAPED_UNICODE));

        return $r;
    }

    /** @return list<string> */
    private function prints(string $script): array
    {
        return array_map(fn ($p) => $p['text'], $this->run2d($script)->prints);
    }

    public function testPowerIsLeftAssociativeAndBindsTighterThanSign(): void
    {
        self::assertSame(['64', '-4'], $this->prints("PRINT 2^3^2\nPRINT -2^2"));
    }

    public function testLetIsAnAssignment(): void
    {
        // selfGDL LET: optional keyword in front of an assignment (door object: "let hoek2=2*asn(…)")
        self::assertSame(['50', 'F90', '7'], $this->prints("LET anzahl=25*2\nlet typ = \"F\" + \"90\"\nDIM w[2]\nLET w[2] = 7\nPRINT anzahl\nPRINT typ\nPRINT w[2]"));
    }

    public function testEqualityToleranceIsAbsolute(): void
    {
        self::assertSame(['1', '0', '0'], $this->prints("PRINT (1=1.000001)\nPRINT (1=1.00001)\nPRINT (1000000=1000000.1)"));
    }

    public function testStringDelimitersAndImperialNumbers(): void
    {
        self::assertSame(['a', 'b', 'c', '3.6576', '1.6256'], $this->prints("PRINT \"a\"\nPRINT 'b'\nPRINT `c`\nPRINT 12'\nPRINT 5' 4\""));
    }

    public function testCommentInsideStringAndContinuations(): void
    {
        $src = "s = \"Hallo ! kein Kommentar\" ! Kommentar\nPRINT s\nt = \"Teil 1 \\\n  Teil 2\"\nPRINT t\nPRINT 1 +\\\n 2\nPRINT MAX(1,\n  5)";
        self::assertSame(['Hallo ! kein Kommentar', 'Teil 1   Teil 2', '3', '5'], $this->prints($src));
    }

    public function testControlFlow(): void
    {
        $src = <<<'GDL'
            n = 0
            FOR i = 1 TO 3
                IF i = 2 THEN GOSUB "add"
            NEXT i
            IF n > 0 GOSUB "add"
            k = 0
            DO
                k = k + 1
            WHILE k < 3
            REPEAT
                k = k + 10
            UNTIL k > 20
            PRINT n, i, k
            END
            "add":
                n = n + 1
            RETURN
            GDL;
        self::assertSame(['2 4 23'], $this->prints($src));
    }

    public function testDictionaries(): void
    {
        $src = <<<'GDL'
            DICT p
            p.x = 1
            p.list[2].name = "zwei"
            q = p
            q.x = 5
            PRINT p.x, q.x, p.list[2].name, HASKEY(p.y), HASKEY(p.x)
            GDL;
        self::assertSame(['1 5 zwei 0 1'], $this->prints($src));
    }

    public function testDynamicArraysAndBuffer(): void
    {
        $src = "DIM a[]\na[4] = 7\nPUT 1, 2, 3\nPRINT VARDIM1(a), a[4], NSP\nPRINT MAX(GET(3))\nPRINT NSP";
        self::assertSame(['4 7 3', '3', '0'], $this->prints($src));
    }

    public function testCommandClausesAreParsed(): void
    {
        $src = "ADD2 1, 2\nHOTSPOT2 0, 0, 1 : PEN 3\nPROJECT2{3} 3, 270, 2, 8,\n  PARAMETERS a = 1, b = 2\nUI_BUTTON UI_LINK, \"x\", 0, 0, 10, 10, 1, \"https://example.com\" UI_TOOLTIP \"Hilfe\"\nDEL 1";
        $r = $this->run2d($src);
        self::assertSame(['HOTSPOT2', 'PROJECT2', 'UI_BUTTON'], array_column($r->elements, 'cmd'));
        self::assertSame(1.0, $r->elements[0]['m'][3], 'ADD2 1,2 verschiebt x um 1');
        self::assertSame(3.0, $r->elements[1]['attrs']['pen']);
    }

    public function testRuntimeErrorsCarryScriptAndLine(): void
    {
        $r = (new Engine(contextFile: null))->run("a = 1", "b = 2\nc = a / 0", '2d', ParameterSet::empty());
        self::assertSame(['script' => '2d', 'line' => 2, 'message' => 'Division durch Null'], $r->error);
    }

    /** selfGDL IF…THEN…ELSE…ENDIF: "ELSE statement" on one line closes the block without ENDIF (AC 27 compiles it, Balcony_UI) */
    public function testElseWithStatementClosesTheBlock(): void
    {
        self::assertSame(['a', 'c'], $this->prints("IF 1 THEN\nPRINT \"a\"\nELSE PRINT \"b\"\nPRINT \"c\""));
        self::assertSame(['b', 'c'], $this->prints("IF 0 THEN\nPRINT \"a\"\nELSE PRINT \"b\"\nPRINT \"c\""));
        // ELSE IF … THEN block: the outer IF closes with the inner ENDIF
        self::assertSame(['b', 'c'], $this->prints("IF 0 THEN\nPRINT \"a\"\nELSE IF 1 THEN\nPRINT \"b\"\nENDIF\nPRINT \"c\""));
        self::assertSame(['c'], $this->prints("IF 0 THEN\nPRINT \"a\"\nELSE IF 0 THEN\nPRINT \"b\"\nENDIF\nPRINT \"c\""));
        // nested inside another block, ordinary ELSE … ENDIF unchanged
        self::assertSame(['x', 'b', 'y'], $this->prints("IF 1 THEN\nPRINT \"x\"\nIF 0 THEN\nPRINT \"a\"\nELSE PRINT \"b\"\nPRINT \"y\"\nELSE\nPRINT \"z\"\nENDIF"));
    }

    /** Whole-array assignment, measured with the AC 27 compiler (2026-10-09): a dynamic target stays dynamic. */
    public function testArrayAssignmentKeepsDynamicTargetsDynamic(): void
    {
        $script = "DIM e[][], s2[1][1]\ns2[1][1] = 7\ne[2][3] = 1\ne = s2\nPRINT VARDIM1(e), VARDIM2(e), e[1][1]\ne[1][2] = 5\ne[3][3] = 6\nPRINT VARDIM1(e), VARDIM2(e), e[1][2], e[3][3]";
        self::assertSame(['1 1 7', '3 3 5 6'], $this->prints($script));
        $r = (new Engine(contextFile: null))->run('', "DIM g[2][2], h[][]\nh[5][5] = 2\ng = h", '2d', ParameterSet::empty());
        self::assertSame(3, $r->error['line'] ?? null);
    }

    /** Arrays inside dictionaries (Reference VARDIM2, example 4; Graphisoft macros of Archicad 28+). */
    public function testVardimOfAnArrayInADictionary(): void
    {
        $src = <<<'GDL'
            DICT d
            d.list[1] = 1
            d.list[2] = 2
            d.list[4] = 3
            d.ui.values[3] = 7
            d.grid[2][5] = 1
            d.grid[1][1] = 1
            PRINT VARDIM1(d.list), VARDIM1(d.ui.values), VARDIM1(d.grid), VARDIM2(d.grid)
            GDL;
        $this->assertSame(['4 3 2 5'], $this->prints($src));
    }

    /** d.list = array: the whole array goes into the dictionary, the variable d stays a dictionary. */
    public function testWholeArrayIntoADictionary(): void
    {
        $src = <<<'GDL'
            DIM a[], t[3]
            a[1] = 5 : a[3] = 7
            t[1] = "x" : t[2] = "y" : t[3] = "z"
            DICT d
            d.ui.values = a
            d.ui.texts = t
            d.ui.icons[2] = 1
            PRINT VARDIM1(d.ui.values), d.ui.values[2], d.ui.values[3], d.ui.texts[3], VARDIM1(d.ui.icons)
            GDL;
        $this->assertSame(['3 0 7 z 2'], $this->prints($src));
    }

    /** Fractional inches as Graphisoft's scripts write them (Archicad 28+ furniture). */
    public function testFractionalInches(): void
    {
        $src = <<<'GDL'
            b = 1
            PRINT 1/2", b-1/2", 8 1/2", 0'-3 5/32", 5'-1/2", 5' 4", 5'-4", 12'
            PRINT 1/2, 3 * 2", 2"
            GDL;
        $f = fn (float $m) => (string) round($m, 6);
        $out = $this->prints($src);
        $this->assertSame(implode(' ', array_map($f, [0.0127, 1 - 0.0127, 0.2159, 3.15625 * 0.0254, 1.5367, 1.6256, 1.6256, 3.6576])), implode(' ', array_map(fn ($v) => $f((float) $v), explode(' ', $out[0]))));
        // plain division and numbers without a unit stay as they were
        $this->assertSame('0.5 0.1524 0.0508', implode(' ', array_map(fn ($v) => $f((float) $v), explode(' ', $out[1]))));
    }

    /** _("…") is a localized string (Archicad 25+): without a dictionary the text itself. */
    public function testLocalizedStringWithoutAndWithTranslation(): void
    {
        $this->assertSame(['by MVO 2D-Darstellung'], $this->prints('PRINT _(`by MVO`), _("2D-Darstellung")'));
        $engine = new Engine(contextFile: null);
        $engine->texts = ['by MVO' => 'nach MVO'];
        $r = $engine->run('', 'PRINT _("by MVO")', '2d', ParameterSet::empty());
        $this->assertSame(['nach MVO'], array_map(fn ($p) => $p['text'], $r->prints));
    }
}
