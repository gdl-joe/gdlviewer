<?php

declare(strict_types=1);

namespace GdlWeb\Tests\Gdl;

use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\Geometry\Scene3D;
use GdlWeb\Gdl\ParameterSet;
use PHPUnit\Framework\TestCase;

/**
 * EXTRUDEDSHELL / REVOLVEDSHELL / REVOLVEDSHELLANGULAR against Archicad 27 (reference run 11, 2026-10-09): the
 * measuring script runs in the viewer, the extent of every case is compared with Archicad's 3D export (OBJ in
 * mm, z up). Case k lies at x = 5·k. Case 9 (negative turning angle) is a documented deviation — Archicad's end
 * faces are not radial there (reference/BEFUNDE.md). SWEEPGROUP (16–20) is computed in the browser.
 */
final class ShellTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../reference';

    public function testExtentsMatchArchicad(): void
    {
        $r = (new Engine())->run('', (string) file_get_contents(self::ROOT . '/archicad/GDLWeb-Referenz-SHELL-3D-Script.gdl'), '3d', ParameterSet::empty());
        self::assertNull($r->error, json_encode($r->error, JSON_UNESCAPED_UNICODE));
        $mine = [];
        foreach (Scene3D::fromResult($r)['bodies'] as $b) {
            if ($b['t'] !== 'mesh') {
                continue;
            }
            $m = $b['m'];
            for ($i = 0; $i + 2 < count($b['pos']); $i += 3) {
                [$x, $y, $z] = [$b['pos'][$i], $b['pos'][$i + 1], $b['pos'][$i + 2]];
                $mine[] = [$m[0] * $x + $m[1] * $y + $m[2] * $z + $m[3], $m[4] * $x + $m[5] * $y + $m[6] * $z + $m[7], $m[8] * $x + $m[9] * $y + $m[10] * $z + $m[11]];
            }
        }
        $obj = [];
        foreach (file(self::ROOT . '/expected/archicad_ref_lauf11_shell_2026-10-09.obj') ?: [] as $l) {
            if (str_starts_with($l, 'v ')) {
                $obj[] = array_map('floatval', array_slice(preg_split('/\s+/', trim($l)) ?: [], 1, 3));
            }
        }
        // placement in the export: case 0 starts at x = 0, y = 0 (measured: min x of the file, y 63760.9 mm)
        $x0 = min(array_column($obj, 0));
        $obj = array_map(fn ($v) => [($v[0] - $x0) / 1000, ($v[1] - 63760.9) / 1000, $v[2] / 1000], $obj);
        $diff = [];
        foreach (range(0, 15) as $k) {
            if ($k === 9) {
                continue;
            }
            $a = self::box($obj, $k);
            $b = self::box($mine, $k);
            if ($b === null || max(array_map(fn ($i) => abs($a[$i] - $b[$i]), range(0, 5))) > 0.002) {
                $diff[] = "Fall $k  Archicad " . json_encode($a) . '  PHP ' . json_encode($b);
            }
        }
        self::assertSame([], $diff, "Abweichungen:\n" . implode("\n", $diff));
    }

    /** @return list<float>|null min x, y, z, max x, y, z of case k (relative to x = 5·k) */
    private static function box(array $pts, int $k): ?array
    {
        $b = null;
        foreach ($pts as $p) {
            if ((int) floor(($p[0] + 2) / 5) !== $k) {
                continue;
            }
            $q = [$p[0] - 5 * $k, $p[1], $p[2]];
            $b ??= [...$q, ...$q];
            for ($i = 0; $i < 3; $i++) {
                $b[$i] = min($b[$i], $q[$i]);
                $b[$i + 3] = max($b[$i + 3], $q[$i]);
            }
        }

        return $b;
    }
}
