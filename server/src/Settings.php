<?php

declare(strict_types=1);

namespace GdlWeb;

/**
 * Installation settings: server/config.json (outside the web root; example: config.example.json).
 * Without the file the viewer runs with what is in storage/ and the defaults below.
 *
 *   sources    list of library sources: {"path": "...", "id"?, "title"?, "openSource"?, "pictures"?, "exclude"?}
 *              path = a project folder (01_gsms + 02_source), a folder of such projects, or any folder with
 *              source folders, HSF folders, library-part XML or GSM files (see Storage\LibrarySync)
 *   autoSync   seconds between checks of the sources for changes (0 = only with bin/sync-sources.php)
 *   converter  path of LP_XMLConverter (GSM sources); else $LP_XMLCONVERTER, else the newest installed Archicad (GsmConverter)
 *   upload     folder upload in the browser ("Öffnen"); else resources/features.json
 *   embed      sites that may embed the viewer (Content-Security-Policy frame-ancestors, upload package)
 *   package    name of the upload package (deploy-config/build-viewer.sh)
 *   library    main folder of the admin's collections (default server/bibliothek): one subfolder per collection
 *              (Storage\LibraryFolders); never part of the upload package, never deleted by an update
 *   librarySync seconds between checks of that folder for files added by FTP (default 60, 0 = off)
 *   libraryWritable false: the admin page neither uploads nor deletes in the main folder (desktop app: the folder is
 *              the user's own library, managed in Finder/Explorer)
 *   librarySettings folder for the settings of the collections (<id>.json) instead of ordner.json inside them
 *              (desktop app: nothing is written into the user's folders)
 *   admin      {"password": "<hash of bin/admin-password.php>", "local": true} — admin page with password; "local":
 *              without password for requests from this computer (desktop app, own installation — never online)
 *   live       settings that build-viewer.sh writes into the server's config.json, e.g. {"admin": {"password": …}}
 *
 * Relative paths count from the folder of the config file, "~/" is the home folder.
 * Another file: environment variable GDLWEB_CONFIG.
 */
final class Settings
{
    /** @var array<string, mixed>|null */
    private static ?array $data = null;

    /** Why config.json was ignored (invalid JSON, with line and column), else null. */
    private static ?string $error = null;

    public static function file(): string
    {
        $env = getenv('GDLWEB_CONFIG');

        return is_string($env) && $env !== '' ? $env : dirname(__DIR__) . '/config.json';
    }

    /** @return array<string, mixed> */
    public static function all(): array
    {
        if (self::$data === null) {
            $raw = @file_get_contents(self::file());
            $json = $raw === false ? [] : json_decode($raw, true);
            self::$error = null;
            if (!is_array($json)) {
                // a broken file must not take the viewer down: it runs as without one; the log, the CLI tools
                // and (local requests only) the status bar say where the mistake is
                self::$error = 'config.json ist kein gültiges JSON und wird ignoriert – ' . self::jsonMistake((string) $raw);
                $msg = 'GDL Web Viewer: ' . self::$error . ' (' . self::file() . ')';
                PHP_SAPI === 'cli' ? fwrite(STDERR, "$msg\n") : error_log($msg);
                $json = [];
            }
            self::$data = $json;
        }

        return self::$data;
    }

    /** For tests and tools: use these settings instead of the file (null = read the file again). */
    public static function set(?array $data): void
    {
        self::$data = $data;
        self::$error = null;
    }

    /** Why config.json is ignored, e.g. "… Zeile 2, Spalte 5: Name in Anführungszeichen erwartet …"; null if it is fine. */
    public static function error(): ?string
    {
        self::all();

        return self::$error;
    }

