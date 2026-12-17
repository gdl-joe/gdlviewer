<?php

declare(strict_types=1);

namespace GdlWeb\Tests;

use GdlWeb\Dev\ReleaseCheck;
use GdlWeb\Storage\ObjectStore;
use PHPUnit\Framework\TestCase;

final class ReleaseCheckTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/gdlweb-release-' . bin2hex(random_bytes(4));
        mkdir("$this->tmp/src/Probe", 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    private function object(array $scripts): ObjectStore
    {
        foreach (ObjectStore::SCRIPT_FILES as $type => $file) {
            file_put_contents("$this->tmp/src/Probe/$file", $scripts[$type] ?? '');
        }
        file_put_contents("$this->tmp/src/Probe/Parameters.xml", '<ParamSection><Parameters>'
            . '<Integer Name="n"><Description><![CDATA["Anzahl"]]></Description><Value>2</Value></Integer>'
            . '<Boolean Name="b"><Description><![CDATA["Schalter"]]></Description><Value>0</Value></Boolean>'
            . '<Length Name="h"><Description><![CDATA["Höhe"]]></Description><Value>1</Value></Length>'
            . '<Length Name="versteckt"><Description><![CDATA["intern"]]></Description><Flags><ParFlg_Hidden/></Flags><Value>1</Value></Length>'
            . '</Parameters></ParamSection>');
        $store = new ObjectStore("$this->tmp/objects");
        $store->import("$this->tmp/src/Probe", 'probe');

        return $store;
    }

    public function testFindsErrorsWithTheValuesThatCauseThem(): void
    {
        $store = $this->object([
            'parameter' => "VALUES \"n\" RANGE [0, 5]\n",
            '3d' => "x = h / n\nBLOCK 1, 1, x\nIF b THEN\n\tPRISM_ 3, 1, 0, 0\nENDIF\nBLOCK 1, 1, 1 / versteckt\n",
        ]);
        $r = (new ReleaseCheck($store, 'probe'))->run(10);

        self::assertSame([], $r['defaultErrors']);
        $where = array_map(fn ($p) => [$p['line'], $p['example']], $r['problems']);
        // n = 0 (lower limit of the range) divides by zero in line 1
        self::assertContains([1, ['n' => 0.0]], $where);
        // b = 1 reaches the PRISM_ with too few points in line 4
        self::assertContains(4, array_column($r['problems'], 'line'));
        // hidden parameters are not tried (versteckt = 0 would divide by zero in line 6)
        self::assertNotContains(6, array_column($r['problems'], 'line'));
        self::assertSame(3, $r['parameters']); // n, b, h — not the hidden one
    }

    public function testCleanObjectHasNoProblems(): void
    {
        $store = $this->object(['3d' => "BLOCK 1, 1, MAX(h, 0.01)\n"]);
        $r = (new ReleaseCheck($store, 'probe'))->run(5);

        self::assertSame([], $r['problems']);
        self::assertGreaterThan(5, $r['cases']);
    }
}
