<?php

declare(strict_types=1);

namespace GdlWeb\Tests;

use GdlWeb\Gdl\Engine;
use GdlWeb\Gdl\ParameterSet;
use GdlWeb\I18n\Messages;
use PHPUnit\Framework\TestCase;

final class MessagesTest extends TestCase
{
    public function testInterpreterMessagesInEnglish(): void
    {
        $engine = new Engine(contextFile: null);
        $cases = [
            "x = 1 / 0\n" => 'Division by zero',
            "BLOCK 1, 1\n" => 'BLOCK: too few parameters (3 expected, 2 given)',
            "DIM a[2]\nx = a[5]\n" => 'Array index out of range: A[5]',
            "IF 1 THEN\nBLOCK 1, 1, 1\n" => 'ENDIF missing (block starts here)',
            "x = SQR(-1)\n" => 'SQR: negative argument',
        ];
        foreach ($cases as $src => $en) {
            $r = $engine->run('', $src, '3d', ParameterSet::empty());
            self::assertNotNull($r->error, $src);
            self::assertSame($en, Messages::en($r->error['message']), "$src → {$r->error['message']}");
        }
        $r = $engine->run('', "x = y + 1\nCALL \"gibtsnicht\"\n", '3d', ParameterSet::empty());
        self::assertSame(['Uninitialized variable Y', 'Macro "gibtsnicht" not found – skipped'],
            array_map(fn ($w) => Messages::en($w['message']), $r->warnings));
    }

    public function testEveryPatternIsAValidRegex(): void
    {
        $samples = [
            'Makro "GetDWOplines" nur ohne Groß-/Kleinschreibung gefunden (GetDWOpLines)' => 'Macro "GetDWOplines" found only ignoring case (GetDWOpLines)',
            'GET/USE: nur 2 Werte im Puffer, 4 angefordert' => 'GET/USE: only 2 values in the buffer, 4 requested',
            'Zahl erwartet, Array/Dictionary gefunden' => 'Number expected, array/dictionary found',
            'CALLFUNCTION: Polylinie "p1" nicht gefunden' => 'CALLFUNCTION: polyline "p1" not found',
        ];
        foreach ($samples as $de => $en) {
            self::assertSame($en, Messages::en($de));
        }
        $patterns = (new \ReflectionClassConstant(Messages::class, 'PATTERNS'))->getValue();
        foreach ($patterns as [$p]) {
            self::assertNotFalse(@preg_match('~^' . $p . '$~su', ''), "Muster ungültig: $p");
        }
    }

    public function testPayloadKeepsObjectTexts(): void
    {
        $p = Messages::translate([
            'error' => ['script' => '3d', 'line' => 2, 'message' => 'Division durch Null'],
            'messages' => ['warnings' => [['message' => 'Nicht initialisierte Variable X']], 'prints' => [['text' => 'Division durch Null']]],
            'parameters' => [['description' => 'Interner Fehler']],
            'sync' => ['message' => '12 Objekte, 12 neu eingelesen, 18 Bilder'],
            'unbekannt' => ['message' => 'Etwas ganz Neues'],
        ]);
        self::assertSame('Division by zero', $p['error']['message']);
        self::assertSame('Uninitialized variable X', $p['messages']['warnings'][0]['message']);
        self::assertSame('Division durch Null', $p['messages']['prints'][0]['text']); // PRINT stays
        self::assertSame('Interner Fehler', $p['parameters'][0]['description']); // object data stays
        self::assertSame('12 objects, 12 read again, 18 images', $p['sync']['message']);
        self::assertSame('Etwas ganz Neues', $p['unbekannt']['message']); // no pattern: German
    }
}