    /**
     * Where a JSON text breaks and what is expected there — PHP's json_decode() does not tell the position.
     * A small parser of the JSON grammar; the hints name the mistakes that deleting entries by hand leaves.
     */
    public static function jsonMistake(string $text): string
    {
        $i = 0;
        $n = strlen($text);
        if (str_starts_with($text, "\u{FEFF}")) {
            $i = 3;
        }
        $fail = static function (int $at, string $what): never {
            throw new \UnexpectedValueException($what, $at);
        };
        $ws = static function () use (&$i, $n, $text): void {
            while ($i < $n && str_contains(" \t\r\n", $text[$i])) {
                $i++;
            }
        };
        $value = null;
        $value = static function () use (&$value, &$i, $n, $text, $ws, $fail): void {
            $ws();
            $c = $text[$i] ?? '';
            if ($c === '{' || $c === '[') {
                $close = $c === '{' ? '}' : ']';
                $i++;
                $ws();
                if (($text[$i] ?? '') === $close) {
                    $i++;

                    return;
                }
                while (true) {
                    $ws();
                    if ($c === '{') {
                        if (($text[$i] ?? '') !== '"') {
                            $fail($i, in_array($text[$i] ?? '', ['}', ']'], true)
                                ? 'Komma vor „' . $text[$i] . '“ zu viel'
                                : 'Name in Anführungszeichen erwartet (fehlt z. B. „"sources": [“?)');
                        }
                        $value();
                        $ws();
                        if (($text[$i] ?? '') !== ':') {
                            $fail($i, 'Doppelpunkt nach dem Namen erwartet');
                        }
                        $i++;
                    }
                    $ws();
                    if ($c === '[' && ($text[$i] ?? '') === ']') {
                        $fail($i, 'Komma vor „]“ zu viel');
                    }
                    $value();
                    $ws();
                    $d = $text[$i] ?? '';
                    if ($d === ',') {
                        $i++;
                        continue;
                    }
                    if ($d === $close) {
                        $i++;

                        return;
                    }
                    $fail($i, $d === '' ? "„{$close}“ fehlt am Ende" : "Komma oder „{$close}“ erwartet (Komma vergessen?)");
                }
            }
            if ($c === '"') {
                for ($i++; $i < $n && $text[$i] !== '"'; $i++) {
                    if ($text[$i] === '\\') {
                        $i++;
                    }
                }
                if ($i >= $n) {
                    $fail($i, 'Anführungszeichen nicht geschlossen');
                }
                $i++;

                return;
            }
            if (preg_match('/\G(?:true|false|null|-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?)/', $text, $m, 0, $i) === 1) {
                $i += strlen($m[0]);

                return;
            }
            $fail($i, $c === '' ? 'Text endet zu früh' : 'Wert erwartet (Text in Anführungszeichen, Zahl, true/false, { oder [)');
        };
        try {
            $value();
            $ws();
            if ($i < $n) {
                $fail($i, 'nach dem Ende noch Text');
            }

            return 'Fehler nicht gefunden';
        } catch (\UnexpectedValueException $e) {
            $at = $e->getCode();
            $before = substr($text, 0, $at);
            $line = substr_count($before, "\n") + 1;
            $col = mb_strlen(substr($before, (int) strrpos("\n" . $before, "\n"))) + 1;

            return "Zeile $line, Spalte $col: " . $e->getMessage();
        }
    }

    /**
     * @return list<array{path: string, id: ?string, title: ?string, openSource: bool, pictures: ?string, exclude: list<string>}>
     */
    public static function sources(): array
    {
        $out = [];
        foreach ((array) (self::all()['sources'] ?? []) as $s) {
            $s = is_string($s) ? ['path' => $s] : $s;
            if (!is_array($s) || !is_string($s['path'] ?? null) || $s['path'] === '') {
                continue;
            }
            $out[] = [
                'path' => self::path($s['path']),
                'id' => is_string($s['id'] ?? null) ? $s['id'] : null,
                'title' => is_string($s['title'] ?? null) ? $s['title'] : null,
                'openSource' => ($s['openSource'] ?? false) === true,
                'pictures' => is_string($s['pictures'] ?? null) ? self::path($s['pictures']) : null,
                'exclude' => array_values(array_filter((array) ($s['exclude'] ?? []), 'is_string')),
            ];
        }

        return $out;
    }

    public static function autoSync(): int
    {
        return max(0, (int) (self::all()['autoSync'] ?? 0));
    }

    public static function converter(): ?string
    {
        $c = self::all()['converter'] ?? null;

        return is_string($c) && $c !== '' ? self::path($c) : null;
    }

