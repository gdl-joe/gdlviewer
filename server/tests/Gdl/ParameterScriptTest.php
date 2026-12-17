<?php

declare(strict_types=1);

namespace GdlWeb\Tests\Gdl;

use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\ParameterRunner;
use GdlWeb\Gdl\ParameterSet;
use PHPUnit\Framework\TestCase;

final class ParameterScriptTest extends TestCase
{
    private const string XML = <<<'XML'
        <ParamSection><Parameters>
          <Length Name="A"><Description><![CDATA["Breite"]]></Description><Value>1</Value></Length>
          <Integer Name="n"><Description><![CDATA["Anzahl"]]></Description><Value>3</Value></Integer>
          <Integer Name="art"><Description><![CDATA["Art"]]></Description><Value>2</Value></Integer>
          <String Name="farbe"><Description><![CDATA["Farbe"]]></Description><Value><![CDATA["rot"]]></Value></String>
          <Length Name="h"><Description><![CDATA["Höhe"]]></Description><Value>0.5</Value></Length>
          <Boolean Name="b"><Description><![CDATA["Schalter"]]></Description><Value>0</Value></Boolean>
        </Parameters></ParamSection>
        XML;

    private function runParam(string $script, array $values = [], string $changed = ''): \GdlWeb\Gdl\ParameterState
    {
        $runner = new ParameterRunner(new Engine(contextFile: null));

        return $runner->run('', $script, ParameterSet::fromXml(self::XML), $values, $changed);
    }

    public function testFreeHotspotReportsEveryNameInListOrder(): void
    {
        // AC 27 (reference run 12): dragging the free point of two lengths runs the parameter script with each name
        $src = "IF GLOB_MODPAR_NAME <> \"\" THEN PARAMETERS farbe = farbe + GLOB_MODPAR_NAME + \" \"\n";
        $state = $this->runParam($src, ['farbe' => '', 'h' => 0.7, 'A' => 1.2], 'H,a');
        self::assertSame('A h ', $state->values['FARBE']);
        // one name as before
        self::assertSame('n ', $this->runParam($src, ['farbe' => ''], 'n')->values['FARBE']);
    }

    public function testFilesOfEveryRoundAreKept(): void
    {
        // pipe object: the switch writes the parts list and resets itself (PARAMETERS b = 0) — the file
        // is written in round 1 only, the second round runs with b = 0
        $src = <<<'GDL'
            IF b THEN
                ch = OPEN("TEXT", farbe + ".txt", "MODE=WO, FULLPATH")
                OUTPUT ch, 1, 0, "Stückliste"
                CLOSE ch
                PARAMETERS b = 0
            ENDIF
            GDL;
        $state = $this->runParam($src, ['b' => 1.0], 'b');
        self::assertSame(0.0, $state->values['B']);
        self::assertGreaterThanOrEqual(2, $state->rounds);
        self::assertArrayHasKey('rot.txt', $state->result->files);
        self::assertStringContainsString('Stückliste', $state->result->files['rot.txt']);
    }

    public function testValuesVariantsAreRecorded(): void
    {
        $src = <<<'GDL'
            DIM namen[]
            namen[1] = "rot" : namen[2] = "grün"
            VALUES "farbe" namen, CUSTOM
            VALUES{2} "art", 1, "Holz", 2, "Stahl"
            VALUES "n" RANGE[1, 10] STEP 1, 1
            VALUES "h", 0.25, RANGE(0.5, ), CUSTOM
            GDL;
        $state = $this->runParam($src);

        self::assertSame(['rot', 'grün'], $state->restriction('farbe')['values']);
        self::assertTrue($state->restriction('farbe')['custom']);
        self::assertSame([1.0, 2.0], $state->restriction('art')['values']);
        self::assertSame(['Holz', 'Stahl'], $state->restriction('art')['descriptions']);
        self::assertSame(['lo' => 1.0, 'loIncl' => true, 'hi' => 10.0, 'hiIncl' => true, 'stepStart' => 1.0, 'step' => 1.0], $state->restriction('n')['ranges'][0]);
        self::assertSame(['lo' => 0.5, 'loIncl' => false, 'hi' => null, 'hiIncl' => false, 'stepStart' => null, 'step' => null], $state->restriction('h')['ranges'][0]);
    }

