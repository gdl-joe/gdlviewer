<?php

declare(strict_types=1);

/**
 * Command coverage: which GDL commands and functions the library uses, how often, and how far
 * the viewer supports them → analyse/befehlsabdeckung.md.
 *
 * Sources: <gdl-root>/<project>/02_source (projects) and the imported selfGDL library.
 * The state comes from the code itself (interpreter, 2D, 3D, dialog, functions), so the list
 * stays right after every extension. The columns "Prio" and "Notiz" are kept on regeneration.
 *
 * Usage: php bin/command-coverage.php <<gdl-root> root>   (or GDL_DEVELOP=<root>; GDLWEB_COMMAND_REFERENCE:
 *        folder of the GDL Reference 28 pages, default ../GDL-Brain/split/commands next to the project)
 */

use GdlWeb\Dev\CommandSupport;
use GdlWeb\Gdl\Lexer;
use GdlWeb\Gdl\Token;
use GdlWeb\Storage\ObjectStore;

require __DIR__ . '/../vendor/autoload.php';
ini_set('memory_limit', '1G'); // all project sources are lexed (128 MB ran out on 2026-10-09)

$devRoot = $argv[1] ?? (getenv('GDL_DEVELOP') ?: '');
if ($devRoot === '' || !is_dir($devRoot)) {
    fwrite(STDERR, "Ordner mit den GDL-Projekten angeben: php bin/command-coverage.php <Ordner> (oder GDL_DEVELOP)\n");
    exit(1);
}
$server = dirname(__DIR__);
$out = dirname($server) . '/analyse/befehlsabdeckung.md';
$reference = getenv('GDLWEB_COMMAND_REFERENCE') ?: dirname(__DIR__, 3) . '/GDL-Brain/split/commands';

// ------------------------------------------------------------------ what the viewer supports

$support = CommandSupport::read("$server/src");
// recognised, but without visible result yet / without visible effect in a viewer
$partial = CommandSupport::PARTIAL;
$noEffect = CommandSupport::NO_EFFECT;
$pending = $support['pending'];
$done = $support['commands'];
$doneFn = $support['functions'];

// GDL Reference 28 file names = known commands/functions (filters variable names and typos)
$known = [];
foreach (glob("$reference/*.md") ?: [] as $f) {
    $stem = basename($f, '.md');
    if (preg_match('/^[a-z0-9_]+$/', $stem) === 1) {
        $known[strtoupper($stem)] = true;
    }
}
$known += $noEffect + $done + $doneFn + array_fill_keys($pending, true) + array_fill_keys(array_keys($partial), true);

// ------------------------------------------------------------------ usage

$objects = []; // source key → [dir => true]
foreach (glob("$devRoot/*/02_source/{*,*/*}/1-Master-Script.gdl", GLOB_BRACE) ?: [] as $f) {
    $objects['projekte'][dirname($f)] = true;
}
foreach ((new ObjectStore("$server/storage/objects"))->list() as $o) {
    if ($o['library'] === 'selfgdl') {
        $objects['selfgdl']["$server/storage/objects/{$o['id']}"] = true;
    }
}
// selfgdl list() shows placeable objects only; add the others
foreach (glob("$server/storage/objects/selfgdl--*", GLOB_ONLYDIR) ?: [] as $d) {
    $objects['selfgdl'][$d] = true;
}

$skipWords = ['AND', 'OR', 'EXOR', 'MOD', 'NOT', 'THEN', 'ELSE', 'TO', 'STEP', 'GOTO', 'GOSUB', 'IF', 'ALL', 'DEFAULT', 'RETURNED_PARAMETERS'];
$lexer = new Lexer();
$use = ['cmd' => [], 'fn' => []]; // name → [source → [dir => true], 'n' => count]
foreach ($objects as $source => $dirs) {
    foreach (array_keys($dirs) as $dir) {
        // only the scripts the viewer runs (no properties, no migration scripts)
        foreach (array_intersect_key(ObjectStore::SCRIPT_FILES, array_flip(['master', 'parameter', '2d', '3d', 'ui'])) as $file) {
            if (!is_file("$dir/$file")) {
                continue;
            }
            try {
                $statements = $lexer->statements((string) file_get_contents("$dir/$file"));
            } catch (Throwable) {
                continue;
            }
            $inParagraph = false;
            foreach ($statements as $st) {
                $t = $st['tokens'];
                $n = count($t);
                // lines inside PARAGRAPH … ENDPARAGRAPH are text, not commands
                if ($t === []) {
                    continue;
                }
                if ($t[0]->isWord('PARAGRAPH') || $t[0]->isWord('ENDPARAGRAPH')) {
                    $inParagraph = $t[0]->isWord('PARAGRAPH');
                } elseif ($inParagraph && !in_array($t[0]->upper ?? '', ['PEN', 'STYLE', 'SET', 'MATERIAL'], true)) {
                    continue;
                }
                for ($i = 0; $i < $n; $i++) {
                    if ($t[$i]->type !== Token::ID) {
                        continue;
                    }
                    $name = $t[$i]->upper;
                    $next = $t[$i + 1] ?? null;
                    $startsStatement = $i === 0 || $t[$i - 1]->isWord('THEN') || $t[$i - 1]->isWord('ELSE');
                    $isAssignment = $next !== null && ($next->isOp('=') || $next->isOp('[') || $next->isOp('.'));
                    if ($startsStatement && !$isAssignment) {
                        $kind = 'cmd';
                    } elseif (!$startsStatement && $next !== null && $next->isOp('(') && !in_array($name, $skipWords, true)) {
                        $kind = 'fn';
                    } elseif (!$startsStatement && $next !== null && $next->isOp('{') && isset($t[$i + 4]) && $t[$i + 4]->isOp('(')) {
                        $kind = 'fn'; // REQUEST{2}( … )
                    } else {
                        continue;
                    }
                    if (!isset($known[$name])) {
                        continue;
                    }
                    $use[$kind][$name][$source][$dir] = true;
                    $use[$kind][$name]['n'] = ($use[$kind][$name]['n'] ?? 0) + 1;
                }
            }
        }
    }
}

