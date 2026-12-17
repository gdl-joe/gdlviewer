<?php

declare(strict_types=1);

namespace GdlWeb\Tests;

use GdlWeb\Settings;
use GdlWeb\Storage\FolderImporter;
use GdlWeb\Storage\LibrarySync;
use GdlWeb\Storage\ObjectStore;
use GdlWeb\Storage\ProjectImporter;
use PHPUnit\Framework\TestCase;

final class LibrarySyncTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/gdlweb-sync-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
    }

    protected function tearDown(): void
    {
        Settings::set(null);
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    private function write(string $file, string $content): void
    {
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, $content);
    }

    /** One part as source folder, one as HSF (with preview picture), one as library-part XML, in subfolders. */
    private function folder(): string
    {
        $root = "$this->tmp/lib";
        $this->write("$root/Tueren/Tuer/1-Master-Script.gdl", "a = 1\n");
        $this->write("$root/Tueren/Tuer/4-3D-Script.gdl", "BLOCK 1, 1, 1\n");
        $this->write("$root/Tueren/Tuer/Parameters.xml", '<ParamSection><Parameters/></ParamSection>');
        $this->write("$root/HSF/Fenster/libpartdata.xml", "<LibpartData><Identification><IsPlaceable>true</IsPlaceable></Identification>\n<Picture MIME=\"image/png\" Name=\"Picture_0.png\" SubIdent=\"0\"/></LibpartData>");
        $this->write("$root/HSF/Fenster/ancestry.xml", '<Ancestry><MainGUID>F6AE9687-2BC7-4D47-88C9-8F793E1DE2D6</MainGUID></Ancestry>');
        $this->write("$root/HSF/Fenster/paramlist.xml", "\u{FEFF}<ParamSection><Parameters/></ParamSection>");
        $this->write("$root/HSF/Fenster/scripts/3d.gdl", "BLOCK 2, 2, 2\n");
        $this->write("$root/HSF/Fenster/images/Picture_0.png", (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $this->write("$root/XML/Makro/Makro.xml", "<?xml version=\"1.0\"?>\n<Symbol IsPlaceable=\"false\"><Script_3D><![CDATA[BLOCK 3, 3, 3\n]]></Script_3D><ParamSection><Parameters/></ParamSection></Symbol>");

        return $root;
    }

    public function testFolderImportReadsSourceHsfAndXml(): void
    {
        $store = new ObjectStore("$this->tmp/store/objects");
        $r = (new FolderImporter($store))->import($this->folder(), 'demo', 'Demo');

        self::assertSame(3, $r['objects']);
        self::assertSame(0, $r['problems']);
        $list = array_column($store->list(), null, 'name');
        self::assertSame('Tueren', $list['Tuer']['folder']);
        self::assertSame('HSF', $list['Fenster']['folder']);
        self::assertSame('XML', $list['Makro']['folder']);
        self::assertFalse($list['Makro']['placeable']);
        self::assertTrue($list['Fenster']['preview']);
        self::assertTrue($store->meta('demo--fenster')['wallOpening']);
        self::assertSame("BLOCK 2, 2, 2\n", $store->script('demo--fenster', '3d'));
        self::assertSame("BLOCK 3, 3, 3\n", $store->script('demo--makro', '3d'));
        self::assertStringStartsWith('<ParamSection>', $store->parametersXml('demo--fenster'));
    }

    public function testSourceWinsOverHsfAndOnlyChangedPartsAreRead(): void
    {
        $root = $this->folder();
        // the door as HSF too: the source folder is taken, the HSF says nothing
        $this->write("$root/HSF/Tuer/libpartdata.xml", '<LibpartData/>');
        $this->write("$root/HSF/Tuer/scripts/3d.gdl", "BLOCK 9, 9, 9\n");
        $store = new ObjectStore("$this->tmp/store/objects");
        $importer = new FolderImporter($store);
        $importer->import($root, 'demo', 'Demo');
        self::assertSame("BLOCK 1, 1, 1\n", $store->script('demo--tuer', '3d'));

        $again = $importer->import($root, 'demo', 'Demo');
        self::assertSame(0, $again['updated']);

        $this->write("$root/Tueren/Tuer/4-3D-Script.gdl", "BLOCK 4, 4, 4\n");
        touch("$root/Tueren/Tuer/4-3D-Script.gdl", time() + 5);
        unlink("$root/XML/Makro/Makro.xml");
        $changed = $importer->import($root, 'demo', 'Demo');
        self::assertSame(1, $changed['updated']);
        self::assertSame(1, $changed['removed']);
        self::assertSame("BLOCK 4, 4, 4\n", $store->script('demo--tuer', '3d'));
        self::assertFalse($store->has('demo--makro'));
    }

    public function testExcludeAndHiddenFoldersAreSkipped(): void
    {
        $root = $this->folder();
        $this->write("$root/.versteckt/X/1-Master-Script.gdl", '');
        $this->write("$root/.versteckt/X/Parameters.xml", '<ParamSection/>');
        $found = FolderImporter::scan($root, ['XML']);

        self::assertEqualsCanonicalizing(['tuer', 'fenster'], array_keys($found));
    }

    public function testSyncImportsOnlyWhenSourcesChange(): void
    {
        $root = $this->folder();
        Settings::set(['sources' => [['path' => $root, 'id' => 'demo', 'title' => 'Demo']]]);
        $sync = new LibrarySync(new ObjectStore("$this->tmp/store/objects"));

        self::assertSame('aktualisiert', $sync->run()[0]['status']);
        self::assertSame('unverändert', $sync->run()[0]['status']);
        $this->write("$root/Neu/Neu/1-Master-Script.gdl", '');
        $this->write("$root/Neu/Neu/Parameters.xml", '<ParamSection/>');
        self::assertSame('aktualisiert', $sync->run()[0]['status']);
        self::assertTrue((new ObjectStore("$this->tmp/store/objects"))->has('demo--neu'));
    }

    public function testFolderOfProjectsGivesOneLibraryPerProject(): void
    {
        foreach (['Eins.project', 'Zwei.project'] as $p) {
            mkdir("$this->tmp/projekte/$p/01_gsms/lib", 0777, true);
            mkdir("$this->tmp/projekte/$p/02_source", 0777, true);
        }
        Settings::set(['sources' => [['path' => "$this->tmp/projekte"], ['path' => "$this->tmp/fehlt"]]]);
        $libs = LibrarySync::libraries();

        self::assertSame(['eins', 'zwei', 'fehlt'], array_column($libs, 'id'));
        self::assertSame(['project', 'project', 'folder'], array_column($libs, 'kind'));
        self::assertSame('fehlt', (new LibrarySync(new ObjectStore("$this->tmp/store/objects")))->run(only: 'fehlt')[0]['status']);
    }

    public function testLibraryFolderIgnoresSideFoldersIn01Gsms(): void
    {
        // a window project (2026-12-17): parameter-set pictures and add-on ZIPs next to the library in 01_gsms —
        // the project fell back to plain 02_source and lost the dialog pictures of 01_gsms/<library>
        $p = "$this->tmp/Fenster.project";
        mkdir("$p/02_source", 0777, true);
        mkdir("$p/01_gsms/Fenster/Makros/Grafiken", 0777, true);
        touch("$p/01_gsms/Fenster/Fenster.gsm");
        mkdir("$p/01_gsms/Fenster-Parameter-Sets");
        touch("$p/01_gsms/Fenster-Parameter-Sets/set.png");
        mkdir("$p/01_gsms/bridge");
        touch("$p/01_gsms/bridge/addon.zip");
        self::assertSame("$p/01_gsms/Fenster", ProjectImporter::libraryFolder($p));

        // several folders with GSM: the one named like the project, else none
        mkdir("$p/01_gsms/Andere");
        touch("$p/01_gsms/Andere/Andere.gsm");
        self::assertSame("$p/01_gsms/Fenster", ProjectImporter::libraryFolder($p));
        rename("$p/01_gsms/Fenster", "$p/01_gsms/Fenster-alt");
        self::assertNull(ProjectImporter::libraryFolder($p));

        // a new project: one folder without GSM still counts
        $q = "$this->tmp/Neu.project";
        mkdir("$q/01_gsms/Neu", 0777, true);
        mkdir("$q/02_source");
        self::assertSame("$q/01_gsms/Neu", ProjectImporter::libraryFolder($q));
    }

    public function testBrokenConfigNamesLineAndColumn(): void
    {
        // the notebook config of 2026-10-10: "sources": [ deleted together with the other entries
        self::assertSame('Zeile 2, Spalte 5: Name in Anführungszeichen erwartet (fehlt z. B. „"sources": [“?)',
            Settings::jsonMistake("{\n    {\n      \"path\": \"a\"\n    }\n  ],\n  \"autoSync\": 2\n}\n"));
        self::assertSame('Zeile 1, Spalte 24: Komma vor „]“ zu viel', Settings::jsonMistake('{"sources": [{"a": 1}, ]}'));
        self::assertSame('Zeile 1, Spalte 9: Komma oder „}“ erwartet (Komma vergessen?)', Settings::jsonMistake('{"a": 1 "b": 2}'));
        self::assertSame('Fehler nicht gefunden', Settings::jsonMistake('{"a": [1, 2], "b": "x\\"y"}'));
    }

    public function testSettingsResolvePaths(): void
    {
        Settings::set(['sources' => ['relativ/ordner', ['path' => '~/abc/', 'openSource' => true]], 'embed' => ['https://example.com', 'http://unsicher.de', "https://x.de; script-src *"]]);
        $s = Settings::sources();

        self::assertSame(dirname(Settings::file()) . '/relativ/ordner', $s[0]['path']);
        self::assertSame(rtrim((string) getenv('HOME'), '/') . '/abc', $s[1]['path']);
        self::assertTrue($s[1]['openSource']);
        self::assertSame(['https://example.com'], Settings::embed());
    }
}
