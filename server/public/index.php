<?php

declare(strict_types=1);

// Local start through Herd (http://GDL_Web_Viewer.test, `herd link` in server/) or MAMP: Herd serves the
// files of public/ itself (api.php, textures/) and hands everything else to this file, which delivers the
// built interface from client/dist (`npm run build` in client/). Not part of the live package —
// deploy-config/build-viewer.sh copies client/dist into public/ there.
$dist = realpath(__DIR__ . '/../../client/dist');
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$file = $dist === false ? false : realpath($dist . ($path === '/' || $path === '' ? '/index.html' : $path));
if ($file === false || !str_starts_with($file, $dist . '/') || !is_file($file)) {
    http_response_code($dist === false ? 503 : 404);
    header('Content-Type: text/plain; charset=utf-8');
    echo $dist === false ? "Die Oberfläche ist noch nicht gebaut: im Ordner client/ „npm run build“ ausführen.\n" : "Nicht gefunden\n";
    return;
}
$types = ['html' => 'text/html; charset=utf-8', 'js' => 'text/javascript', 'css' => 'text/css', 'png' => 'image/png', 'jpg' => 'image/jpeg',
    'svg' => 'image/svg+xml', 'json' => 'application/json', 'woff2' => 'font/woff2', 'woff' => 'font/woff', 'pdf' => 'application/pdf', 'txt' => 'text/plain; charset=utf-8'];
header('Content-Type: ' . ($types[pathinfo($file, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
// only the hashed assets may be cached for good; index.html and the manuals are fresh after every build
header('Cache-Control: ' . (str_starts_with($path, '/assets/') ? 'public, max-age=31536000, immutable' : 'no-cache'));
readfile($file);
