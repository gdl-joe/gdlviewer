<?php

declare(strict_types=1);

namespace GdlWeb\Tests;

use GdlWeb\Dev\DevStore;
use GdlWeb\Dev\Upload;
use GdlWeb\Service\ModelService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class UploadTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/gdlweb-up-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    private static function f(string $path, string $content): array
    {
        return ['path' => $path, 'data' => base64_encode($content)];
    }

    public function testSourceFolderAndHsfWithMacro(): void
    {
        $params = '<ParamSection><Parameters><Length Name="A"><Description><![CDATA["A"]]></Description><Value>2</Value></Length></Parameters></ParamSection>';
        $up = new Upload($this->tmp);
        $r = $up->store([
            // 02_source layout
            self::f('Bibliothek/Tisch/1-Master-Script.gdl', ''),
            self::f('Bibliothek/Tisch/4-3D-Script.gdl', "CALL \"Bein\" PARAMETERS A = A\n"),
            self::f('Bibliothek/Tisch/Parameters.xml', $params),
            // HSF layout (macro, with BOM like LP_XMLConverter writes it)
            self::f('Bibliothek/Bein/scripts/3d.gdl', "\u{FEFF}BLOCK A, 0.1, 0.7\n"),
            self::f('Bibliothek/Bein/paramlist.xml', "\u{FEFF}" . $params),
            self::f('Bibliothek/Bein/libpartdata.xml', '<LibpartData><Identification><IsPlaceable>false</IsPlaceable></Identification></LibpartData>'),
            self::f('../../etc/passwd', 'x'),
            self::f('Bibliothek/.git/config', 'x'),
        ]);
        self::assertSame(2, $r['objects']);
        $project = $up->project($r['token']);
        self::assertNotNull($project);
        self::assertFileDoesNotExist("$project/etc/passwd");

        $store = new DevStore($project, "$project/cache");
        $list = array_column($store->list(), 'placeable', 'name');
        self::assertSame(['Bein' => false, 'Tisch' => true], $list);
        $model = (new ModelService($store, detailedErrors: true))->build('dev--tisch', views: ['3d']);
        self::assertCount(1, $model['scene']['bodies'], 'macro from the HSF folder was called');
    }

    public function testPictureAddedToALibrarySubfolderIsFound(): void
    {
        $project = "$this->tmp/Demo.project";
        mkdir("$project/02_source/Tisch", 0777, true);
        mkdir("$project/01_gsms/Demo/Makros/Grafiken", 0777, true);
        file_put_contents("$project/02_source/Tisch/1-Master-Script.gdl", '');
        file_put_contents("$project/02_source/Tisch/Parameters.xml", '<ParamSection><Parameters></Parameters></ParamSection>');
        file_put_contents("$project/01_gsms/Demo/Makros/Grafiken/alt.png", 'png-alt');
        $lib = "$project/01_gsms/Demo";
        touch($lib, 1_000_000);

        $store = new DevStore($project, "$project/cache");
        self::assertNotNull($store->image('dev--tisch', 'alt'));
        self::assertNull($store->image('dev--tisch', 'neu'));

        // a new picture in the subfolder — the library folder keeps its date
        file_put_contents("$project/01_gsms/Demo/Makros/Grafiken/neu.png", 'png-neu');
        touch($lib, 1_000_000);
        clearstatcache();
        $store = new DevStore($project, "$project/cache");
        self::assertSame('png-neu', file_get_contents($store->image('dev--tisch', 'neu')[0]));
    }

    public function testRejectsFoldersWithoutObjectsAndBadTokens(): void
    {
        $up = new Upload($this->tmp);
        self::assertNull($up->project('../x'));
        self::assertNull($up->project(str_repeat('a', 32)));
        $this->expectException(InvalidArgumentException::class);
        $up->store([self::f('Fotos/bild.png', 'x')]);
    }
}
