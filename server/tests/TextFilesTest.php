<?php

declare(strict_types=1);

namespace GdlWeb\Tests;

use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\MacroLibrary;
use GdlWeb\Gdl\ParameterSet;
use GdlWeb\Service\ModelService;
use GdlWeb\Storage\ObjectStore;
use PHPUnit\Framework\TestCase;

final class TextFilesTest extends TestCase
{
    public function testDownloadNamesAreAlwaysText(): void
    {
        // the old GDL WebControl wrote files unasked, e.g. a script into an autostart folder: here only a
        // download on click, and never under a name a system would run
        $cases = [
            'C:\\Users\\x\\AppData\\Roaming\\Microsoft\\Windows\\Start Menu\\Programs\\Startup\\autorun.bat' => 'autorun.bat.txt',
            'Macintosh HD:Users:user:start.command' => 'start.command.txt',
            '/tmp/x.sh' => 'x.sh.txt',
            'evil.txt.exe' => 'evil.txt.exe.txt',
            '..profile' => 'profile.txt',
            'a<b>c|d.txt' => 'a_b_c_d.txt',
            '' => 'ausgabe.txt',
            'Macintosh HD:Users:user:kanal.txt' => 'kanal.txt',
            'Liste.CSV' => 'Liste.CSV',
            'Stückliste (2).txt' => 'Stückliste (2).txt',
        ];
        foreach ($cases as $in => $out) {
            self::assertSame($out, ModelService::safeFileName($in), $in);
        }
    }

    public function testReadsTextFilesOfTheLibraryOnly(): void
    {
        // label object: OPEN("TEXT", "Makroliste.txt", "separator='\t', mode = ro, Library") + INPUT
        $file = tempnam(sys_get_temp_dir(), 'gdlweb-txt');
        file_put_contents($file, "\u{FEFF}Symbol_01\t12,5\nSymbol_02\t3\n\n");
        $engine = new Engine(contextFile: null);
        $engine->useMacros(new MacroLibrary([], ['liste.txt' => $file]));
        $r = $engine->run('', <<<'GDL'
            ch = OPEN("TEXT", "Liste.txt", "separator='\t', mode = ro, Library")
            n = INPUT(ch, 1, 1, a, b)
            PRINT n, a, b
            n = INPUT(ch, 2, 2, c, d)
            PRINT n, c, d
            n = INPUT(ch, 3, 1, e)
            PRINT n
            CLOSE ch
            PRINT OPEN("TEXT", "Liste.txt", "MODE=RO, FULLPATH"), OPEN("TEXT", "../../../etc/passwd", "MODE=RO, LIBRARY")
            PRINT OPEN("TEXT", "x:y:liste.txt", "MODE=RO, LIBRARY") > 0
            GDL, '2d', ParameterSet::empty());
        @unlink($file);
        self::assertNull($r->error, json_encode($r->error));
        // only the file name counts (a path never leaves the library); FULLPATH reading is never allowed
        self::assertSame(['2 Symbol_01 12,5', '1 3 0', '-1', '0 0', '1'], array_column($r->prints, 'text'));
        self::assertSame([], $r->files);                                  // reading writes nothing
    }

    public function testFilesOfTheTextAddOnAreOfferedWithoutPath(): void
    {
        $tmp = sys_get_temp_dir() . '/gdlweb-files-' . bin2hex(random_bytes(4));
        mkdir("$tmp/src/Liste", 0777, true);
        file_put_contents("$tmp/src/Liste/1-Master-Script.gdl", '');
        file_put_contents("$tmp/src/Liste/3-2D-Script.gdl", "ch = OPEN(\"TEXT\", \"Macintosh HD:Users:x:Stueckliste.txt\", \"MODE=WO, FULLPATH\")\nOUTPUT ch, 1, 0, \"Pos\", 2\nCLOSE ch\nLINE2 0, 0, 1, 0\n");
        file_put_contents("$tmp/src/Liste/Parameters.xml", '<ParamSection><Parameters/></ParamSection>');
        $store = new ObjectStore("$tmp/store/objects");
        $store->import("$tmp/src/Liste", 'liste');

        $r = (new ModelService($store))->build('liste', views: ['2d']);
        self::assertCount(1, $r['files']);
        self::assertSame('Stueckliste.txt', $r['files'][0]['name']);
        self::assertSame("\u{FEFF}Pos\t2\n", $r['files'][0]['content']);
        self::assertFalse($r['files'][0]['truncated']);
        exec('rm -rf ' . escapeshellarg($tmp));
    }
}
