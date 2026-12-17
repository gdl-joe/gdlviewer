<?php

declare(strict_types=1);

/**
 * Attach texture images to the surfaces of an attribute table.
 *
 * Looks up every surface's texture name in a folder of Archicad texture images
 * (extracted "[TImg] Texturen 27" of the Archicad library, see LP_XMLConverter extractcontainer),
 * converts them to JPEG ≤ 512 px with macOS "sips" into public/textures/ and records the file
 * in storage/attributes/<name>.json.
 *
 * Usage: php bin/import-textures.php <name> <texture dir>
 *        php bin/import-textures.php --archicad [<name>]   (from the installed Archicad, see Attributes\TextureImport)
 */

require __DIR__ . '/../vendor/autoload.php';

// --archicad [<attribute table>]: the images from the installed Archicad into the textures folder (Settings::textures:
// GDLWEB_TEXTURES or public/textures) — desktop app; nothing is written into the table, its texture names decide
if (($argv[1] ?? '') === '--archicad') {
    $name = $argv[2] ?? 'ac27-standard';
    $own = dirname(__DIR__) . "/storage/attributes/$name.json";
    $table = json_decode((string) @file_get_contents(is_file($own) ? $own : dirname(__DIR__) . '/resources/attributes-ac27.json'), true);
    if (!is_array($table)) {
        fwrite(STDERR, "Attributtabelle $name fehlt\n");
        exit(1);
    }
    $names = [];
    foreach ($table['materials'] ?? [] as $m) {
        if (!empty($m['texture']['name'])) {
            $names[] = (string) $m['texture']['name'];
        }
    }
    $sources = GdlWeb\Attributes\TextureImport::archicadSources(preg_match('/(\d{2})/', $name, $v) === 1 ? (int) $v[1] : 27);
    if ($sources === []) {
        echo "Kein Archicad gefunden – Texturen bleiben aus\n";
        exit(0);
    }
    $r = (new GdlWeb\Attributes\TextureImport(GdlWeb\Settings::textures(), fn (string $l) => print("$l\n")))->import($names, $sources);
    printf("Texturen: %d von %d vorhanden%s\n", $r['found'], count(array_unique($names)), $r['missing'] ? ', ' . count($r['missing']) . ' nicht in Archicad gefunden' : '');
    exit(0);
}

if ($argc < 3) {
    fwrite(STDERR, "Aufruf: php bin/import-textures.php <attributtabelle> <Texturordner>\n");
    exit(1);
}
[, $name, $dir] = $argv;
$tableFile = dirname(__DIR__) . "/storage/attributes/$name.json";
$outDir = dirname(__DIR__) . '/public/textures';
if (!is_file($tableFile) || !is_dir($dir) || !is_executable('/usr/bin/sips')) {
    fwrite(STDERR, "Attributtabelle, Texturordner oder sips fehlt\n");
    exit(1);
}
@mkdir($outDir, 0755, true);

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (preg_match('/\.(jpe?g|png|tiff?)$/i', $f->getFilename()) === 1) {
        $files[mb_strtolower(pathinfo($f->getFilename(), PATHINFO_FILENAME))] ??= $f->getPathname();
    }
}

$table = json_decode((string) file_get_contents($tableFile), true);
$found = 0;
$missing = [];
foreach ($table['materials'] as $idx => &$m) {
    if (empty($m['texture']['name'])) {
        continue;
    }
    $src = $files[mb_strtolower($m['texture']['name'])] ?? null;
    if ($src === null) {
        $missing[] = $m['texture']['name'];
        unset($m['texture']['file']);
        continue;
    }
    $target = substr(md5($m['texture']['name']), 0, 16) . '.jpg';
    if (!is_file("$outDir/$target")) {
        exec('/usr/bin/sips -s format jpeg -s formatOptions 82 -Z 512 ' . escapeshellarg($src) . ' --out ' . escapeshellarg("$outDir/$target") . ' 2>/dev/null', $o, $code);
        if ($code !== 0) {
            $missing[] = $m['texture']['name'] . ' (Umwandlung)';
            continue;
        }
    }
    $m['texture']['file'] = "textures/$target";
    $found++;
}
unset($m);
file_put_contents($tableFile, json_encode($table, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
printf("%d Texturen zugeordnet, %d fehlen\n", $found, count($missing));
if ($missing !== []) {
    echo '  fehlend: ' . implode(' | ', array_slice($missing, 0, 20)) . (count($missing) > 20 ? ' …' : '') . "\n";
}
