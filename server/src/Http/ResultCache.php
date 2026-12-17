<?php

declare(strict_types=1);

namespace GdlWeb\Http;

use GdlWeb\Version;

/**
 * Answers of "model" / "parameters" per parameter state: the same request (object, values,
 * trigger, views) is answered from disk without running the interpreter again — most visitors of
 * a product page ask for the default values.
 *
 * The key holds a fingerprint of the objects (ObjectStore::fingerprint) and of the program code,
 * so a new import or a changed interpreter never serves an old answer. Files are gzipped JSON
 * below storage/ (outside the web root); the oldest are removed above the size limit.
 */
final class ResultCache
{
    private static ?string $code = null;

    public function __construct(private readonly string $dir, private readonly int $maxBytes = 200_000_000)
    {
    }

    /** @param array<string, mixed> $request */
    public function key(string $scope, array $request): string
    {
        return sha1(json_encode([self::code(), $scope, self::normalize($request)], JSON_PRESERVE_ZERO_FRACTION) ?: '');
    }

    /** @return array<string, mixed>|null */
    public function get(string $key): ?array
    {
        $raw = @file_get_contents($this->file($key));
        if ($raw === false) {
            return null;
        }
        $json = @gzdecode($raw);
        $data = $json === false ? null : json_decode($json, true);

        return is_array($data) ? $data : null;
    }

    /** @param array<string, mixed> $payload */
    public function put(string $key, array $payload): void
    {
        $file = $this->file($key);
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return; // no cache is no error
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if ($json === false) {
            return;
        }
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, gzencode($json, 3)) !== false) {
            @rename($tmp, $file);
        }
        if (random_int(1, 50) === 1) {
            $this->prune();
        }
    }

    /** Remove the oldest answers until the cache is below 80 % of its limit. */
    public function prune(): void
    {
        $files = [];
        $total = 0;
        foreach (glob($this->dir . '/*/*.json.gz') ?: [] as $f) {
            $size = (int) @filesize($f);
            $files[] = [$f, (int) @filemtime($f), $size];
            $total += $size;
        }
        if ($total <= $this->maxBytes) {
            return;
        }
        usort($files, fn ($a, $b) => $a[1] <=> $b[1]);
        foreach ($files as [$f, , $size]) {
            if ($total <= $this->maxBytes * 0.8) {
                break;
            }
            @unlink($f);
            $total -= $size;
        }
    }

    private function file(string $key): string
    {
        return $this->dir . '/' . substr($key, 0, 2) . '/' . $key . '.json.gz';
    }

    /** Fingerprint of the program: version, interpreter sources, resources, attribute tables. */
    private static function code(): string
    {
        if (self::$code === null) {
            $server = dirname(__DIR__, 2);
            $max = 0;
            foreach (["$server/src", "$server/resources", "$server/storage/attributes"] as $dir) {
                if (!is_dir($dir)) {
                    continue;
                }
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) {
                    $max = max($max, (int) $f->getMTime());
                }
            }
            // texture images added later (desktop app: taken from Archicad) change the answers: the folder's time counts
            $stamp = [];
            foreach (\GdlWeb\Settings::textureDirs() as $textures) {
                $stamp[] = is_dir($textures) ? (int) filemtime($textures) . '/' . count(scandir($textures) ?: []) : 0;
            }
            self::$code = Version::VERSION . ':' . $max . ':' . implode(':', $stamp);
        }

        return self::$code;
    }

    /** Same request in another key order → same key. */
    private static function normalize(mixed $v): mixed
    {
        if (!is_array($v)) {
            return $v;
        }
        if (!array_is_list($v)) {
            ksort($v, SORT_STRING);
        }

        return array_map(self::normalize(...), $v);
    }
}
