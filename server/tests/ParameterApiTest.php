<?php

declare(strict_types=1);

namespace GdlWeb\Tests;

use GdlWeb\Http\Api;
use GdlWeb\Storage\ObjectStore;
use PHPUnit\Framework\TestCase;

/**
 * Parameter API with the a stair as pilot object (skipped without the sources).
 */
final class ParameterApiTest extends TestCase
{
    /** Source folder of a stair object from GDLWEB_PILOT_STAIR — the test skips without it. */
    private static function src(): string
    {
        return (string) getenv('GDLWEB_PILOT_STAIR');
    }

    private string $tmp;
    private Api $api;

    protected function setUp(): void
    {
        if (self::src() === '' || !is_dir(self::src())) {
            self::markTestSkipped('Quellen des Pilotobjekts nicht vorhanden');
        }
        $this->tmp = sys_get_temp_dir() . '/gdlweb-api-' . bin2hex(random_bytes(4));
        $store = new ObjectStore($this->tmp);
        $store->import(self::src(), 'pilot-stair');
        $this->api = new Api($store);
    }

    protected function tearDown(): void
    {
        if (isset($this->tmp)) {
            exec('rm -rf ' . escapeshellarg($this->tmp));
        }
    }

    private function param(array $payload, string $name): array
    {
        foreach ($payload['parameters'] as $p) {
            if ($p['name'] === $name) {
                return $p;
            }
        }
        self::fail("Parameter $name fehlt");
    }

    public function testDefaultsWithDialogMetadata(): void
    {
        [$status, $payload] = $this->api->handle('GET', ['action' => 'parameters', 'id' => 'pilot-stair']);

        self::assertSame(200, $status);
        self::assertTrue($payload['ok']);
        $wange = $this->param($payload, 'int_wange_art');
        self::assertSame(['Holzwange, eingestemmt', 'Stahlwange, Ecken verschnitten'], $wange['options']['descriptions']);
        self::assertStringNotContainsString('GOSUB', json_encode($payload), 'keine Skriptinhalte in der Antwort');
    }

    public function testUserValueIsClampedToRange(): void
    {
        [, $payload] = $this->api->handle('POST', ['action' => 'parameters', 'id' => 'pilot-stair'], [
            'changed' => 'int_anz_stg',
            'value' => 150,
        ]);
        self::assertTrue($payload['ok'], json_encode($payload['error']));
        self::assertSame(99.0, $this->param($payload, 'int_anz_stg')['value']);
    }

    public function testInvalidListValueFallsBackAndUnknownNamesAreIgnored(): void
    {
        [, $payload] = $this->api->handle('POST', ['action' => 'parameters', 'id' => 'pilot-stair'], [
            'values' => ['int_wange_art' => 7, 'gibt_es_nicht' => 1],
        ]);
        self::assertTrue($payload['ok']);
        self::assertSame(1.0, $this->param($payload, 'int_wange_art')['value']);
    }

    public function testUnknownObject(): void
    {
        [$status] = $this->api->handle('GET', ['action' => 'parameters', 'id' => '../etc']);
        self::assertSame(404, $status);
    }
}
