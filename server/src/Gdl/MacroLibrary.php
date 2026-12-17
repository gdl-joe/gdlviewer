<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

use GdlWeb\Gdl\Geometry\Symbol2D;
use GdlWeb\Storage\ObjectStore;

/**
 * Library parts that CALL can reach: GSM name → folder with the script files
 * (same layout as 02_source/<object> and storage/objects/<id>).
 *
 * Lookup is exact first; a match that differs only in upper/lower case is used too,
 * but reported (Archicad's behaviour there is not measured yet).
 */
final class MacroLibrary
{
    /** @var array<string, string> lower-case name → original name */
    private array $lower = [];

    /** @var array<string, ParameterSet> */
    private array $params = [];

    /** @var array<string, string> */
    private array $scripts = [];

    /**
     * @param array<string, string> $dirs GSM name (without extension) → folder
     * @param array<string, string> $texts lower-case file name → stored text file of the library (ObjectStore::importLibraryTexts)
     */
    public function __construct(private readonly array $dirs, private readonly array $texts = [])
    {
        foreach (array_keys($dirs) as $name) {
            $this->lower[mb_strtolower((string) $name)] ??= (string) $name;
        }
    }

    public static function empty(): self
    {
        return new self([]);
    }

    /** @return array{name: string, exact: bool}|null */
    public function find(string $name): ?array
    {
        $name = (string) preg_replace('/\.(gsm|gdl|ism)$/i', '', trim($name));
        if (isset($this->dirs[$name])) {
            return ['name' => $name, 'exact' => true];
        }
        $hit = $this->lower[mb_strtolower($name)] ?? null;

        return $hit === null ? null : ['name' => $hit, 'exact' => false];
    }

    public function script(string $name, string $type): string
    {
        $file = $this->dirs[$name] . '/' . ObjectStore::SCRIPT_FILES[$type];

        return $this->scripts[$file] ??= is_file($file) ? (string) file_get_contents($file) : '';
    }

    public function parameters(string $name): ParameterSet
    {
        $file = $this->dirs[$name] . '/' . ObjectStore::PARAMETERS_FILE;

        return $this->params[$name] ??= is_file($file) ? ParameterSet::fromXml((string) file_get_contents($file)) : ParameterSet::empty();
    }

    /**
     * Drawn 2D symbol of a library part (FRAGMENT2, parts without 2D script): stored next to the scripts; the live
     * preview reads 02_source, there it is the <Drawing> of <project>/05_library_xml/<name>/<name>.xml.
     *
     * @return list<array<string, mixed>> see Geometry\Symbol2D::load
     */
    public function symbol(string $name): array
    {
        $dir = $this->dirs[$name] ?? null;
        if ($dir === null) {
            return [];
        }
        if (is_file("$dir/" . Symbol2D::FILE)) {
            return Symbol2D::load("$dir/" . Symbol2D::FILE);
        }
        $project = preg_replace('#/02_source/.*$#', '', $dir);
        $xml = "$project/05_library_xml/$name/$name.xml";

        return $project !== $dir && is_file($xml) ? Symbol2D::load($xml) : [];
    }

    /**
     * Content of a text file of the library (OPEN … LIBRARY): only the file name counts, never a path.
     */
    public function text(string $name): ?string
    {
        $base = mb_strtolower(basename(str_replace(['\\', ':'], '/', trim($name))));
        $file = $this->texts[$base] ?? null;

        return $file !== null && is_file($file) ? (string) file_get_contents($file) : null;
    }
}
