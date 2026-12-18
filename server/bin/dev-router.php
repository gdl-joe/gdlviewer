<?php

declare(strict_types=1);

// Router for the local live preview (bin/dev-viewer.sh): built viewer from client/dist + API.
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path === '/api.php') {
    // the built-in server stops a request after 30 s; large generated objects (Flexi-Tree, 2026-11-08: ~27 s) need
    // more — only on this computer (app, VS Code, probe), the web server uses public/api.php with its own limit
    @set_time_limit(120);
    require __DIR__ . '/../public/api.php';
    return true;
}
// realpath() answers with the system's separator (Windows: \ — desktop app), so compare with DIRECTORY_SEPARATOR
$sep = DIRECTORY_SEPARATOR;
$dist = realpath(__DIR__ . '/../../client/dist');
$file = realpath($dist . ($path === '/' ? '/index.html' : $path));
if ($file === false || !str_starts_with($file, $dist . $sep) || !is_file($file)) {
    // textures: the folder of GDLWEB_TEXTURES (desktop app: taken from Archicad), then server/public/textures (with the viewer)
    $env = getenv('GDLWEB_TEXTURES');
    $file = false;
    foreach (array_unique(array_filter([is_string($env) && $env !== '' ? $env : null, __DIR__ . '/../public/textures'])) as $dir) {
        $textures = realpath($dir);
        $hit = str_starts_with($path, '/textures/') && $textures !== false ? realpath($textures . '/' . basename($path)) : false;
        if ($hit !== false && str_starts_with($hit, $textures . $sep) && is_file($hit)) {
            $file = $hit;
            break;
        }
    }
    if ($file === false) {
        http_response_code(404);
        return true;
    }
}
$types = ['html' => 'text/html; charset=utf-8', 'js' => 'text/javascript', 'css' => 'text/css', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'svg' => 'image/svg+xml', 'json' => 'application/json',
    'woff2' => 'font/woff2', 'woff' => 'font/woff', 'pdf' => 'application/pdf', 'txt' => 'text/plain; charset=utf-8', 'jpeg' => 'image/jpeg'];
header('Content-Type: ' . ($types[pathinfo($file, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
header('Cache-Control: no-cache');
readfile($file);
return true;
