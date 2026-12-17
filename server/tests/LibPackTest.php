<?php

declare(strict_types=1);

namespace GdlWeb\Tests;

use GdlWeb\Settings;
use GdlWeb\Storage\LibPack;
use GdlWeb\Storage\LibraryFolders;
use GdlWeb\Storage\LibrarySync;
use GdlWeb\Storage\ObjectStore;
use PHPUnit\Framework\TestCase;

/** Archicad packages (.libpack): package.info, dependencies, collections (the converter itself is not needed). */
final class LibPackTest extends TestCase
{
    private string $tmp;
    private string|false $storageBefore;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/gdlweb-libpack-' . bin2hex(random_bytes(4));
        mkdir("$this->tmp/bibliothek", 0777, true);
        mkdir("$this->tmp/archicad", 0777, true);
        $this->storageBefore = getenv('GDLWEB_STORAGE');
        putenv("GDLWEB_STORAGE=$this->tmp/storage");
        Settings::set(['library' => "$this->tmp/bibliothek"]);
        LibPack::useInstalled([]);
    }

    protected function tearDown(): void
    {
        LibPack::useInstalled(null);
        Settings::set(null);
        putenv($this->storageBefore === false ? 'GDLWEB_STORAGE' : "GDLWEB_STORAGE=$this->storageBefore");
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    /** A file that looks like a package: binary filler, package.info somewhere in it. */
    private static function pack(string $file, string $name, string $id, int $sub, array $deps = [], int $filler = 1000): string
    {
        $d = implode('', array_map(fn ($x) => "<Dependency displayName=\"$x[0]\" packageID=\"$x[1]\" minSubVersion=\"$x[2]\"/>", $deps));
        file_put_contents($file, "GLCF\x00\x01" . str_repeat("\x07", $filler)
            . "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<Package displayName=\"$name\" packageID=\"$id\" buildID=\"1.0\" version=\"1\" subversion=\"$sub\" requiredACVersion=\"28\">"
            . "<LCFPath checksum=\"0\" lcfPath=\"$name.lcf\"/><Dependencies>$d</Dependencies></Package>" . str_repeat("\x00", 200));

        return $file;
    }

    public function testPackageInfoAlsoAcrossTheBorderOfTwoChunks(): void
    {
        // the tag begins a few bytes before the end of the first 1 MB chunk
        $f = self::pack("$this->tmp/Road Signs.libpack", 'Road Signs JPN', '726424bc-f753-48e8-83e5-49f71a4e41ad', 2,
            [['Essential Library', '1201605C-D979-46DF-9BED-7CF8623F190F', 3]], (1 << 20) - 50);
        $info = LibPack::info($f);
        $this->assertSame('Road Signs JPN', $info['name']);
        $this->assertSame('726424BC-F753-48E8-83E5-49F71A4E41AD', $info['id']);
        $this->assertSame(2, $info['subversion']);
        $this->assertSame(28, $info['requiredAC']);
        $this->assertSame('Road Signs JPN.lcf', $info['lcf']);
        $this->assertSame([['name' => 'Essential Library', 'id' => '1201605C-D979-46DF-9BED-7CF8623F190F', 'minSubVersion' => 3]], $info['dependencies']);
        // read again from the cache in the storage
        LibPack::useInstalled([]);
        $this->assertSame($info, LibPack::info($f));
        $this->assertFileExists("$this->tmp/storage/cache/libpacks.json");
        file_put_contents("$this->tmp/kein.libpack", str_repeat('x', 5000));
        $this->assertNull(LibPack::info("$this->tmp/kein.libpack"));
    }

    public function testDependenciesNewestSubversionThroughEachOtherAndMissing(): void
    {
        $a = LibPack::info(self::pack("$this->tmp/bibliothek/Furniture.libpack", 'Furniture', 'A', 1, [['Macros', 'B', 2], ['Gone', 'X', 1]]));
        $old = self::pack("$this->tmp/archicad/Macros.libpack", 'Macros', 'B', 1);
        mkdir("$this->tmp/archicad/neu");
        $new = self::pack("$this->tmp/archicad/neu/Macros.libpack", 'Macros', 'B', 3, [['Essential', 'C', 1]]);
        // C under another file name: found by reading every candidate
        $c = self::pack("$this->tmp/archicad/Grundbibliothek.libpack", 'Essential', 'C', 4);
        $r = LibPack::resolve([$a], [$old, $new, $c]);
        $this->assertSame(['B', 'C'], array_keys($r['found']));
        $this->assertSame($new, $r['found']['B']['file']);
        $this->assertSame($c, $r['found']['C']['file']);
        $this->assertSame(['Gone'], $r['missing']);
        // subversion too old: missing
        $r = LibPack::resolve([LibPack::info(self::pack("$this->tmp/z.libpack", 'Z', 'Z', 1, [['Macros', 'B', 9]]))], [$old, $new]);
        $this->assertSame([], $r['found']);
        $this->assertSame(['Macros'], $r['missing']);
    }

    public function testPackageIsACollectionAndBringsItsDependenciesAsHiddenLibraries(): void
    {
        self::pack("$this->tmp/bibliothek/Road Signs JPN.libpack", 'Road Signs JPN', 'A', 2, [['Essential Library', 'E', 3]]);
        $essential = self::pack("$this->tmp/archicad/Essential Library.libpack", 'Essential Library', 'E', 5);
        LibPack::useInstalled([$essential]);
        $this->assertSame(['road-signs-jpn' => "$this->tmp/bibliothek/Road Signs JPN.libpack"], LibraryFolders::collections("$this->tmp/bibliothek"));
        $libs = array_column(LibrarySync::libraries(foldersOnly: true), null, 'id');
        $this->assertSame(['road-signs-jpn', 'paket-essential-library'], array_keys($libs));
        $this->assertSame('libpack', $libs['road-signs-jpn']['kind']);
        $this->assertSame('Road Signs JPN', $libs['road-signs-jpn']['title']);
        $this->assertSame(['paket-essential-library'], $libs['road-signs-jpn']['dependsOn']);
        $this->assertTrue($libs['paket-essential-library']['dependency']);
        $this->assertSame($essential, $libs['paket-essential-library']['path']);

        // the dependency is a library of the store, but no collection: not in the list, not visible
        $store = new ObjectStore("$this->tmp/storage/objects");
        $store->saveLibrary('paket-essential-library', 'Essential Library', $essential);
        $store->saveLibraryState('paket-essential-library', ['stamp' => 'x', 'dependency' => true]);
        $store->saveLibrary('road-signs-jpn', 'Road Signs JPN', 'x');
        $ids = array_column((new LibraryFolders("$this->tmp/bibliothek", $store))->list(), 'id');
        $this->assertSame(['road-signs-jpn'], $ids);
    }

    public function testDependencyNextToTheCollectionWinsAndStaysACollection(): void
    {
        self::pack("$this->tmp/bibliothek/Signs.libpack", 'Signs', 'A', 1, [['Essential Library', 'E', 1]]);
        self::pack("$this->tmp/bibliothek/Essential Library.libpack", 'Essential Library', 'E', 2);
        LibPack::useInstalled([self::pack("$this->tmp/archicad/Essential Library.libpack", 'Essential Library', 'E', 9)]);
        $libs = array_column(LibrarySync::libraries(foldersOnly: true), null, 'id');
        // the user's own copy counts (it is in the main folder), although Archicad has a newer one
        $this->assertEqualsCanonicalizing(['signs', 'essential-library'], array_keys($libs));
        $this->assertSame(['essential-library'], $libs['signs']['dependsOn']);
        $this->assertArrayNotHasKey('dependency', $libs['essential-library']);
    }

    public function testMacrosOfTheDependenciesComeBeforeOtherLibraries(): void
    {
        $store = new ObjectStore("$this->tmp/storage/objects");
        $dir = "$this->tmp/src";
        foreach (['other' => 'Andere', 'paket-essential-library' => 'Essential', 'road-signs' => 'Signs'] as $lib => $title) {
            $store->saveLibrary($lib, $title, $dir);
        }
        $store->saveLibraryState('road-signs', ['dependsOn' => ['paket-essential-library']]);
        $object = function (string $lib, string $name, string $script) use ($store, $dir): void {
            $src = "$dir/$lib/$name";
            mkdir($src, 0777, true);
            file_put_contents("$src/" . ObjectStore::SCRIPT_FILES['master'], '');
            file_put_contents("$src/" . ObjectStore::SCRIPT_FILES['3d'], $script);
            file_put_contents("$src/" . ObjectStore::PARAMETERS_FILE, '<ParamSection><Parameters></Parameters></ParamSection>');
            $store->import($src, "$lib--" . ObjectStore::slug($name), ['library' => $lib, 'gsm' => $name, 'placeable' => $lib === 'road-signs']);
        };
        // the same macro name in two libraries: the one of the declared dependency is meant
        $object('other', 'FM_types', "! other\n");
        $object('paket-essential-library', 'FM_types', "! essential\n");
        $object('road-signs', 'Bus Stop', "CALL \"FM_types\"\n");
        $macros = $store->macros('road-signs--bus-stop');
        $this->assertStringContainsString('essential', $macros->script('FM_types', '3d'));
    }
}