    public function testValuesNameFollowedByNegativeValue(): void
    {
        $state = $this->runParam('VALUES{2} "art"  -87, "-87°", 45, "45°"');
        self::assertSame([-87.0, 45.0], $state->restriction('art')['values']);
    }

    public function testValuesFromBufferGetAndUse(): void
    {
        // selfgdl_STRSUB: the list comes from the buffer; GET(NSP) gives every value, not just the first
        $src = <<<'GDL'
            for i=1 to 4 : PUT i : next i
            VALUES "n" get(nsp)
            PUT 2, "Holz", 3, "Stahl"
            VALUES{2} "art" 1, "Glas", USE(4)
            VALUES "h" GET(1), 0.5
            GDL;
        $state = $this->runParam($src);

        self::assertSame([1.0, 2.0, 3.0, 4.0], $state->restriction('n')['values']);
        self::assertSame([1.0, 2.0, 3.0], $state->restriction('art')['values']);
        self::assertSame(['Glas', 'Holz', 'Stahl'], $state->restriction('art')['descriptions']);
        self::assertSame([2.0, 0.5], $state->restriction('h')['values'], 'USE leaves the values in the buffer');
    }

    public function testValues2WithArrays(): void
    {
        $src = "DIM v[], t[]\nv[1] = 1 : t[1] = \"eins\"\nv[2] = 2 : t[2] = \"zwei\"\nVALUES{2} \"art\" v, t";
        $state = $this->runParam($src);
        self::assertSame(['eins', 'zwei'], $state->restriction('art')['descriptions']);
    }

    public function testLockAndHideWithAllExcept(): void
    {
        $state = $this->runParam("LOCK \"n\", \"h\"\nHIDEPARAMETER ALL \"A\", \"art\"");
        self::assertTrue($state->isLocked('n'));
        self::assertFalse($state->isLocked('art'));
        self::assertTrue($state->isHidden('farbe'));
        self::assertFalse($state->isHidden('A'));
        self::assertFalse($state->isHidden('art'));
    }

    public function testParametersWritesBackButKeepsRunningValue(): void
    {
        // selfGDL: PARAMETERS does not change the value inside the running script
        $src = "PARAMETERS n = 7\nIF n = 3 THEN PARAMETERS h = 1.5";
        $state = $this->runParam($src);
        self::assertSame(7.0, $state->values['N']);
        self::assertSame(1.5, $state->values['H']);
    }

    public function testRunsUntilStable(): void
    {
        // second round sees n = 4 and writes art = 1 → third round stable
        $src = "IF n < 4 THEN PARAMETERS n = n + 1\nIF n = 4 THEN PARAMETERS art = 1";
        $state = $this->runParam($src);
        self::assertSame(4.0, $state->values['N']);
        self::assertSame(1.0, $state->values['ART']);
        self::assertSame(3, $state->rounds);
    }

    public function testInvalidStoredValueFallsBackToFirstListValue(): void
    {
        $state = $this->runParam('VALUES{2} "art", 1, "Holz", 2, "Stahl"', ['art' => 5]);
        self::assertSame(1.0, $state->values['ART']);
    }

    public function testUserInputSnapsToNearestAllowedValue(): void
    {
        $src = 'VALUES "n" RANGE[1, 10]';
        self::assertSame(10.0, $this->runParam($src, ['n' => 15], 'n')->values['N']);
        self::assertSame(4.0, $this->runParam($src, ['n' => 3.6], 'n')->values['N'], 'Ganzzahl wird gerundet');
    }

    public function testModparNameAndFirstOccasion(): void
    {
        $src = <<<'GDL'
            n1 = APPLICATION_QUERY("parameter_script", "firstoccasion_in_progress", first)
            IF first AND GLOB_MODPAR_NAME = "A" THEN PARAMETERS h = A / 2
            GDL;
        $state = $this->runParam($src, ['A' => 3.0], 'A');
        self::assertSame(1.5, $state->values['H']);
    }

    public function testParvalueDescription(): void
    {
        $src = "VALUES{2} \"art\", 1, \"Holz\", 2, \"Stahl\"\nPARAMETERS farbe = PARVALUE_DESCRIPTION(\"art\")";
        self::assertSame('Stahl', $this->runParam($src)->values['FARBE']);
    }
}
