<?php

declare(strict_types=1);

namespace GdlWeb\Tests;

use GdlWeb\Http\Api;
use GdlWeb\Http\ResultCache;
use GdlWeb\Storage\ObjectStore;
use PHPUnit\Framework\TestCase;

final class ResultCacheTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/gdlweb-cache-' . bin2hex(random_bytes(4));
        mkdir("$this->tmp/src", 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    /** a one-block object: BLOCK A, 1, 1 (or the given 3D script) */
    private function source(string $script3d = "BLOCK A, 1, 1\n"): string
    {
        $dir = "$this->tmp/src/box";
        @mkdir($dir);
        foreach (ObjectStore::SCRIPT_FILES as $type => $file) {
            file_put_contents("$dir/$file", $type === '3d' ? $script3d : '');
        }
        file_put_contents("$dir/" . ObjectStore::PARAMETERS_FILE, '<?xml version="1.0" encoding="UTF-8"?><ParamSection><Parameters>'
            . '<Length Name="A"><Description><![CDATA["Breite"]]></Description><Value>2</Value></Length>'
            . '<Length Name="B"><Description><![CDATA["Tiefe"]]></Description><Value>1</Value></Length>'
            . '<Length Name="ZZYZX"><Description><![CDATA["Höhe"]]></Description><Value>1</Value></Length>'
            . '</Parameters></ParamSection>');

        return $dir;
    }

    public function testSameRequestIsAnsweredFromTheCacheAndAnImportInvalidatesIt(): void
    {
        $store = new ObjectStore("$this->tmp/objects");
        $store->import($this->source(), 'box');
        $cache = new ResultCache("$this->tmp/cache");
        $api = new Api($store, cache: $cache);
        $ask = fn (array $values) => $api->handle('POST', ['action' => 'model', 'id' => 'box'], ['values' => $values, 'views' => ['3d']])[1];

        $first = $ask([]);
        self::assertCount(1, glob("$this->tmp/cache/*/*.json.gz") ?: []);
        self::assertSame($first, $ask([]));                                  // hit, same answer
        self::assertCount(1, glob("$this->tmp/cache/*/*.json.gz") ?: []);
        $ask(['A' => 3.0]);                                                  // other values: computed, stored
        self::assertCount(2, glob("$this->tmp/cache/*/*.json.gz") ?: []);

        // a new import (changed 3D script) must not be answered from the old entry
        sleep(1); // file times have one-second resolution
        $store->import($this->source("BLOCK A, 1, 1\nADDX 5\nBLOCK 1, 1, 1\n"), 'box');
        $api = new Api(new ObjectStore("$this->tmp/objects"), cache: $cache);
        $after = $api->handle('POST', ['action' => 'model', 'id' => 'box'], ['values' => [], 'views' => ['3d']])[1];
        self::assertCount(1, $first['scene']['bodies']);
        self::assertCount(2, $after['scene']['bodies']);
    }

    public function testKeyIgnoresTheOrderOfValues(): void
    {
        $cache = new ResultCache("$this->tmp/cache");
        self::assertSame(
            $cache->key('s', ['id' => 'x', 'values' => ['A' => 1.0, 'B' => 2.0]]),
            $cache->key('s', ['values' => ['B' => 2.0, 'A' => 1.0], 'id' => 'x']),
        );
        self::assertNotSame($cache->key('s', ['values' => ['A' => 1.0]]), $cache->key('t', ['values' => ['A' => 1.0]]));
        self::assertNotSame($cache->key('s', ['values' => ['A' => 1.0]]), $cache->key('s', ['values' => ['A' => 1.5]]));
    }

    public function testPruneRemovesTheOldestAboveTheLimit(): void
    {
        $cache = new ResultCache("$this->tmp/cache", maxBytes: 1);
        $cache->put('aa01', ['x' => 1]);
        $cache->put('aa02', ['x' => 2]);
        touch("$this->tmp/cache/aa/aa01.json.gz", time() - 100);
        $cache->prune();
        self::assertNull($cache->get('aa01'));
    }
}