// ------------------------------------------------------------------ keep own columns

$own = [];
if (is_file($out)) {
    foreach (file($out) as $line) {
        $c = array_map('trim', explode('|', $line));
        if (count($c) >= 9 && preg_match('/^`([A-Z0-9_]+)`$/', $c[1], $m) === 1) {
            $own[$m[1]] = ['prio' => $c[7], 'notiz' => $c[8]];
        }
    }
}

// ------------------------------------------------------------------ write

$state = function (string $name, string $kind) use ($done, $doneFn, $partial, $noEffect): array {
    if (isset($noEffect[$name])) {
        return [4, 'ohne Wirkung', $noEffect[$name]];
    }
    if (isset($partial[$name])) {
        return [2, 'teilweise', $partial[$name]];
    }
    if ($kind === 'cmd' ? isset($done[$name]) : isset($doneFn[$name])) {
        return [3, 'fertig', ''];
    }

    return [1, 'fehlt', ''];
};
$table = function (string $kind) use ($use, $state, $own): array {
    $rows = [];
    foreach ($use[$kind] as $name => $u) {
        [$order, $label, $hint] = $state($name, $kind);
        $rows[] = [$order, -count($u['projekte'] ?? []) - count($u['selfgdl'] ?? []), $name,
            sprintf('| `%s` | %s | %d | %d | %d | %s | %s | %s |', $name, $label, count($u['projekte'] ?? []), count($u['selfgdl'] ?? []), $u['n'],
                $hint, $own[$name]['prio'] ?? '', $own[$name]['notiz'] ?? '')];
    }
    usort($rows, fn ($a, $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

    return $rows;
};
$count = fn (array $rows, int $o) => count(array_filter($rows, fn ($r) => $r[0] === $o));
$head = "| Befehl | Stand | Objekte Projekte | Objekte selfGDL | Vorkommen | Hinweis | Prio | Notiz |\n|---|---|---:|---:|---:|---|---|---|\n";

$md = "# Befehlsabdeckung des GDL Web Viewers\n\n"
    . 'Erzeugt am ' . date('Y-m-d') . ' mit `php server/bin/command-coverage.php` aus ' . count($objects['projekte'] ?? []) . ' Projektobjekten ('
    . "`<gdl-root>/*/02_source`) und " . count($objects['selfgdl'] ?? []) . " selfGDL-Objekten.\n"
    . "Der Stand kommt aus dem Code des Viewers. **Prio** und **Notiz** sind Deine Spalten — sie bleiben beim nächsten Lauf erhalten.\n"
    . "Gezählt werden die Skripte, die der Viewer ausführt (Master, Parameter, 2D, 3D, Interface).\n"
    . "Sortierung: fehlt → teilweise → fertig → ohne Wirkung, darin nach Anzahl der Objekte.\n\n";
foreach (['cmd' => 'Befehle', 'fn' => 'Funktionen'] as $kind => $title) {
    $rows = $table($kind);
    $md .= "## $title\n\n" . sprintf("%d fehlen · %d teilweise · %d fertig · %d ohne Wirkung\n\n", $count($rows, 1), $count($rows, 2), $count($rows, 3), $count($rows, 4))
        . ($kind === 'fn' ? str_replace('| Befehl |', '| Funktion |', $head) : $head)
        . implode("\n", array_column($rows, 3)) . "\n\n";
}
file_put_contents($out, $md);
echo "→ $out\n";
