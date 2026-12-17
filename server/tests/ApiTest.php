<?php

declare(strict_types=1);

namespace GdlWeb\Tests;

use GdlWeb\Http\Api;
use GdlWeb\Storage\ObjectStore;
use PHPUnit\Framework\TestCase;

final class ApiTest extends TestCase
{
    private Api $api;

    protected function setUp(): void
    {
        $this->api = new Api(new ObjectStore(sys_get_temp_dir() . '/gdlweb-empty-' . bin2hex(random_bytes(4))));
    }

    public function testHealth(): void
    {
        [$status, $payload] = $this->api->handle('GET', ['action' => 'health']);

        self::assertSame(200, $status);
        self::assertTrue($payload['ok']);
        self::assertSame('GDL Web Viewer', $payload['name']);
    }

    public function testObjectsOnEmptyStore(): void
    {
        [$status, $payload] = $this->api->handle('GET', ['action' => 'objects']);

        self::assertSame(200, $status);
        self::assertSame([], $payload['objects']);
    }

    public function testUnknownAction(): void
    {
        [$status, $payload] = $this->api->handle('GET', ['action' => 'source']);

        self::assertSame(404, $status);
        self::assertFalse($payload['ok']);
    }
}
