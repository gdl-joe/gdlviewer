<?php

declare(strict_types=1);

namespace GdlWeb\Tests;

use GdlWeb\Storage\ObjectStore;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ObjectStoreTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/gdlweb-test-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/src/My Object', 0777, true);
        file_put_contents($this->tmp . '/src/My Object/1-Master-Script.gdl', "a = 1\n");
        file_put_contents($this->tmp . '/src/My Object/4-3D-Script.gdl', "BLOCK a, 1, 1\n");
        file_put_contents($this->tmp . '/src/My Object/Parameters.xml', '<ParamSection/>');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    public function testImportCopiesScriptsAndListsObject(): void
    {
        $store = new ObjectStore($this->tmp . '/store');
        $meta = $store->import($this->tmp . '/src/My Object');

        self::assertSame('my-object', $meta['id']);
        self::assertTrue($store->has('my-object'));
        self::assertSame("BLOCK a, 1, 1\n", $store->script('my-object', '3d'));
        self::assertSame('', $store->script('my-object', '2d'));
        self::assertSame([['id' => 'my-object', 'name' => 'My Object', 'library' => null, 'libraryTitle' => null, 'placeable' => true, 'folder' => '', 'preview' => false]], $store->list());
    }

    public function testListNamesFolderBelowSourceAndPreviewPicture(): void
    {
        $dir = $this->tmp . '/Lib.project/02_source/Makros/Door';
        mkdir($dir, 0777, true);
        foreach (['1-Master-Script.gdl', '4-3D-Script.gdl', 'Parameters.xml'] as $f) {
            copy($this->tmp . "/src/My Object/$f", "$dir/$f");
        }
        file_put_contents("$dir/Picture.xml", '<Pictures><Picture SubIdent="0" path="Door/Picture_0.png"/></Pictures>');
        // a 1×1 PNG next to the source, as libpart2hsf extracts it
        file_put_contents("$dir/Picture_0.png", base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $store = new ObjectStore($this->tmp . '/store');
        $store->import($dir);

        $o = $store->list()[0];
        self::assertSame('Makros', $o['folder']);
        self::assertTrue($o['preview']);
        self::assertNotNull($store->image($o['id'], '0'));
    }

    public function testListDoesNotExposeSourcePaths(): void
    {
        $store = new ObjectStore($this->tmp . '/store');
        $store->import($this->tmp . '/src/My Object');

        self::assertStringNotContainsString('/src/', json_encode($store->list()));
    }

    public function testMadePreviewOnlyWithoutEmbeddedOne(): void
    {
        $store = new ObjectStore($this->tmp . '/store');
        $store->import($this->tmp . '/src/My Object');
        self::assertNull($store->previewImage('my-object'));
        self::assertFalse($store->list()[0]['preview']);

        mkdir($this->tmp . '/store/my-object/images');
        file_put_contents($this->tmp . '/store/my-object/' . ObjectStore::GENERATED_PREVIEW, 'png');
        self::assertSame([$this->tmp . '/store/my-object/' . ObjectStore::GENERATED_PREVIEW, 'image/png'], $store->previewImage('my-object'));
        self::assertTrue($store->list()[0]['preview']);
        self::assertNull($store->previewImage('../etc'));
    }

    public function testRejectsPathTraversalIds(): void
    {
        $store = new ObjectStore($this->tmp . '/store');

        self::assertFalse($store->has('../etc'));
        $this->expectException(InvalidArgumentException::class);
        $store->script('../etc', 'master');
    }

    public function testMacrosResolveInOwnLibraryFirst(): void
    {
        $store = new ObjectStore($this->tmp . '/store');
        $store->import($this->tmp . '/src/My Object', 'a--leg', ['library' => 'a', 'gsm' => 'Leg', 'placeable' => false]);
        $store->import($this->tmp . '/src/My Object', 'b--leg', ['library' => 'b', 'gsm' => 'Leg', 'placeable' => false]);
        $store->import($this->tmp . '/src/My Object', 'b--table', ['library' => 'b', 'gsm' => 'Table']);

        $lib = $store->macros('b--table');
        self::assertSame(['name' => 'Leg', 'exact' => true], $lib->find('Leg.gsm'));
        self::assertSame(['name' => 'Leg', 'exact' => false], $lib->find('leg'));
        self::assertSame(['b--table'], array_column(array_filter($store->list(), fn ($o) => $o['placeable']), 'id'));
        $dirs = (new \ReflectionProperty($lib, 'dirs'))->getValue($lib);
        self::assertStringEndsWith('/b--leg', $dirs['Leg']);
    }

    public function testImportRequiresParametersXml(): void
    {
        unlink($this->tmp . '/src/My Object/Parameters.xml');
        $store = new ObjectStore($this->tmp . '/store');

        $this->expectException(InvalidArgumentException::class);
        $store->import($this->tmp . '/src/My Object');
    }

    public function testEmbeddedPicturesByIndexAlsoFromMacros(): void
    {
        // projects in the GDLnucleus layout: GDLPict.xml in the source, files extracted to <project>/03_bitmaps/<object>/
        $project = $this->tmp . '/P.project';
        foreach (['Haupt', 'Makros/Mak'] as $sub) {
            $name = basename($sub);
            mkdir("$project/02_source/$sub", 0777, true);
            mkdir("$project/03_bitmaps/$name/$name", 0777, true);
            foreach (['1-Master-Script.gdl', 'Parameters.xml'] as $f) {
                copy($this->tmp . "/src/My Object/$f", "$project/02_source/$sub/$f");
            }
            file_put_contents("$project/02_source/$sub/GDLPict.xml", "<GDLPict MIME=\"image/png\" SubIdent=\"12\" path=\"$name/GDLPict_12.png\"/>");
            file_put_contents("$project/03_bitmaps/$name/$name/GDLPict_12.png", "png-$name");
        }
        $store = new ObjectStore($this->tmp . '/store');
        $meta = $store->import("$project/02_source/Haupt", 'p--haupt', ['library' => 'p', 'gsm' => 'Haupt']);
        $store->import("$project/02_source/Makros/Mak", 'p--mak', ['library' => 'p', 'gsm' => 'Mak', 'placeable' => false]);

        self::assertSame(1, $meta['embeddedImages']);
        self::assertSame('png-Haupt', file_get_contents($store->image('p--haupt', '12')[0]));
        // an index used inside the macro's script addresses the macro's picture
        self::assertSame('png-Mak', file_get_contents($store->image('p--haupt', '@Mak/12')[0]));
        self::assertNull($store->image('p--haupt', '@Fehlt/12'));
    }
}
