<?php

declare(strict_types=1);

namespace GdlWeb\Tests;

use GdlWeb\Http\Admin;
use GdlWeb\Http\Api;
use GdlWeb\Settings;
use GdlWeb\Storage\LibraryFolders;
use GdlWeb\Storage\LibrarySync;
use GdlWeb\Storage\ObjectStore;
use PHPUnit\Framework\TestCase;

final class LibraryFoldersTest extends TestCase
{
    private string $tmp;
    private ObjectStore $store;
    private LibraryFolders $folders;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/gdlweb-folders-' . bin2hex(random_bytes(4));
        mkdir("$this->tmp/bibliothek", 0777, true);
        Settings::set(['library' => "$this->tmp/bibliothek"]);
        $this->store = new ObjectStore("$this->tmp/storage/objects");
        $this->folders = new LibraryFolders("$this->tmp/bibliothek", $this->store);
    }

    protected function tearDown(): void
    {
        Settings::set(null);
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    /** files of a source object (02_source layout) as the admin page sends them */
    private static function object(string $name, string $script3d = "BLOCK 1, 1, 1\n"): array
    {
        $files = [];
        foreach (ObjectStore::SCRIPT_FILES as $type => $file) {
            $files[] = ['path' => "$name/$file", 'data' => base64_encode($type === '3d' ? $script3d : '')];
        }
        $files[] = ['path' => "$name/Parameters.xml", 'data' => base64_encode('<ParamSection><Parameters>'
            . '<Length Name="A"><Description><![CDATA["A"]]></Description><Value>1</Value></Length></Parameters></ParamSection>')];

        return $files;
    }

    private function api(): Api
    {
        return new Api($this->store, folders: $this->folders);
    }

    public function testUploadImportAndVisibility(): void
    {
        $id = $this->folders->create('Türen und Tore');
        self::assertSame('tueren-und-tore', $id);
        $r = $this->folders->upload($id, [...self::object('Haustür'), ['path' => 'Haustür/notiz.gsm', 'data' => base64_encode('x')]]);
        self::assertSame(9, $r['written']);
        self::assertSame(['Haustür/notiz.gsm'], $r['skipped']); // no GSM online
        $sync = (new LibrarySync($this->store))->run(only: $id, foldersOnly: true);
        self::assertSame('aktualisiert', $sync[0]['status']);

        $list = $this->folders->list();
        self::assertSame([['id' => $id, 'title' => 'Türen und Tore', 'visible' => true, 'openSource' => false, 'own' => true, 'objects' => 1]], $list);
        $objects = $this->api()->handle('GET', ['action' => 'objects'])[1]['objects'];
        self::assertCount(1, $objects);
        $objectId = $objects[0]['id'];

        // hidden: not in the public list and the folder choice — but by link (ordner=) and as single object (id=)
        $this->folders->save($id, ['visible' => false]);
        self::assertSame([], $this->api()->handle('GET', ['action' => 'objects'])[1]['objects']);
        self::assertSame([], $this->api()->handle('GET', ['action' => 'folders'])[1]['folders']);
        self::assertCount(1, $this->api()->handle('GET', ['action' => 'objects', 'ordner' => $id])[1]['objects']);
        self::assertCount(1, $this->api()->handle('GET', ['action' => 'folders', 'ordner' => $id])[1]['folders']);
        self::assertSame($objectId, $this->api()->handle('GET', ['action' => 'objects', 'id' => $objectId])[1]['objects'][0]['id']);
    }

    public function testFtpFolderSettingsOnlyFolderAndDelete(): void
    {
        // a folder made by FTP: its name becomes the id
        mkdir("$this->tmp/bibliothek/Treppen", 0777, true);
        $this->folders->upload('treppen', self::object('Wendeltreppe'));
        (new LibrarySync($this->store))->run(foldersOnly: true);
        self::assertSame('Treppen', $this->folders->list()[0]['title']);

        // a library of the package (no sources in bibliothek/): settings only, never emptied, not deletable
        $this->store->saveLibrary('paket', 'Aus dem Paket', '/irgendwo');
        $this->folders->save('paket', ['visible' => false]);
        (new LibrarySync($this->store))->run(foldersOnly: true);
        self::assertNotNull($this->store->libraryInfo('paket'));
        foreach (['delete' => fn () => $this->folders->delete('paket'), 'upload' => fn () => $this->folders->upload('paket', self::object('X'))] as $what => $f) {
            try {
                $f();
                self::fail("Paketbibliothek: $what nicht abgelehnt");
            } catch (\InvalidArgumentException) {
            }
        }

        $this->folders->delete('treppen');
        self::assertDirectoryDoesNotExist("$this->tmp/bibliothek/Treppen");
        self::assertNull($this->store->libraryInfo('treppen'));
        self::assertSame([], array_filter($this->store->list(), fn ($o) => $o['library'] === 'treppen'));
    }

    public function testWhichFoldersAreCollections(): void
    {
        $root = "$this->tmp/haupt";
        $write = function (string $dir, array $files): void {
            foreach ($files as $f) {
                @mkdir(dirname("$dir/{$f['path']}"), 0777, true);
                file_put_contents("$dir/{$f['path']}", (string) base64_decode($f['data']));
            }
        };
        // subfolders are collections, "_…" and hidden ones not, a .project keeps its name without the suffix
        $write("$root/Treppen", self::object('Wendel'));
        $write("$root/_gesichert", self::object('Alt'));
        $write("$root/Tueren.project/02_source", self::object('Tuer'));
        mkdir("$root/Tueren.project/01_gsms/Tueren", 0777, true);
        file_put_contents("$root/Bibliothek 27.lcf", 'x');  // a library container: a collection of its own
        file_put_contents("$root/_alt.lcf", 'x');
        self::assertSame(['treppen', 'tueren', 'bibliothek-27'], array_keys(LibraryFolders::collections($root)));
        // objects right inside (a 02_source): the main folder is one collection
        self::assertSame(['02-source'], array_keys(LibraryFolders::collections("$root/Tueren.project/02_source")));
        // the desktop app keeps settings outside the user's folders
        $f = new LibraryFolders($root, $this->store, "$this->tmp/einstellungen");
        $f->save('treppen', ['visible' => false, 'title' => 'Treppen innen']);
        self::assertFileDoesNotExist("$root/Treppen/ordner.json");
        self::assertFileExists("$this->tmp/einstellungen/treppen.json");
        self::assertFalse($f->settings('treppen')['visible']);
        Settings::set(['library' => $root, 'librarySettings' => "$this->tmp/einstellungen"]);
        $libs = array_column(LibrarySync::libraries(true), null, 'id');
        self::assertSame('Treppen innen', $libs['treppen']['title']);
        self::assertSame('project', $libs['tueren']['kind']);
        self::assertSame(['lcf', 'Bibliothek 27'], [$libs['bibliothek-27']['kind'], $libs['bibliothek-27']['title']]);
    }

    public function testUploadRejectsPathsOutsideTheCollectionAndReadsZip(): void
    {
        $id = $this->folders->create('Probe');
        $r = $this->folders->upload($id, [
            ['path' => '../ausserhalb.gdl', 'data' => base64_encode('x')],
            ['path' => '.versteckt/a.gdl', 'data' => base64_encode('x')],
            ['path' => 'ordner.json', 'data' => base64_encode('{"visible":false}')],
        ]);
        self::assertSame(0, $r['written']);
        self::assertFileDoesNotExist("$this->tmp/bibliothek/ausserhalb.gdl");
        self::assertTrue($this->folders->settings($id)['visible']);

        $zipFile = "$this->tmp/a.zip";
        $zip = new \ZipArchive();
        $zip->open($zipFile, \ZipArchive::CREATE);
        foreach (self::object('ZipObjekt') as $f) {
            $zip->addFromString($f['path'], (string) base64_decode($f['data']));
        }
        $zip->addFromString('../../boese.gdl', 'x');
        $zip->addFromString('__MACOSX/ZipObjekt/._x.gdl', 'x');
        $zip->close();
        $r = $this->folders->upload($id, [['path' => 'a.zip', 'data' => base64_encode((string) file_get_contents($zipFile))]]);
        self::assertSame(9, $r['written']);
        self::assertSame(['../../boese.gdl'], $r['skipped']);
        self::assertFileExists("$this->tmp/bibliothek/probe/ZipObjekt/4-3D-Script.gdl");
    }

    public function testDeleteOneObject(): void
    {
        $id = $this->folders->create('Zwei');
        $this->folders->upload($id, [...self::object('Eins'), ...self::object('Zwei')]);
        (new LibrarySync($this->store))->run(foldersOnly: true);
        $objects = array_values(array_filter($this->store->list(), fn ($o) => $o['library'] === $id));
        self::assertCount(2, $objects);
        $admin = new Admin($this->store, $this->folders, "$this->tmp/admin", '127.0.0.1', true);
        $r = $admin->handle('admin-delete-object', 'POST', ['id' => $id, 'object' => $objects[0]['id']], null, true);
        self::assertSame(200, $r[0]);
        self::assertCount(1, array_filter($this->store->list(), fn ($o) => $o['library'] === $id));
    }

    public function testAdminLogin(): void
    {
        $admin = fn (bool $local) => new Admin($this->store, $this->folders, "$this->tmp/admin", '1.2.3.4', $local);
        // no password: off online, open on this computer
        self::assertSame(403, $admin(false)->handle('admin-status', 'GET', [], null, false)[0]);
        self::assertTrue($admin(true)->handle('admin-status', 'GET', [], null, false)[1]['loggedIn']);

        Settings::set(['library' => "$this->tmp/bibliothek", 'admin' => ['password' => password_hash('geheim-genug', PASSWORD_DEFAULT)]]);
        $a = $admin(false);
        self::assertFalse($a->handle('admin-status', 'GET', [], null, false)[1]['loggedIn']);
        self::assertSame(401, $a->handle('admin-folders', 'POST', [], null, true)[0]);
        self::assertSame(401, $a->handle('admin-login', 'POST', ['password' => 'falsch'], null, true)[0]);
        // without the header of the admin page: refused (another site cannot send it)
        self::assertSame(400, $a->handle('admin-login', 'POST', ['password' => 'geheim-genug'], null, false)[0]);
        $r = $a->handle('admin-login', 'POST', ['password' => 'geheim-genug'], null, true);
        self::assertSame(200, $r[0]);
        $token = $r[2];
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        self::assertTrue($a->handle('admin-status', 'GET', [], $token, false)[1]['loggedIn']);
        self::assertSame(200, $a->handle('admin-create', 'POST', ['title' => 'Neu'], $token, true)[0]);
        // the stored session is the hash, not the token
        self::assertFileDoesNotExist("$this->tmp/admin/sessions/$token");
        $a->handle('admin-logout', 'POST', [], $token, true);
        self::assertFalse($a->handle('admin-status', 'GET', [], $token, false)[1]['loggedIn']);
    }
}
