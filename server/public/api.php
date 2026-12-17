<?php

declare(strict_types=1);

use GdlWeb\Dev\DevSource;
use GdlWeb\Dev\DevStore;
use GdlWeb\Dev\Upload;
use GdlWeb\Http\Admin;
use GdlWeb\Http\Api;
use GdlWeb\Http\RateLimiter;
use GdlWeb\Http\ResultCache;
use GdlWeb\Settings;
use GdlWeb\Storage\LibraryFolders;
use GdlWeb\Storage\LibrarySync;
use GdlWeb\Storage\ObjectStore;

require __DIR__ . '/../vendor/autoload.php';

// English interface (?lang=en): every JSON answer leaves with the messages in English (I18n\Messages) — also the
// early answers and the one of the shutdown handler; pictures pass unchanged
// texts of the objects in Archicad packages (.libpack) follow the language of the interface (Storage\ObjectTexts)
GdlWeb\Storage\ObjectTexts::$language = ($_GET['lang'] ?? '') === 'en' ? 'en' : 'de';
if (($_GET['lang'] ?? '') === 'en') {
    ob_start(static function (string $out): string {
        $data = str_starts_with(ltrim($out), '{') ? json_decode($out, true) : null;

        return is_array($data) ? (string) json_encode(GdlWeb\I18n\Messages::translate($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $out;
    });
}

// PHP messages never go into the answer (they would break the JSON and name server paths); large objects need
// more memory than the 128 MB that Herd and many PHP installations allow (door handles: 2.9 MB 3D
// script, about 570 MB). A fatal error still answers in JSON.
ini_set('display_errors', '0');
if ((int) ini_get('memory_limit') > 0 && (int) ini_get('memory_limit') < 1024) {
    @ini_set('memory_limit', '1024M');
}
register_shutdown_function(static function (): void {
    $e = error_get_last();
    if ($e === null || !in_array($e['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE], true) || headers_sent()) {
        return;
    }
    error_log('GDL Web Viewer API: ' . $e['message']);
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    // the step limit of the interpreter is high (generated objects): an endless loop now usually ends here
    $error = match (true) {
        str_contains($e['message'], 'memory size') => 'Objekt zu groß für den Arbeitsspeicher des Servers (PHP memory_limit)',
        str_contains($e['message'], 'Maximum execution time') => 'Rechenzeit des Servers überschritten (PHP max_execution_time) – Objekt zu aufwendig oder Endlosschleife',
        default => 'Interner Fehler',
    };
    echo json_encode(['ok' => false, 'error' => $error], JSON_UNESCAPED_UNICODE);
});

// Storage lives outside the web root (public/) on purpose. The desktop app keeps it in the user's folder
// (GDLWEB_STORAGE), as the program folder is read-only there.
$storage = Settings::storage();
$store = new ObjectStore($storage . '/objects');
// answers per parameter state (same object + values → no new calculation)
$cache = new ResultCache($storage . '/cache/results');
// the admin's collections (bibliothek/): visibility for visitors, admin page
$folders = new LibraryFolders(Settings::library(), $store, Settings::librarySettings());
$api = new Api($store, cache: $cache, folders: $folders);

// libraries entered in config.json ("sources"): what changed is imported before the list or a calculation
// (offline use; at most every "autoSync" seconds, off with 0); without it the collection folders alone, every
// "librarySync" seconds (files added by FTP)
if (in_array($_GET['action'] ?? '', ['objects', 'folders', 'model', 'parameters'], true) && !isset($_GET['src']) && !isset($_GET['upload'])) {
    Settings::autoSync() > 0
        ? (new LibrarySync($store))->maybeRun(Settings::autoSync(), $storage . '/cache')
        : (new LibrarySync($store))->maybeRun(Settings::librarySync(), $storage . '/cache', foldersOnly: true);
}

$body = [];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    // folder upload (standalone use): up to 10 MB of sources, admin upload 20 MB, base64 in JSON
    $limit = match ($_GET['action'] ?? '') { 'upload' => 14_500_000, 'admin-upload' => 28_000_000, default => 1_000_000 };
    $raw = file_get_contents('php://input', length: $limit);
    $decoded = json_decode((string) $raw, true);
    $body = is_array($decoded) ? $decoded : [];
}

// A request from this computer: the loopback address AND a local host name. The loopback alone is not enough — a
// foreign page that rebinds its DNS name to 127.0.0.1 counts as same-origin in the browser (and may send the admin
// header), but the browser still sends the foreign name as Host. .test is reserved (Herd), .localhost as well.
$hostName = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
$fromHere = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
    && (in_array($hostName, ['localhost', '127.0.0.1', '[::1]'], true) || preg_match('/^[a-z0-9_.-]+\.(test|localhost)$/', $hostName) === 1);

// admin page (admin.html): collections, upload, visibility, links — see Http\Admin
if (str_starts_with((string) ($_GET['action'] ?? ''), 'admin-')) {
    $https = ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off';
    // "this computer" only where config.json allows it explicitly ("admin": {"local": true}: desktop app, own
    // installation) AND the request is local (see $fromHere); online the password is always needed
    $local = Settings::adminLocal() && $fromHere;
    $admin = new Admin($store, $folders, $storage . '/admin', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), $local);
    $r = $admin->handle((string) $_GET['action'], (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $body,
        is_string($_COOKIE[Admin::COOKIE] ?? null) ? $_COOKIE[Admin::COOKIE] : null, ($_SERVER['HTTP_X_GDL_ADMIN'] ?? '') === '1');
    if (isset($r[2])) {
        setcookie(Admin::COOKIE, $r[2], ['expires' => $r[2] === '' ? 1 : time() + Admin::LIFETIME, 'path' => '/',
            'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
    }
    http_response_code($r[0]);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($r[1], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Local live preview (VS Code): reads sources straight from <gdl-root>/<project>/02_source.
// Only with GDLWEB_DEV_ROOT set (bin/dev-viewer.sh) and only for requests from this computer —
// on the web server the variable is not set, so this branch never runs there.
$devRoot = getenv('GDLWEB_DEV_ROOT');
if (is_string($devRoot) && $devRoot !== '' && $fromHere && is_string($_GET['src'] ?? null)) {
    $dev = (new DevSource($devRoot, sys_get_temp_dir() . '/gdlweb-dev'))->open($_GET['src'], is_string($_GET['current'] ?? null) ? $_GET['current'] : null);
    if ($dev === null) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Kein Objekt gefunden (src)']);
        exit;
    }
    $api = new Api($dev['store'], true, cache: $cache, dev: [
        'id' => $dev['id'], 'dir' => $dev['dir'], 'stamp' => $dev['stamp'],
        'dirs' => array_combine(array_column($dev['store']->list(), 'id'), array_map(fn ($o) => $dev['store']->dirOf($o['id']), $dev['store']->list())),
        'project' => preg_replace('/\.project$/', '', basename($dev['project'])),
    ]);
}

// Standalone use: a folder uploaded in the browser (02_source or HSF), kept for an hour under a
// random token. The user's own sources → messages with line numbers.
$uploads = new Upload($storage . '/uploads');
// switched on per installation: config.json "upload", else resources/features.json (package: build-viewer.sh --mit-upload)
$uploadEnabled = Settings::upload();
if (($_GET['action'] ?? '') === 'upload' && !$uploadEnabled) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'Ordner-Upload ist auf diesem Server nicht freigeschaltet']);
    exit;
}
if (($_GET['action'] ?? '') === 'upload' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!(new RateLimiter($storage . '/ratelimit-upload', 10))->allow((string) ($_SERVER['REMOTE_ADDR'] ?? ''))) {
        http_response_code(429);
        echo json_encode(['ok' => false, 'error' => 'Zu viele Uploads – bitte kurz warten']);
        exit;
    }
    try {
        $up = $uploads->store(is_array($body['files'] ?? null) ? $body['files'] : []);
        $store = new DevStore((string) $uploads->project($up['token']), (string) $uploads->project($up['token']) . '/cache');
        echo json_encode(['ok' => true, 'token' => $up['token'], 'objects' => array_values(array_map(
            fn ($o) => ['id' => $o['id'], 'name' => $o['name'], 'library' => $o['library'], 'libraryTitle' => 'Hochgeladen', 'placeable' => $o['placeable']],
            $store->list(),
        ))], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (InvalidArgumentException|RuntimeException $e) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}
if (is_string($_GET['upload'] ?? null)) {
    $project = $uploads->project($_GET['upload']);
    if ($project === null) {
        http_response_code(410);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Upload abgelaufen – bitte den Ordner erneut öffnen']);
        exit;
    }
    $api = new Api(new DevStore($project, "$project/cache"), true, cache: $cache);
}

// computing actions are limited per client (images and lists are cheap)
$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
if (in_array($action, ['model', 'parameters'], true)
    && !(new RateLimiter($storage . '/ratelimit'))->allow((string) ($_SERVER['REMOTE_ADDR'] ?? ''))) {
    http_response_code(429);
    header('Content-Type: application/json; charset=utf-8');
    header('Retry-After: 60');
    echo json_encode(['ok' => false, 'error' => 'Zu viele Anfragen – bitte kurz warten']);
    exit;
}


try {
    [$status, $payload] = $api->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $_GET, $body);
} catch (Throwable $e) {
    error_log('GDL Web Viewer API: ' . $e->getMessage());
    [$status, $payload] = [500, ['ok' => false, 'error' => 'Interner Fehler']];
}
// why sources are missing (broken config.json, path not found) — names paths, so for this computer only
if ($action === 'objects' && $status === 200 && $fromHere) {
    $payload['problems'] = LibrarySync::problems($storage . '/cache');
}

http_response_code($status);
if (isset($payload['__file'])) {
    header('Content-Type: ' . $payload['__mime']);
    header('Cache-Control: public, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    readfile($payload['__file']);
    exit;
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
