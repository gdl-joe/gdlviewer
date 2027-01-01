<?php

declare(strict_types=1);

namespace GdlWeb\Tests;

use GdlWeb\Dev\DevSource;
use GdlWeb\Dev\DevStore;
use PHPUnit\Framework\TestCase;

final class DevSourceTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/gdlweb-dev-' . bin2hex(random_bytes(4));
        foreach (['Treppe', 'Makros/Stufe'] as $o) {
            mkdir("$this->tmp/root/Test.project/02_source/$o", 0777, true);
            file_put_contents("$this->tmp/root/Test.project/02_source/$o/1-Master-Script.gdl", '');
            file_put_contents("$this->tmp/root/Test.project/02_source/$o/Parameters.xml", '<ParamSection><Parameters/></ParamSection>');
        }
        mkdir("$this->tmp/outside/Fremd", 0777, true);
        file_put_contents("$this->tmp/outside/Fremd/1-Master-Script.gdl", '');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    public function testOnlyFoldersBelowTheRoot(): void
    {
        $dev = new DevSource("$this->tmp/root", "$this->tmp/cache");
        self::assertNotNull($dev->inside("$this->tmp/root/Test.project/02_source/Treppe"));
        self::assertNull($dev->inside("$this->tmp/outside/Fremd"));
        self::assertNull($dev->inside("$this->tmp/root/../outside/Fremd"));
        self::assertNull($dev->inside('/etc'));
    }

    /** Several roots (GDLWEB_DEV_ROOT separated like PATH): objects below each of them, nothing else. */
    public function testSeveralRoots(): void
    {
        mkdir("$this->tmp/second/Neu.project/02_source/Fenster", 0777, true);
        file_put_contents("$this->tmp/second/Neu.project/02_source/Fenster/1-Master-Script.gdl", '');
        touch("$this->tmp/second/Neu.project/02_source/Fenster/1-Master-Script.gdl", time() + 60);
        $dev = new DevSource("$this->tmp/root" . PATH_SEPARATOR . "$this->tmp/second", "$this->tmp/cache");
        self::assertNotNull($dev->inside("$this->tmp/root/Test.project/02_source/Treppe"));
        self::assertNotNull($dev->inside("$this->tmp/second/Neu.project/02_source/Fenster"));
        self::assertNull($dev->inside("$this->tmp/outside/Fremd"));
        self::assertSame('dev--fenster', $dev->open('auto')['id'], 'auto looks below every root');
        self::assertSame('dev--fenster', $dev->open("$this->tmp/second/Neu.project")['id']);
        self::assertNull((new DevSource('', "$this->tmp/cache"))->open('auto'), 'no root: nothing');
    }

    public function testAutoFollowsTheLastSavedObjectButStaysWhenAMacroIsSaved(): void
    {
        $dev = new DevSource("$this->tmp/root", "$this->tmp/cache");
        $src = "$this->tmp/root/Test.project/02_source";
        foreach (['Makros/Stufe' => 100, 'Treppe' => 50] as $o => $age) {
            touch("$src/$o/1-Master-Script.gdl", time() - $age);
            touch("$src/$o/Parameters.xml", time() - $age);
        }
        $first = $dev->open('auto');
        self::assertSame('dev--treppe', $first['id']);
        self::assertSame(['dev--stufe', 'dev--treppe'], array_column($first['store']->list(), 'id'), 'macros appear in the preview list');

        touch("$src/Makros/Stufe/1-Master-Script.gdl", time());
        self::assertSame('dev--treppe', $dev->open('auto', $first['dir'])['id'], 'macro saved: keep the current object');
        self::assertSame('dev--stufe', $dev->open('auto')['id'], 'nothing shown yet: the macro itself');

        // project folder: newest object of this project only
        mkdir("$this->tmp/root/Anderes.project/02_source/Neu", 0777, true);
        file_put_contents("$this->tmp/root/Anderes.project/02_source/Neu/1-Master-Script.gdl", '');
        self::assertSame('dev--neu', $dev->open('auto')['id']);
        self::assertSame('dev--stufe', $dev->open("$this->tmp/root/Test.project")['id']);
    }

    /** HSF layout (libpart2hsf): scripts one level deeper, read through a mirror that follows every save. */
    public function testHsfFolders(): void
    {
        $src = "$this->tmp/root/Hsf.project/02_source";
        foreach (['Fenster' => 'true', 'Makros/Fluegel' => 'false'] as $o => $placeable) {
            mkdir("$src/$o/scripts", 0777, true);
            file_put_contents("$src/$o/libpartdata.xml", "\u{FEFF}<LibpartData><Identification><IsPlaceable>$placeable</IsPlaceable></Identification></LibpartData>");
            file_put_contents("$src/$o/paramlist.xml", "\u{FEFF}<ParamSection><Parameters/></ParamSection>");
            foreach (['1d', 'vl', '2d', '3d', 'ui', 'pr', 'fwm', 'bwm'] as $s) {
                file_put_contents("$src/$o/scripts/$s.gdl", "\u{FEFF}! $o $s\n");
            }
        }
        $dev = new DevSource("$this->tmp/root", "$this->tmp/cache");
        self::assertNotNull($dev->inside("$src/Fenster"));
        self::assertNull($dev->inside("$src/Fenster/scripts"));

        $open = $dev->open("$src/Fenster");
        self::assertSame('dev--fenster', $open['id']);
        $store = $open['store'];
        self::assertSame(['dev--fenster', 'dev--fluegel'], array_column($store->list(), 'id'));
        self::assertSame([true, false], array_column($store->list(), 'placeable'));
        self::assertSame(realpath("$src/Makros/Fluegel"), realpath((string) $store->dirOf('dev--fluegel')), 'messages point to the HSF folder');
        self::assertSame("! Fenster 3d\n", $store->script('dev--fenster', '3d'), 'without BOM, same lines');
        self::assertStringStartsWith('<ParamSection>', $store->parametersXml('dev--fenster'));

        // saving a script: the mirror follows, the stamp moves on
        $stamp = $dev->stamp("$this->tmp/root/Hsf.project");
        file_put_contents("$src/Fenster/scripts/3d.gdl", "BLOCK 1, 1, 1\n");
        touch("$src/Fenster/scripts/3d.gdl", time() + 5);
        clearstatcache();
        self::assertGreaterThan($stamp, $dev->stamp("$this->tmp/root/Hsf.project"));
        self::assertSame("BLOCK 1, 1, 1\n", $dev->open("$src/Fenster")['store']->script('dev--fenster', '3d'));

        // a macro saved last: "auto" stays on the window that is shown
        touch("$src/Makros/Fluegel/scripts/1d.gdl", time() + 10);
        clearstatcache();
        self::assertSame('dev--fenster', $dev->open("$this->tmp/root/Hsf.project", $open['dir'])['id']);
    }

    /**
     * A shared folder without 02_source (HSF straight from libpart2hsf, scripts folder also named by hand): every
     * object below the root is found and forms one library with the macros in subfolders.
     */
    public function testFolderWithout02Source(): void
    {
        $lib = "$this->tmp/shared/Meine Bibliothek";
        foreach (['Tisch' => ['scripts', 'true'], 'Makros/Bein' => ['Skripte', 'false'], 'Gruppe/Stuhl' => ['Scripte', 'true']] as $o => [$scripts, $placeable]) {
            mkdir("$lib/$o/$scripts", 0777, true);
            file_put_contents("$lib/$o/libpartdata.xml", "<LibpartData><Identification><IsPlaceable>$placeable</IsPlaceable></Identification></LibpartData>");
            file_put_contents("$lib/$o/paramlist.xml", '<ParamSection><Parameters/></ParamSection>');
            foreach (['1d', 'vl', '2d', '3d', 'ui', 'pr', 'fwm', 'bwm'] as $s) {
                file_put_contents("$lib/$o/$scripts/$s.gdl", "! $o $s\n");
            }
        }
        // a source folder (1-Master-Script.gdl …) next to them, and a project with its own 02_source that stays apart
        mkdir("$lib/Lampe", 0777, true);
        file_put_contents("$lib/Lampe/1-Master-Script.gdl", '');
        file_put_contents("$lib/Lampe/Parameters.xml", '<ParamSection><Parameters/></ParamSection>');
        mkdir("$this->tmp/shared/Alt.project/02_source/Fremd", 0777, true);
        file_put_contents("$this->tmp/shared/Alt.project/02_source/Fremd/1-Master-Script.gdl", '');

        $dev = new DevSource("$this->tmp/shared", "$this->tmp/cache");
        $open = $dev->open("$lib/Tisch");
        self::assertNotNull($open);
        self::assertSame('dev--tisch', $open['id']);
        self::assertSame(realpath("$this->tmp/shared"), $open['project'], 'the shared folder is the library');
        $list = $open['store']->list();
        self::assertSame(['dev--bein', 'dev--lampe', 'dev--stuhl', 'dev--tisch'], array_column($list, 'id'), 'Fremd belongs to its own project');
        self::assertSame(['Meine Bibliothek/Makros', 'Meine Bibliothek', 'Meine Bibliothek/Gruppe', 'Meine Bibliothek'], array_column($list, 'folder'));
        self::assertSame([false, true, true, true], array_column($list, 'placeable'));
        self::assertSame("! Makros/Bein 3d\n", $open['store']->script('dev--bein', '3d'), 'scripts folder "Skripte"');
        self::assertSame("! Gruppe/Stuhl 1d\n", $open['store']->script('dev--stuhl', 'master'), 'scripts folder "Scripte"');

        // saving a script in a renamed scripts folder moves the stamp on
        $stamp = $dev->stamp($open['project']);
        touch("$lib/Makros/Bein/Skripte/3d.gdl", time() + 5);
        clearstatcache();
        self::assertGreaterThan($stamp, $dev->stamp($open['project']));

        // the project with 02_source still works on its own
        self::assertSame(['dev--fremd'], array_column($dev->open("$this->tmp/shared/Alt.project/02_source/Fremd")['store']->list(), 'id'));
        self::assertNull($dev->open("$this->tmp/outside/Fremd"), 'nothing outside the roots');
    }

    /** Windows paths (realpath/glob answer with "\\", VS Code writes "c:") become "/" paths with an upper-case drive. */
    public function testWindowsPathsBecomeSlashPaths(): void
    {
        self::assertSame('C:/GDL/Projekt.project/02_source/Tisch', DevStore::slash('c:\\GDL\\Projekt.project\\02_source\\Tisch', '\\'));
        self::assertSame('C:/GDL/Makros/Bein', DevStore::slash('C:\\GDL/Makros\\Bein', '\\'));
        self::assertSame('C:/', DevStore::slash('c:\\', '\\'));
        self::assertSame('//server/share/GDL', DevStore::slash('\\\\server\\share\\GDL', '\\'));
        // macOS/Linux: unchanged (a backslash is a valid character in a file name there)
        self::assertSame('/home/a\\b', DevStore::slash('/home/a\\b', '/'));
    }
}
