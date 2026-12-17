<?php

declare(strict_types=1);

namespace GdlWeb\Tests\Gdl;

use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\ParameterSet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pilot object: all scripts of a stair object must run without runtime errors.
 * Reads the sources directly from <gdl-root> (skipped where not available).
 */
final class PilotStairTest extends TestCase
{
    /** Source folder of a stair object from GDLWEB_PILOT_STAIR — the test skips without it. */
    private static function src(): string
    {
        return (string) getenv('GDLWEB_PILOT_STAIR');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function scripts(): array
    {
        return [
            'master' => ['', '2d'],
            'parameter' => ['2-Parameter-Script.gdl', 'parameter'],
            '2d' => ['3-2D-Script.gdl', '2d'],
            '3d' => ['4-3D-Script.gdl', '3d'],
            'ui' => ['5-Interface-Script.gdl', 'ui'],
        ];
    }

    /** Regression: with a tolerant '<' the second winder arc got 270° instead of 90° (spiky stringers). */
    public function testWalklineArcsAreQuarterTurns(): void
    {
        if (self::src() === '' || !is_dir(self::src())) {
            self::markTestSkipped('Quellen des Pilotobjekts nicht vorhanden');
        }
        $params = ParameterSet::fromXml((string) file_get_contents(self::src() . '/Parameters.xml'));
        $master = (string) file_get_contents(self::src() . '/1-Master-Script.gdl');
        $r = (new Engine())->run($master, "PRINT arc_angle_diff1, arc_angle_diff2\nEND", '3d', $params);

        [$d1, $d2] = array_map('floatval', explode(' ', $r->prints[0]['text']));
        self::assertEqualsWithDelta(87.3974, $d1, 1e-3);
        self::assertEqualsWithDelta(90.0, $d2, 1e-6);
    }

    #[DataProvider('scripts')]
    public function testScriptRunsWithoutError(string $file, string $type): void
    {
        if (self::src() === '' || !is_dir(self::src())) {
            self::markTestSkipped('Quellen des Pilotobjekts nicht vorhanden');
        }
        $params = ParameterSet::fromXml((string) file_get_contents(self::src() . '/Parameters.xml'));
        $master = (string) file_get_contents(self::src() . '/1-Master-Script.gdl');
        $script = $file === '' ? '' : (string) file_get_contents(self::src() . '/' . $file);

        $r = (new Engine())->run($master, $script, $type, $params);

        self::assertNull($r->error, 'Fehler: ' . json_encode($r->error, JSON_UNESCAPED_UNICODE));
        if ($type === '3d') {
            self::assertGreaterThan(100, count($r->elements), '3D erzeugt Geometrie');
        }
    }
}
