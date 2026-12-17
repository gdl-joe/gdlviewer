<?php

declare(strict_types=1);

/**
 * Import a whole Archicad library (one project folder: 01_gsms + 02_source) into the server storage:
 * every object that is compiled into 01_gsms/<library>/ — placeable objects and macros (Storage\ProjectImporter).
 * Libraries entered in config.json are kept up to date by bin/sync-sources.php instead.
 *
 * Usage: php bin/import-library.php <path/to/Project.project> [--lib <id>] [--title "<Titel>"] [--pictures <folder>]
 *
 * - The GSM files in 01_gsms are the truth: only what is compiled there is imported.
 *   Source for 01_gsms/<lib>/<sub>/<Name>.gsm: 02_source/<sub>/<Name>, else 02_source/<Name>,
 *   else the only folder <Name> below 02_source (several candidates → error); no source at all →
 *   the GSM is converted with the LP_XMLConverter (only readable, i.e. not password-protected GSM).
 *   Older projects with source/ and library_xml/ instead of 02_source/ and 05_library_xml/ work too.
 * - Placeable comes from 05_library_xml/<Name>/<Name>.xml (IsPlaceable); without that file
 *   a "Makros" folder in the GSM path counts as not placeable.
 * - Doors/windows (subtype "Window Door" in the ancestry) are marked: their 3D is shown upright.
 * - UI pictures: all images below 01_gsms/<library>/ (shared by the library's objects).
 * - Objects of the library that are no longer in 01_gsms are removed from the storage.
 * - --pictures <folder>: embedded pictures an object lacks come from the GSM of the same name below <folder>
 *   (e.g. Archicad's library extracted with "LP_XMLConverter extractcontainer"; AC_Wido macros were saved without)
 */

use GdlWeb\Storage\ObjectStore;
use GdlWeb\Storage\ProjectImporter;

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
$libOpt = $opt('--lib');
$picturesOpt = $opt('--pictures');
$titleOpt = $opt('--title');
$project = rtrim($args[1] ?? '', '/');
if ($project === '' || !ProjectImporter::isProject($project)) {
    fwrite(STDERR, "Aufruf: php bin/import-library.php <Projekt.project> [--lib <id>] [--title \"<Titel>\"] [--pictures <Ordner>]\n");
    exit(1);
}
$projectName = preg_replace('/\.project$/', '', basename($project));
$library = $libOpt ?? ObjectStore::slug($projectName);
$title = $titleOpt ?? $projectName;

$importer = new ProjectImporter(new ObjectStore(dirname(__DIR__) . '/storage/objects'), function (string $line, bool $error): void {
    $error ? fwrite(STDERR, "$line\n") : print("$line\n");
});
try {
    $r = $importer->import($project, $library, $title, $picturesOpt);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
printf("Bibliothek %s (%s): %d Objekte, %d Bilder, %d Textdateien%s%s\n", $library, $title, $r['objects'], $r['images'], $r['texts'],
    $r['pictures'] ? ", {$r['pictures']} eingebettete Bilder aus --pictures" : '', $r['problems'] ? ", {$r['problems']} Probleme" : '');
exit($r['problems'] ? 2 : 0);
