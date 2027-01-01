<?php

declare(strict_types=1);

namespace GdlWeb\Dev;

/**
 * Which object the local live preview shows: an explicit object folder below one of the dev roots,
 * "auto" = the object whose sources were saved last, or a project folder = the same within it. Saving a macro (not placeable) keeps the
 * current object of the same project and only recalculates it.
 *
 * Project of an object: the folder above its 02_source; without 02_source the dev root it lies in (the folder
 * shared for the preview) — all objects below that root form its library.
 */
final class DevSource
{
    /** @var list<string> */
    private readonly array $roots;

    /**
     * @param string|list<string> $root one folder, or several (GDLWEB_DEV_ROOT: separated like PATH, ":" / ";")
     */
    public function __construct(string|array $root, private readonly string $cache)
    {
        $this->roots = array_map(DevStore::slash(...), array_values(array_filter(is_array($root) ? $root : explode(PATH_SEPARATOR, $root), fn (string $r) => $r !== '')));
    }

    /**
     * @return array{store: DevStore, id: string, dir: string, project: string, stamp: int}|null
     */
    public function open(string $src, ?string $current = null): ?array
    {
        $project = $src !== 'auto' ? $this->projectFolder($src) : null;
        $dir = $src === 'auto' ? $this->newest($current) : ($project !== null ? $this->newest($current, $project) : $this->inside($src));
        if ($dir === null) {
            return null;
        }
        $project = $this->projectOf($dir);
        if ($project === null) {
            return null;
        }
        $store = new DevStore($project, $this->cache . '/' . substr(md5($project), 0, 12));
        $id = $store->idOf($dir);
        if ($id === null) {
            return null;
        }

        return ['store' => $store, 'id' => $id, 'dir' => $dir, 'project' => $project, 'stamp' => $this->stamp($project)];
    }

    /** Object folder below a dev root (source or HSF layout), else null (no access outside the roots). */
    public function inside(string $dir): ?string
    {
        $real = $this->below($dir);

        return $real !== null && DevStore::isObjectDir($real) ? $real : null;
    }

    /** Real path of a folder below one of the roots ("/" only, see DevStore::slash), else null. */
    private function below(string $dir): ?string
    {
        $real = self::real($dir);
        if ($real === null) {
            return null;
        }
        foreach ($this->roots as $r) {
            $root = self::real($r);
            if ($root !== null && str_starts_with($real, rtrim($root, '/') . '/')) {
                return $real;
            }
        }

        return null;
    }

    /** realpath with "/" only (Windows answers with "\\"), null when missing. */
    private static function real(string $path): ?string
    {
        $real = realpath($path);

        return $real === false ? null : DevStore::slash($real);
    }

    /** Newest saved source of a project — the preview recalculates when it changes. */
    public function stamp(string $project): int
    {
        $max = 0;
        foreach (DevStore::objectDirs($project) as $dir) {
            $max = max($max, DevStore::newestChange($dir));
        }

        return $max;
    }

    /** A project folder (<name>.project) below a root: "auto" within this project only. */
    private function projectFolder(string $dir): ?string
    {
        $real = $this->below($dir);

        return $real !== null && is_dir("$real/02_source") ? $real : null;
    }

    private function newest(?string $current, ?string $project = null): ?string
    {
        $best = null;
        $bestTime = 0;
        // "auto" over all roots: the projects with 02_source only (a whole shared folder is not searched each time)
        $projects = $project !== null ? [$project] : array_values(array_filter(
            array_map(DevStore::slash(...), array_merge(...array_map(fn (string $r) => glob("$r/*", GLOB_ONLYDIR) ?: [], $this->roots))),
            fn (string $p) => is_dir("$p/02_source"),
        ));
        foreach ($projects as $p) {
            foreach (DevStore::objectDirs($p) as $dir) {
                $t = DevStore::newestChange($dir);
                if ($t > $bestTime) {
                    $bestTime = $t;
                    $best = $dir;
                }
            }
        }
        if ($best === null) {
            return null;
        }
        $best = (string) self::real($best);
        $current = $current !== null ? $this->inside($current) : null;
        // a macro was saved: stay on the object that is shown, as long as it is in the same project
        if ($current !== null && $current !== $best && $this->projectOf($current) === $this->projectOf($best) && !$this->placeable($best)) {
            return $current;
        }

        return $best;
    }

    private function placeable(string $dir): bool
    {
        $project = (string) $this->projectOf($dir);
        $gsm = basename($dir);
        $xml = DevStore::isHsf($dir) ? "$dir/libpartdata.xml" : "$project/05_library_xml/$gsm/$gsm.xml";
        $head = is_file($xml) ? (string) file_get_contents($xml, length: 4096) : '';
        if (preg_match('#IsPlaceable(?:="|>\s*)(true|false)#', $head, $m) === 1) {
            return $m[1] === 'true';
        }

        return preg_match('#/makros?/#i', $dir) !== 1;
    }

    private function projectOf(string $dir): ?string
    {
        $dir = DevStore::slash($dir);
        $pos = strpos($dir, '/02_source/');
        if ($pos !== false) {
            return substr($dir, 0, $pos);
        }
        // the innermost root that holds the folder
        $best = null;
        foreach ($this->roots as $r) {
            $root = self::real($r);
            if ($root !== null && str_starts_with($dir, rtrim($root, '/') . '/') && strlen($root) > strlen((string) $best)) {
                $best = $root;
            }
        }

        return $best;
    }
}
