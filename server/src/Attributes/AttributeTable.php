<?php

declare(strict_types=1);

namespace GdlWeb\Attributes;

use RuntimeException;

/**
 * Archicad attributes (from AttributeImporter) for one project template.
 */
final class AttributeTable
{
    /** @var array<string, array<string, int>> kind → lower-case name → index */
    private array $byName = [];

    /** @param array<string, mixed> $data */
    public function __construct(private readonly array $data)
    {
        foreach (['materials', 'buildingMaterials', 'fills', 'lineTypes', 'profiles'] as $kind) {
            foreach ($data[$kind] ?? [] as $idx => $a) {
                $this->byName[$kind][mb_strtolower($a['name'])] ??= (int) $idx;
            }
        }
    }

    public static function load(string $file): self
    {
        if (!is_file($file)) {
            throw new RuntimeException("Attributtabelle fehlt: $file");
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) {
            throw new RuntimeException("Attributtabelle ungültig: $file");
        }
        // only images that exist in a texture folder (Settings::textureDirs, URL textures/<file>) are referenced
        foreach ($data['materials'] ?? [] as $i => $m) {
            if (isset($m['texture']['file']) && \GdlWeb\Settings::textureFile((string) $m['texture']['file']) === null) {
                unset($data['materials'][$i]['texture']['file']);
            }
        }

        return new self($data);
    }

    /**
     * The table with the attributes a script defined (RunResult::$defined, Gdl\InlineAttributes) laid over
     * it: negative indices, and their names win over project attributes of the same name.
     *
     * @param array<string, array<string, array<string, mixed>>> $defined
     */
    public function withLocal(array $defined): self
    {
        if ($defined === []) {
            return $this;
        }
        $data = $this->data;
        $textures = [];
        foreach ($defined['textures'] ?? [] as $t) {
            $textures[$t['idx']] = $t;
        }
        foreach ($defined['materials'] ?? [] as $m) {
            $tex = $textures[$m['textureRef'] ?? 0] ?? null;
            $data['materials'][$m['idx']] = [
                'name' => $m['name'], 'color' => $m['color'], 'transparency' => $m['transparency'],
                'texture' => $tex !== null ? ['image' => $tex['image'], 'size' => $tex['size'], 'rotation' => $tex['rotation']] : ($m['texture'] ?? null),
            ];
        }
        foreach ($defined['fills'] ?? [] as $f) {
            $data['fills'][$f['idx']] = ['name' => $f['name'], 'type' => $f['type'], 'pattern' => $f['pattern']];
        }
        foreach ($defined['lineTypes'] ?? [] as $l) {
            $data['lineTypes'][$l['idx']] = ['name' => $l['name'], 'kind' => $l['kind'], 'period' => $l['period'], 'height' => $l['height'], 'items' => $l['items']];
        }
        $table = new self($data);
        foreach (['materials', 'fills', 'lineTypes'] as $kind) {
            foreach ($defined[$kind] ?? [] as $a) {
                $table->byName[$kind][mb_strtolower($a['name'])] = (int) $a['idx'];
            }
        }

        return $table;
    }

    /**
     * Line types a script defined, for the browser (it knows the project's from the catalogue).
     *
     * @return list<array<string, mixed>>
     */
    public static function localLineTypes(array $defined): array
    {
        return array_values(array_map(fn ($l) => ['idx' => $l['idx'], 'name' => $l['name'], 'kind' => $l['kind'], 'period' => $l['period'],
            'height' => $l['height'], 'items' => $l['items']], $defined['lineTypes'] ?? []));
    }

    public static function empty(): self
    {
        return new self(['materials' => [], 'buildingMaterials' => [], 'penTables' => [], 'activePenTable' => '']);
    }

