<?php

declare(strict_types=1);

namespace GdlWeb\Tests;

use GdlWeb\Service\ModelService;
use GdlWeb\Storage\ObjectStore;
use PHPUnit\Framework\TestCase;

/** PROJECT2: placement, pen and the 3D model computed again for the floor plan (GLOB_CONTEXT 2). */
final class ProjectionTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/gdlweb-proj-' . bin2hex(random_bytes(4));
        mkdir("$this->tmp/src/obj", 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    public function testProjectionModelAndPlacement(): void
    {
        $scripts = [
            '3d' => "IF GLOB_CONTEXT = 2 THEN\n\tBLOCK 1, 1, 1\nELSE\n\tBLOCK 2, 2, 2\nENDIF\n",
            '2d' => "ADD2 1, 0\nPEN 3\nPROJECT2{3} 3, 270, 2, 8\nDEL 1\nPROJECT2 3, 270, 1\n",
        ];
        foreach (ObjectStore::SCRIPT_FILES as $type => $file) {
            file_put_contents("$this->tmp/src/obj/$file", $scripts[$type] ?? '');
        }
        file_put_contents("$this->tmp/src/obj/" . ObjectStore::PARAMETERS_FILE, '<?xml version="1.0" encoding="UTF-8"?><ParamSection><Parameters></Parameters></ParamSection>');
        $store = new ObjectStore("$this->tmp/objects");
        $store->import("$this->tmp/src/obj", 'obj');
        $r = (new ModelService($store))->build('obj', [], '', 0.0, null, ['3d', '2d']);

        self::assertSame([2.0, 2.0, 2.0], $r['scene']['bodies'][0]['size']);                  // 3D window: context 3
        self::assertSame([1.0, 1.0, 1.0], $r['plan']['projectionScenes'][0]['bodies'][0]['size']); // projection: context 2
        self::assertSame(0, $r['plan']['projections'][0]['scene']);
        self::assertSame(0, $r['plan']['projections'][1]['scene']); // same values → same model
        [$first, $second] = $r['plan']['projections'];
        self::assertSame(1.0, $first['m'][3]);   // placed in the 2D system at the call (ADD2 1, 0)
        self::assertSame(3, $first['suffix']);
        self::assertSame(8, $first['status']);   // view edges
        self::assertSame(0.0, $second['m'][3]);
        self::assertNull($second['status']);
        self::assertArrayHasKey('color', $first['stroke']);
    }
    public function testParametersOfProject2AndCutFaces(): void
    {
        // Graphisoft pattern: the 3D script cuts itself, PARAMETERS select the part; CUTPLANE status 2 = normal faces
        $scripts = [
            '3d' => "IF cut THEN\n\tADDZ h\n\tCUTPLANE{2} 0, 1\n\tDEL 1\n\tCUTPLANE{2} 180, 2\nENDIF\nBLOCK 1, 1, 2\n",
            '2d' => "PROJECT2{3} 3, 270, 2, 8\nPROJECT2{3} 3, 270, 2, 2, PARAMETERS cut = 1, h = 0.5\n",
        ];
        foreach (ObjectStore::SCRIPT_FILES as $type => $file) {
            file_put_contents("$this->tmp/src/obj/$file", $scripts[$type] ?? '');
        }
        file_put_contents("$this->tmp/src/obj/" . ObjectStore::PARAMETERS_FILE, '<?xml version="1.0" encoding="UTF-8"?><ParamSection><Parameters>'
            . '<Boolean Name="cut"><Description><![CDATA[""]]></Description><Value>0</Value></Boolean>'
            . '<Length Name="h"><Description><![CDATA[""]]></Description><Value>1</Value></Length>'
            . '</Parameters></ParamSection>');
        $store = new ObjectStore("$this->tmp/objects");
        $store->import("$this->tmp/src/obj", 'obj');
        $plan = (new ModelService($store))->build('obj', [], '', 0.0, null, ['2d'])['plan'];

        self::assertSame([0, 1], array_column($plan['projections'], 'scene')); // own model for the PARAMETERS set
        self::assertSame([], $plan['projectionScenes'][0]['cuts']);
        $cuts = $plan['projectionScenes'][1]['cuts'];
        self::assertCount(2, $cuts);
        self::assertTrue($cuts[0]['section']);   // status 1: cut faces
        self::assertFalse($cuts[1]['section']);  // status 2: "wie normale Oberflächen"
        self::assertEqualsWithDelta(0.5, $cuts[0]['point'][2], 1e-9); // h = 0.5 from PARAMETERS
    }

    public function testFallingCutHeightsStopTheScriptLikeArchicad(): void
    {
        // AC 27 (-checkall, 2026-10-10): "Cutplane heights are not given in ascending order"
        foreach (ObjectStore::SCRIPT_FILES as $type => $file) {
            file_put_contents("$this->tmp/src/obj/$file", $type === '2d' ? "\nPROJECT2{4} 3, 270, 0, 2, 2, 1.0, 0.3" . str_repeat(', 0', 54) . "\n" : '');
        }
        file_put_contents("$this->tmp/src/obj/" . ObjectStore::PARAMETERS_FILE, '<?xml version="1.0" encoding="UTF-8"?><ParamSection><Parameters></Parameters></ParamSection>');
        $store = new ObjectStore("$this->tmp/objects");
        $store->import("$this->tmp/src/obj", 'obj');
        $model = (new ModelService($store, detailedErrors: true))->build('obj', [], '', 0.0, null, ['2d']);

        self::assertStringContainsString('nicht aufsteigend', json_encode($model, JSON_UNESCAPED_UNICODE));
    }

    public function testSlicesOfProject2Variants(): void
    {
        // PROJECT2{4}: two cut planes (rising, as AC 27 demands) → three slices from the bottom, 18 values each;
        // PROJECT2{2} with fill origin / direction; PROJECT2{3} status 16 → 3D hotspots
        $slice = fn (int $method, int $parts, int $pen) => "$method, $parts, 1, $pen, 0, 0, 0, 0, $pen, $pen, 1, $pen, 0, 0, 0, 0, $pen, 1";
        $scripts = [
            '3d' => "HOTSPOT 0, 0, 1\nBLOCK 1, 1, 2\n",
            '2d' => "PROJECT2{4} 3, 270, 1, 1, 2, 0.5, 1.5, " . $slice(3 + 32, 15, 1) . ', ' . $slice(2, 10, 2) . ', ' . $slice(0, 0, 3) . "\n"
                . "PROJECT2{2} 3, 270, 3 + 64, 0, 1, 2, 90\n"
                . "PROJECT2{3} 3, 270, 2, 8 + 16\n",
        ];
        foreach (ObjectStore::SCRIPT_FILES as $type => $file) {
            file_put_contents("$this->tmp/src/obj/$file", $scripts[$type] ?? '');
        }
        file_put_contents("$this->tmp/src/obj/" . ObjectStore::PARAMETERS_FILE, '<?xml version="1.0" encoding="UTF-8"?><ParamSection><Parameters></Parameters></ParamSection>');
        $store = new ObjectStore("$this->tmp/objects");
        $store->import("$this->tmp/src/obj", 'obj');
        $plan = (new ModelService($store))->build('obj', [], '', 0.0, null, ['2d'])['plan'];

        [$four, $two, $three] = $plan['projections'];
        self::assertCount(3, $four['slices']);
        self::assertSame([[null, 0.5], [0.5, 1.5], [1.5, null]], array_map(fn ($s) => [$s['lower'], $s['upper']], $four['slices']));
        self::assertSame([3, 32, 15], [$four['slices'][0]['method'], $four['slices'][0]['mods'], $four['slices'][0]['parts']]);
        self::assertSame(0, $four['slices'][2]['method']); // slice left out
        self::assertTrue($four['transparent']);
        self::assertTrue($four['hotspots']);
        self::assertSame([1, 2], [$four['slices'][0]['cut']['stroke']['lineType'], $four['slices'][1]['cut']['stroke']['lineType']]);
        // {2}: origin (1, 2), direction 90°, modifier 64 = local (here the 2D system is the identity)
        self::assertEqualsWithDelta([0.0, 1.0, -1.0, 0.0, 1.0, 2.0], $two['fill']['transform'], 1e-9);
        self::assertSame([3, 64, 15], [$two['slices'][0]['method'], $two['slices'][0]['mods'], $two['slices'][0]['parts']]);
        self::assertFalse($two['hotspots']);
        self::assertTrue($three['hotspots']);
        self::assertSame([[0.0, 0.0, 1.0]], $plan['projectionScenes'][0]['hotspots']);
    }
}