    public static function upload(): bool
    {
        $c = self::all();
        if (array_key_exists('upload', $c)) {
            return $c['upload'] === true;
        }
        $f = json_decode((string) @file_get_contents(dirname(__DIR__) . '/resources/features.json'), true);

        return is_array($f) && ($f['upload'] ?? false) === true;
    }

    /** @return list<string> origins, e.g. "https://example.com", "https://*.example.com" */
    public static function embed(): array
    {
        return array_values(array_filter((array) (self::all()['embed'] ?? []), fn ($e) => is_string($e) && preg_match('#^https://[\w*.-]+(:\d+)?$#', $e) === 1));
    }

    /** For the Content-Security-Policy: " https://a.de https://*.a.de", empty when no site may embed the viewer. */
    public static function frameAncestors(): string
    {
        return implode('', array_map(fn ($e) => " $e", self::embed()));
    }

    public static function package(): string
    {
        $p = self::all()['package'] ?? 'viewer';

        return is_string($p) && preg_match('/^[\w.-]+$/', $p) === 1 ? $p : 'viewer';
    }

    /** Main folder of the collections (Storage\LibraryFolders). */
    public static function library(): string
    {
        $p = self::all()['library'] ?? null;

        return is_string($p) && $p !== '' ? self::path($p) : dirname(__DIR__) . '/bibliothek';
    }

    public static function librarySettings(): ?string
    {
        $p = self::all()['librarySettings'] ?? null;

        return is_string($p) && $p !== '' ? self::path($p) : null;
    }

    /**
     * Writable storage (objects, libraries, caches, sessions): environment GDLWEB_STORAGE (desktop app, VS Code
     * extension: the program folder is read-only there), else server/storage.
     */
    public static function storage(): string
    {
        $env = getenv('GDLWEB_STORAGE');

        return is_string($env) && $env !== '' ? rtrim($env, '/\\') : dirname(__DIR__) . '/storage';
    }

    /**
     * Folder of the texture images (textures/<file> of the attribute table): GDLWEB_TEXTURES (desktop app: taken from
     * the installed Archicad into the app's data folder, Attributes\TextureImport), else server/public/textures.
     */
    public static function textures(): string
    {
        $env = getenv('GDLWEB_TEXTURES');

        return is_string($env) && $env !== '' ? rtrim($env, '/\\') : dirname(__DIR__) . '/public/textures';
    }

    /**
     * Folders searched for a texture image (URL textures/<file>): the textures folder, then the images that come with
     * the viewer (server/public/textures, Archicad 27 with Graphisoft's permission).
     *
     * @return list<string>
     */
    public static function textureDirs(): array
    {
        return array_values(array_unique([self::textures(), dirname(__DIR__) . '/public/textures']));
    }

    /** Path of a texture image in one of the texture folders, else null. */
    public static function textureFile(string $name): ?string
    {
        foreach (self::textureDirs() as $dir) {
            if (is_file($dir . '/' . basename($name))) {
                return $dir . '/' . basename($name);
            }
        }

        return null;
    }

    public static function librarySync(): int
    {
        $v = self::all()['librarySync'] ?? 60;

        return is_numeric($v) ? max(0, (int) $v) : 60;
    }

    /** config.json "admin": {"local": true}: admin page without password for requests from the loopback address. */
    public static function adminLocal(): bool
    {
        $a = self::all()['admin'] ?? null;

        return is_array($a) && ($a['local'] ?? false) === true;
    }

    public static function libraryWritable(): bool
    {
        return (self::all()['libraryWritable'] ?? true) !== false;
    }

    /** password_hash() of the admin password, null when none is set (admin page only from this computer). */
    public static function adminPassword(): ?string
    {
        $a = self::all()['admin'] ?? null;
        $h = is_array($a) ? ($a['password'] ?? null) : null;

        return is_string($h) && str_starts_with($h, '$') ? $h : null;
    }

    private static function path(string $p): string
    {
        if (str_starts_with($p, '~/')) {
            $p = rtrim((string) (getenv('HOME') ?: ''), '/') . substr($p, 1);
        } elseif (!str_starts_with($p, '/') && preg_match('#^[A-Za-z]:[\\\\/]#', $p) !== 1) {
            $p = dirname(self::file()) . '/' . $p;
        }

        return rtrim($p, '/');
    }
}