    /** @return array<string, mixed>|null */
    public function material(int $idx): ?array
    {
        return $this->data['materials'][$idx] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function buildingMaterial(int $idx): ?array
    {
        return $this->data['buildingMaterials'][$idx] ?? null;
    }

    /** @return array<string, mixed>|null profile with its components (AttributeImporter::profileComponents) */
    public function profile(int $idx): ?array
    {
        return $this->data['profiles'][$idx] ?? null;
    }

    /** @return array{color: array, width: float}|null pen of the active pen table */
    public function pen(int $idx): ?array
    {
        return $this->data['penTables'][$this->data['activePenTable']][$idx] ?? null;
    }

    /** IND(kind, "name") — kinds: MATERIAL, BUILDING_MATERIAL, FILL, LINE_TYPE, PROFILE */
    public function indexOf(string $gdlKind, string $name): ?int
    {
        $kind = match (strtoupper($gdlKind)) {
            'MATERIAL' => 'materials',
            'BUILDING_MATERIAL' => 'buildingMaterials',
            'FILL' => 'fills',
            'LINE_TYPE' => 'lineTypes',
            'PROFILE' => 'profiles',
            default => null,
        };

        return $kind === null ? null : ($this->byName[$kind][mb_strtolower($name)] ?? null);
    }

    /**
     * Catalogue for attribute pickers in the dialog: names and colours only.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function catalogue(): array
    {
        $out = ['materials' => [], 'buildingMaterials' => [], 'pens' => [], 'fills' => [], 'lineTypes' => [], 'profiles' => []];
        foreach ($this->data['materials'] ?? [] as $i => $m) {
            $out['materials'][] = ['idx' => (int) $i, 'name' => $m['name'], 'color' => $m['color'], 'texture' => $m['texture']['file'] ?? null];
        }
        foreach ($this->data['buildingMaterials'] ?? [] as $i => $b) {
            $s = $this->material((int) $b['surface']);
            $out['buildingMaterials'][] = [
                'idx' => (int) $i,
                'name' => $b['name'],
                'id' => $b['id'] ?? '',
                'surface' => $s['name'] ?? '',
                'color' => $s['color'] ?? [0.75, 0.75, 0.75],
                'texture' => $s['texture']['file'] ?? null,
                'fill' => $this->data['fills'][$b['cutFill']]['pattern'] ?? null,
            ];
        }
        foreach ($this->data['penTables'][$this->data['activePenTable']] ?? [] as $i => $p) {
            $out['pens'][] = ['idx' => (int) $i, 'color' => $p['color'], 'width' => $p['width']];
        }
        foreach ($this->data['fills'] ?? [] as $i => $f) {
            $out['fills'][] = ['idx' => (int) $i, 'name' => $f['name'], 'pattern' => $f['pattern'] ?? null, 'type' => $f['type'] ?? ''];
        }
        foreach ($this->data['lineTypes'] ?? [] as $i => $l) {
            $out['lineTypes'][] = ['idx' => (int) $i, 'name' => $l['name'], 'kind' => $l['kind'] ?? '', 'period' => $l['period'] ?? 0, 'height' => $l['height'] ?? 0, 'items' => $l['items'] ?? []];
        }
        foreach ($this->data['profiles'] ?? [] as $i => $p) {
            // shape for the small preview beside the name: contours and the colour of each component
            $parts = array_map(function (array $c): array {
                $bm = $this->buildingMaterial((int) $c['bmat']);
                $s = $this->material($c['surface'] > 0 ? (int) $c['surface'] : (int) ($bm['surface'] ?? 0));
                return ['contours' => $c['contours'], 'color' => $s['color'] ?? [0.75, 0.75, 0.75]];
            }, $p['components'] ?? []);
            $out['profiles'][] = ['idx' => (int) $i, 'name' => $p['name'], 'parts' => $parts];
        }

        return $out;
    }

    public function fillPattern(int $idx): ?string
    {
        return $this->data['fills'][$idx]['pattern'] ?? null;
    }

    /** Fill kind as in the attribute file: VectorFill, SolidFill, LinearGradientFill, RadialGradientFill … */
    public function fillType(int $idx): ?string
    {
        return $this->data['fills'][$idx]['type'] ?? null;
    }

    public function name(string $kind, int $idx): ?string
    {
        return $this->data[$kind][$idx]['name'] ?? null;
    }
}
