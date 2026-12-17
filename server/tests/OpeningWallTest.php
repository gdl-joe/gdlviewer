<?php

declare(strict_types=1);

namespace GdlWeb\Tests;

use GdlWeb\Service\ModelService;
use GdlWeb\Storage\ObjectStore;
use PHPUnit\Framework\TestCase;

/** Wall piece around doors and windows (ModelService::openingWall). */
final class OpeningWallTest extends TestCase
{
    private const string WINDOW_DOOR = 'F6AE9687-2BC7-4D47-88C9-8F793E1DE2D6';

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/gdlweb-wall-' . bin2hex(random_bytes(4));
        mkdir("$this->tmp/src/opening", 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    private function scene(string $script3d, array $ancestry, string $script2d = '', string $view = '3d', string $wall = '',
        string $moreParams = '', array $values = [], string $paramScript = '', array $place = []): array
    {
        $dir = "$this->tmp/src/opening";
        foreach (ObjectStore::SCRIPT_FILES as $type => $file) {
            file_put_contents("$dir/$file", match ($type) { '3d' => $script3d, '2d' => $script2d, 'parameter' => $paramScript, default => '' });
        }
        file_put_contents("$dir/" . ObjectStore::PARAMETERS_FILE, '<?xml version="1.0" encoding="UTF-8"?><ParamSection><Parameters>'
            . '<Length Name="A"><Description><![CDATA["Breite"]]></Description><Value>1</Value></Length>'
            . '<Length Name="B"><Description><![CDATA["Höhe"]]></Description><Value>2</Value></Length>'
            . '<Length Name="ZZYZX"><Description><![CDATA[""]]></Description><Value>0</Value></Length>'
            . $moreParams . '</Parameters></ParamSection>');
        $store = new ObjectStore("$this->tmp/objects");
        $store->import($dir, 'opening', ['wallOpening' => true, 'ancestry' => $ancestry]);

        $r = (new ModelService($store))->build('opening', $values, '', 0.0, null, [$view], $wall, $place);

        return $r[$view === '3d' ? 'scene' : 'plan'] + ['walls' => $r['walls'] ?? null, 'place' => $r['place'] ?? null];
    }

    public function testDoorGetsAWallWithTheNominalHole(): void
    {
        $s = $this->scene("ADD -A/2, 0, 0\nBLOCK A, B, 0.05\nDEL 1\n", [self::WINDOW_DOOR, ModelService::DOOR_GUID]);
        $walls = array_values(array_filter($s['bodies'], fn ($b) => !empty($b['wall'])));
        self::assertCount(3, $walls); // skins of the context wall: plaster, brick, plaster
        $hole = $s['cuts'][$walls[0]['cuts'][0]];
        self::assertSame([[[-0.5, 0.0], [0.5, 0.0], [0.5, 2.0], [-0.5, 2.0]]], $hole['contours']); // A × B
        self::assertNull($hole['s0']);
        self::assertNull($hole['s1']);
        self::assertSame('*', $hole['mat']); // the reveal shows each skin's own surface
        self::assertArrayNotHasKey('cuts', $s['bodies'][0]); // the door itself is not cut
        self::assertArrayNotHasKey('wallCuts', $s);
        // door: the wall starts at the floor (y = 0 → z = 0 after standing it up)
        self::assertEqualsWithDelta(0.001, $walls[0]['m'][11], 1e-9); // 1 mm above: no skin where a hole starts at the floor
    }

    public function testWallholeReplacesTheNominalHoleAndTheSillHeightLiftsTheOpening(): void
    {
        $s = $this->scene("BLOCK 0.1, 0.1, 0.1\nWALLHOLE 4, 1, -0.4,0.1,15, 0.4,0.1,15, 0.4,1.9,15, -0.4,1.9,15\n", [self::WINDOW_DOOR]);
        $walls = array_values(array_filter($s['bodies'], fn ($b) => !empty($b['wall'])));
        self::assertCount(1, $walls[0]['cuts']);
        self::assertSame([[[-0.4, 0.1], [0.4, 0.1], [0.4, 1.9], [-0.4, 1.9]]], $s['cuts'][$walls[0]['cuts'][0]]['contours']);
        self::assertEqualsWithDelta(0.001, $walls[0]['m'][11], 1e-9); // a window without sill height stands on the floor too

        // sill height 0.9: the opening 0.9 above the floor, the wall from the floor; the scripts see the height
        $s = $this->scene("BLOCK 0.1, 0.1, 0.1\n", [self::WINDOW_DOOR], '', '3d', '', '', [], '', ['elevation' => 0.9]);
        $walls = array_values(array_filter($s['bodies'], fn ($b) => !empty($b['wall'])));
        self::assertEqualsWithDelta(0.9, $s['bodies'][0]['m'][11], 1e-9);
        self::assertEqualsWithDelta(0.0, $walls[0]['m'][11], 1e-9);
        self::assertEqualsWithDelta(['mirrored' => false, 'rotated' => false, 'flipped' => false, 'elevation' => 0.9, 'sill' => null, 'sillUsed' => 0.0], $s['place'], 1e-9);
        $plan = $this->scene('', [self::WINDOW_DOOR], "TEXT2 0, 0, GLOB_ELEVATION + 10 * WIDO_SILL_HEIGHT + 100 * SYMB_POS_Z + 0 * J_ * Z~\n",
            '2d', '', '', [], '', ['elevation' => 0.9]);
        self::assertSame('99.9', $plan['items'][0]['text']);
        // out of range: clamped
        self::assertEqualsWithDelta(0.0, ModelService::placement(['elevation' => -1])['elevation'], 1e-9);
        self::assertEqualsWithDelta(ModelService::MAX_ELEVATION, ModelService::placement(['elevation' => '99'])['elevation'], 1e-9);
    }

    public function testNoWallForOtherObjects(): void
    {
        $dir = "$this->tmp/src/opening";
        foreach (ObjectStore::SCRIPT_FILES as $type => $file) {
            file_put_contents("$dir/$file", $type === '3d' ? "BLOCK 1, 1, 1\n" : '');
        }
        file_put_contents("$dir/" . ObjectStore::PARAMETERS_FILE, '<?xml version="1.0" encoding="UTF-8"?><ParamSection><Parameters></Parameters></ParamSection>');
        $store = new ObjectStore("$this->tmp/objects");
        $store->import($dir, 'box');
        $s = (new ModelService($store))->build('box', [], '', 0.0, null, ['3d'])['scene'];
        self::assertCount(1, $s['bodies']);
    }

    public function testPlanWallSkinsAndWallParts(): void
    {
        // WALLHOLE2 with cover fill (fill_control 2), WALLBLOCK2 without fill: outlines only, never a contour
        $plan = $this->scene('', [self::WINDOW_DOOR, ModelService::DOOR_GUID],
            "WALLHOLE2 4, 2, 1, 0, 0, 0, 0, -0.6, 0, 1, 0.6, 0, 1, 0.6, -0.1, 1, -0.6, -0.1, 1\n"
            . "WALLBLOCK2 4, 1, 1, 0, 0, 0, 0, -0.5, -0.3, 1, -0.4, -0.3, 1, -0.4, -0.365, 1, -0.5, -0.365, 1\n", '2d');
        $w = $plan['wall'];
        self::assertSame([-1.1, 1.1], [$w['x0'], $w['x1']]);                 // A = 1 plus 0,6 m on each side
        self::assertEqualsWithDelta([0.0, -0.365], [$w['top'], $w['bottom']], 1e-9); // WIDO_SILL 0, context wall 36,5 cm
        self::assertCount(3, $w['skins']);
        self::assertEqualsWithDelta(-0.015, $w['skins'][0]['bottom'], 1e-9);
        self::assertArrayHasKey('end', $w['skins'][1]);
        self::assertNull($w['hole']);                         // run 9: WALLHOLE2 in the script → no default opening
        self::assertCount(1, $plan['wallParts']['holes']);
        self::assertCount(1, $plan['wallParts']['blocks']);
        self::assertCount(1, $plan['items']);                 // only the cover fill of the wall hole
        self::assertArrayNotHasKey('stroke', $plan['items'][0]);
    }

    public function testWallhole2InTheScriptReplacesTheDefaultOpening(): void
    {
        // Archicad 27, run 9 (reference/screens/archicad_lauf9_wallhole2_2026-10-08.png): case 0 runs no WALLHOLE2,
        // but its script contains one — the wall stays closed; without WALLHOLE2 (run 6) the default opening A
        $closed = $this->scene('', [self::WINDOW_DOOR, ModelService::DOOR_GUID],
            "IF 0 THEN\n  WALLHOLE2 4, 0, 1, 0, 0, 0, 0, -0.6, 0, 1, 0.6, 0, 1, 0.6, -0.1, 1, -0.6, -0.1, 1\nENDIF\n! WALLHOLE2 in a comment does not count\n", '2d');
        self::assertNull($closed['wall']['hole']);
        self::assertSame([], $closed['wallParts']['holes'] ?? []);
        $default = $this->scene('', [self::WINDOW_DOOR, ModelService::DOOR_GUID], "! WALLHOLE2\nTEXT2 0, 0, \"WALLHOLE2\"\n", '2d');
        self::assertSame([-0.5, 0.5], $default['wall']['hole']);
    }

    public function testSillDepthFollowsAcWidoSill(): void
    {
        // Archicad places the opening with the object's AC_wido_sill: the wall face moves to y = WIDO_SILL
        $sill = '<Length Name="AC_wido_sill"><Description><![CDATA["Anschlagtiefe"]]></Description><Value>0.1</Value></Length>';
        $plan = $this->scene('', [self::WINDOW_DOOR, ModelService::DOOR_GUID], "TEXT2 0, 0, WIDO_SILL\nTEXT2 0, 0, K_\n", '2d', '', $sill);
        self::assertEqualsWithDelta([0.1, -0.265], [$plan['wall']['top'], $plan['wall']['bottom']], 1e-9);
        self::assertSame(['0.1', '0.1'], [$plan['items'][0]['text'], $plan['items'][1]['text']]);
        // a value from the viewer, any case
        $plan = $this->scene('', [self::WINDOW_DOOR, ModelService::DOOR_GUID], '', '2d', '', $sill, ['ac_wido_sill' => 0.12]);
        self::assertEqualsWithDelta(0.12, $plan['wall']['top'], 1e-9);
        // set by the parameter script: the other scripts see the corrected value
        $plan = $this->scene('', [self::WINDOW_DOOR, ModelService::DOOR_GUID], "TEXT2 0, 0, WIDO_SILL\n", '2d', '', $sill, [],
            "AC_wido_sill = 0.2\nPARAMETERS AC_wido_sill = AC_wido_sill\n");
        self::assertEqualsWithDelta(0.2, $plan['wall']['top'], 1e-9);
        self::assertSame('0.2', $plan['items'][0]['text']);
        // without the parameter: the context's 0
        $plan = $this->scene('', [self::WINDOW_DOOR, ModelService::DOOR_GUID], '', '2d');
        self::assertEqualsWithDelta(0.0, $plan['wall']['top'], 1e-9);
        // WIDO_SILL given directly (GDL probe --set): also without AC_wido_sill, and before it
        $plan = $this->scene('', [self::WINDOW_DOOR, ModelService::DOOR_GUID], "TEXT2 0, 0, WIDO_SILL\n", '2d', '', '', ['WIDO_SILL' => 0.07],
            "PRINT WIDO_SILL\n");
        self::assertEqualsWithDelta(0.07, $plan['wall']['top'], 1e-9);
        self::assertSame('0.07', $plan['items'][0]['text']);
        $plan = $this->scene('', [self::WINDOW_DOOR, ModelService::DOOR_GUID], '', '2d', '', $sill, ['wido_sill' => 0.05]);
        self::assertEqualsWithDelta(0.05, $plan['wall']['top'], 1e-9);
    }

    public function testPlasterSkinsAreFinishSkins(): void
    {
        // context wall: plaster | brick | plaster — Archicad pulls finish skins into the reveal, not outwards
        $plan = $this->scene('', [self::WINDOW_DOOR, ModelService::DOOR_GUID],
            "TEXT2 0, 0, WALL_SKINS_PARAMS[1][15] + 10 * WALL_SKINS_PARAMS[2][15] + 100 * WALL_SKINS_PARAMS[3][15]\n", '2d');
        self::assertSame('101', $plan['items'][0]['text']);
    }

    public function testPositionInTheWallAsInArchicad(): void
    {
        // reference run 6: the wall stays, the opening turns; reveal face WIDO_SILL from the origin, on the
        // other side of the wall when the reveal side is flipped or the opening rotated (not both)
        $sill = '<Length Name="AC_wido_sill"><Description><![CDATA["Anschlagtiefe"]]></Description><Value>0.1</Value></Length>';
        $script = "LINE2 0, 0, 1, 0\nLINE2 0, 0, 0, 1\nTEXT2 0, 0, SYMB_MIRRORED + 10 * WIDO_REVEAL_SIDE + 100 * SYMB_ROTANGLE + 0 * E~ * V~ * W~\n";
        $plan = fn (array $place) => $this->scene('', [self::WINDOW_DOOR, ModelService::DOOR_GUID], $script, '2d', '', $sill, [], '', $place);
        $ends = fn (array $p) => [$p['items'][0]['pts'][1], $p['items'][1]['pts'][1]];   // object +x and +y in the wall's system

        $p = $plan(['flipped' => true]);
        self::assertEqualsWithDelta([0.265, -0.1], [$p['wall']['top'], $p['wall']['bottom']], 1e-9);
        self::assertEqualsWithDelta([[1, 0], [0, 1]], $ends($p), 1e-9);              // flipping does not turn the opening
        self::assertSame('10', $p['items'][2]['text']);
        self::assertSame(['mirrored' => false, 'rotated' => false, 'flipped' => true, 'elevation' => 0.0, 'sill' => null, 'sillUsed' => 0.1], $p['place']);

        // reveal depth of the menu "Lage": wins over AC_wido_sill
        $p = $plan(['sill' => '0.2']);
        self::assertEqualsWithDelta([0.2, -0.165], [$p['wall']['top'], $p['wall']['bottom']], 1e-9);
        self::assertEqualsWithDelta(0.2, $p['place']['sillUsed'], 1e-9);
        $p = $plan(['sill' => 0]);
        self::assertEqualsWithDelta([0.0, -0.365], [$p['wall']['top'], $p['wall']['bottom']], 1e-9);

        $p = $plan(['rotated' => true]);
        self::assertEqualsWithDelta([0.265, -0.1], [$p['wall']['top'], $p['wall']['bottom']], 1e-9);
        self::assertEqualsWithDelta([[-1, 0], [0, -1]], $ends($p), 1e-9);            // half round
        self::assertEqualsWithDelta(180.0, $p['items'][2]['angle'], 1e-9);
        self::assertSame('18000', $p['items'][2]['text']);

        $p = $plan(['rotated' => true, 'flipped' => true]);
        self::assertEqualsWithDelta([0.1, -0.265], [$p['wall']['top'], $p['wall']['bottom']], 1e-9);

        $p = $plan(['mirrored' => '1']);
        self::assertEqualsWithDelta([0.1, -0.265], [$p['wall']['top'], $p['wall']['bottom']], 1e-9);
        self::assertEqualsWithDelta([[-1, 0], [0, 1]], $ends($p), 1e-9);
        self::assertEqualsWithDelta(0.0, fmod($p['items'][2]['angle'] + 360, 360), 1e-9); // text stays readable
        self::assertSame('1', $p['items'][2]['text']);

        // 3D: the object turns, the wall does not
        $s = $this->scene("BLOCK 0.1, 0.1, 0.1\n", [self::WINDOW_DOOR, ModelService::DOOR_GUID], '', '3d', '', $sill, [], '', ['rotated' => true]);
        self::assertEqualsWithDelta(-1.0, $s['bodies'][0]['m'][0], 1e-9);
        $walls = array_values(array_filter($s['bodies'], fn ($b) => !empty($b['wall'])));
        self::assertEqualsWithDelta(1.0, $walls[0]['m'][0], 1e-9);
    }

    public function testWallPresetsReplaceTheContextWall(): void
    {
        // favourite "Stahlbeton 24": one skin of 24 cm, in plan and in 3D; the 2D script sees WALL_THICKNESS
        $plan = $this->scene('', [self::WINDOW_DOOR, ModelService::DOOR_GUID], "TEXT2 0, 0, WALL_THICKNESS\nTEXT2 0, 0, C_\n", '2d', 'stahlbeton-24');
        self::assertCount(1, $plan['wall']['skins']);
        self::assertEqualsWithDelta(-0.24, $plan['wall']['bottom'], 1e-9);
        self::assertSame('0.24', $plan['items'][0]['text']);
        self::assertSame('0.24', $plan['items'][1]['text']); // legacy short name C_ follows
        self::assertSame('stahlbeton-24', $plan['walls']['current']);
        self::assertGreaterThanOrEqual(6, count($plan['walls']['choices']));
        $scene = $this->scene("ADD -A/2, 0, 0\nBLOCK A, B, 0.05\nDEL 1\n", [self::WINDOW_DOOR, ModelService::DOOR_GUID], '', '3d', 'ks-wdvs-36');
        self::assertCount(4, array_filter($scene['bodies'], fn ($b) => !empty($b['wall'])));
        // unknown id: the context wall (first favourite)
        $plan = $this->scene('', [self::WINDOW_DOOR, ModelService::DOOR_GUID], '', '2d', 'gibt-es-nicht');
        self::assertCount(3, $plan['wall']['skins']);
        self::assertSame('ziegel-36-5', $plan['walls']['current']);
    }

    public function testNicheAtTheWallFaceReachesBeyondIt(): void
    {
        // reveal depth 0: the niche starts in the outer face — coplanar faces would leave a film of the outer skin
        // (a window, 2026-11-29); only that skin gets the niche 1 mm beyond its face, the others keep it
        $niche = "BLOCK 0.1, 0.1, 0.1\nWALLNICHE 4, 1, 1, 0, 0, 1, 0.05, -0.6, -0.1, 15, 0.6, -0.1, 15, 0.6, 2.1, 15, -0.6, 2.1, 15\n";
        $s = $this->scene($niche, [self::WINDOW_DOOR], '', '3d', '', '', [], '', ['sill' => 0]);
        $walls = array_values(array_filter($s['bodies'], fn ($b) => !empty($b['wall'])));
        $outer = $s['cuts'][$walls[0]['cuts'][0]];
        $brick = $s['cuts'][$walls[1]['cuts'][0]];
        self::assertEqualsWithDelta([-0.001, 0.05], [$outer['s0'], $outer['s1']], 1e-9);
        self::assertEqualsWithDelta([0.0, 0.05], [$brick['s0'], $brick['s1']], 1e-9);

        // reveal depth 0.1: the niche starts inside the wall, nothing to change
        $s = $this->scene($niche, [self::WINDOW_DOOR], '', '3d', '', '', [], '', ['sill' => 0.1]);
        $walls = array_values(array_filter($s['bodies'], fn ($b) => !empty($b['wall'])));
        self::assertSame($walls[0]['cuts'], $walls[1]['cuts']);
        self::assertEqualsWithDelta([0.0, 0.05], [$s['cuts'][$walls[0]['cuts'][0]]['s0'], $s['cuts'][$walls[0]['cuts'][0]]['s1']], 1e-9);
    }
}
