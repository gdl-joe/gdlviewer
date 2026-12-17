<?php

declare(strict_types=1);

/**
 * Import compiled library parts (.gsm) as one library — for objects without a 02_source tree
 * (e.g. the selfGDL examples). Each GSM is converted with Archicad's LP_XMLConverter
 * (libpart2xml; standalone from the LibDev toolkit or the one inside Archicad); scripts and parameter list are split
 * by script type (Script_1D → 1-Master-Script.gdl …).
 *
 * .zip archives without a .gsm of the same name next to them are unpacked and imported too.
 *
 * Usage: php bin/import-gsm.php <folder with .gsm> --lib <id> [--title "<Titel>"] [--offen]
 */

use GdlWeb\Storage\GsmConverter;
use GdlWeb\Storage\ObjectStore;

require __DIR__ . '/../vendor/autoload.php';

$args = $argv;
$opt = function (string $name) use (&$args): ?string {
    $i = array_search($name, $args, true);
    if ($i === false) {
        return null;
    }
    $v = $args[$i + 1] ?? null;
    array_splice($args, $i, 2);

    return $v;
};
$library = $opt('--lib');
$title = $opt('--title') ?? $library;
// --offen: scripts are public anyway (selfGDL) → the viewer shows warnings with script lines
$open = ($i = array_search('--offen', $args, true)) !== false;
if ($open) {
    array_splice($args, $i, 1);
}
$dir = rtrim($args[1] ?? '', '/');
if ($library === null || !is_dir($dir)) {
    fwrite(STDERR, "Aufruf: php bin/import-gsm.php <Ordner mit .gsm> --lib <id> [--title \"<Titel>\"]\n");
    exit(1);
}
try {
    GsmConverter::converter();
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

$store = new ObjectStore(dirname(__DIR__) . '/storage/objects');
$store->saveLibrary($library, (string) $title, $dir, $open);
$tmp = sys_get_temp_dir() . '/gdlweb-gsm-' . bin2hex(random_bytes(4));
mkdir($tmp);
$imported = [];
$problems = 0;
$files = glob("$dir/*.gsm") ?: [];
// download archives without a loose .gsm next to them (selfGDL: some objects exist only as .zip)
foreach (glob("$dir/*.zip") ?: [] as $zip) {
    if (is_file(substr($zip, 0, -4) . '.gsm')) {
        continue;
    }
    $unz = "$tmp/zip/" . basename($zip, '.zip');
    mkdir($unz, 0777, true);
    exec('unzip -qq -o ' . escapeshellarg($zip) . ' "*.gsm" -d ' . escapeshellarg($unz) . ' 2>/dev/null');
    array_push($files, ...(glob("$unz/*.gsm") ?: []));
}
sort($files);
foreach ($files as $gsm) {
    $name = basename($gsm, '.gsm');
    $src = "$tmp/src/$name";
    try {
        $info = GsmConverter::toSource($gsm, $src);
    } catch (RuntimeException $e) {
        fwrite(STDERR, "  ✗ $name: " . $e->getMessage() . "\n");
        $problems++;
        continue;
    }
    ['placeable' => $placeable, 'ancestry' => $ancestry] = $info;

    $id = $library . '--' . ObjectStore::slug($name);
    try {
        $store->import($src, $id, ['library' => $library, 'gsm' => $name, 'placeable' => $placeable, 'ancestry' => $ancestry, 'wallOpening' => $info['wallOpening']]);
        $imported[$id] = true;
        try {
            // pictures of the dialog (UI_PICT) and the preview; optional, the scripts are in
            $store->importEmbeddedFromGsm($id, $gsm);
        } catch (Throwable) {
        }
        printf("  %s %s\n", $placeable ? '●' : '○', $name);
    } catch (Throwable $e) {
        fwrite(STDERR, "  ✗ $name: " . $e->getMessage() . "\n");
        $problems++;
    }
}
exec('rm -rf ' . escapeshellarg($tmp));

foreach ($store->list() as $o) {
    if ($o['library'] === $library && !isset($imported[$o['id']])) {
        $store->remove($o['id']);
        echo "  – entfernt: {$o['name']}\n";
    }
}
printf("Bibliothek %s (%s): %d Objekte%s\n", $library, $title, count($imported), $problems ? ", $problems Probleme" : '');
exit($problems ? 2 : 0);
