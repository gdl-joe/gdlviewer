<?php

declare(strict_types=1);

namespace GdlWeb\Http;

/**
 * Simple per-client limit for the computing actions (fixed one-minute window, one small file per
 * client and minute). Client addresses are stored only as salted hashes and the files of past
 * minutes are removed on the way.
 */
final class RateLimiter
{
    public function __construct(
        private readonly string $dir,
        private readonly int $perMinute = 120,
        private readonly string $salt = 'gdl-web-viewer',
    ) {
    }

    /** true if the request may proceed */
    public function allow(string $client, ?int $now = null): bool
    {
        $now ??= time();
        $minute = intdiv($now, 60);
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            return true; // no storage: do not block the viewer
        }
        $file = sprintf('%s/%d-%s', $this->dir, $minute, substr(hash('sha256', $this->salt . $client), 0, 24));
        $count = (int) @file_get_contents($file) + 1;
        @file_put_contents($file, (string) $count, LOCK_EX);
        if (random_int(1, 50) === 1) {
            $this->cleanup($minute);
        }

        return $count <= $this->perMinute;
    }

    private function cleanup(int $minute): void
    {
        foreach (glob($this->dir . '/*-*') ?: [] as $f) {
            if ((int) basename($f) < $minute) {
                @unlink($f);
            }
        }
    }
}
