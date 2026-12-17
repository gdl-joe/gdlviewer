<?php

declare(strict_types=1);

namespace GdlWeb\Attributes;

use GdlWeb\Gdl\RequestHandler;

/**
 * REQUEST answers from the Archicad attribute table (selfGDL REQUEST pages);
 * everything else is delegated to the fallback handler.
 */
final class AttributeRequests implements RequestHandler
{
    public function __construct(private readonly AttributeTable $attributes, private readonly ?RequestHandler $fallback = null)
    {
    }

    public function request(string $name, array $inputs, int $outputCount): ?array
    {
        $in = $inputs[0] ?? null;

        // REQ("Red_of_pen 93"), REQ("Green_of_material Glas"): number or name inside the text (selfGDL REQ)
        if (preg_match('/^(RED|GREEN|BLUE)_OF_(PEN|MATERIAL)\s+(.+)$/', $name, $m) === 1) {
            $c = ['RED' => 0, 'GREEN' => 1, 'BLUE' => 2][$m[1]];
            if ($m[2] === 'PEN') {
                $p = ctype_digit(trim($m[3])) ? $this->attributes->pen((int) $m[3]) : null;
                return $p === null ? null : [1.0, [(float) $p['color'][$c]]];
            }
            $idx = $this->attributes->indexOf('MATERIAL', trim($m[3]));
            $mat = $idx === null ? null : $this->attributes->material($idx);
            return $mat === null ? null : [1.0, [(float) $mat['color'][$c]]];
        }

        switch ($name) {
            case 'RGB_OF_MATERIAL':
                // always returns 3; unknown material → -1, -1, -1
                $idx = is_string($in) ? $this->attributes->indexOf('MATERIAL', $in) : (int) $in;
                $m = $idx === null ? null : $this->attributes->material($idx);
                return [3.0, $m === null ? [-1.0, -1.0, -1.0] : $m['color']];
            case 'NAME_OF_MATERIAL':
                return $this->name('materials', $in);
            case 'NAME_OF_BUILDING_MATERIAL':
                return $this->name('buildingMaterials', $in);
            case 'BUILDING_MATERIAL_INFO':
                // REQUEST{2}("Building_Material_info", name or index, field, values …) — Reference 28;
                // fields as used in real objects
                $idx = is_string($in) ? $this->attributes->indexOf('BUILDING_MATERIAL', $in) : (int) $in;
                $bm = $idx === null ? null : $this->attributes->buildingMaterial($idx);
                if ($bm === null) {
                    return [0.0, []];
                }
                $values = match (strtolower((string) ($inputs[1] ?? ''))) {
                    'gs_bmat_surface' => [(float) $bm['surface']],
                    'gs_bmat_name' => [(string) $bm['name']],
                    'gs_bmat_id' => [(string) ($bm['id'] ?? '')],
                    'gs_bmat_cutfill_properties' => [(float) $bm['cutFill'], (float) $bm['cutFillPen'], (float) $bm['cutFillBackgroundPen']],
                    default => null,
                };
                return $values === null ? null : [(float) count($values), $values];
            case 'MATERIAL_INFO':
                return $this->materialInfo($in, strtolower((string) ($inputs[1] ?? '')));
            case 'PROFILE_COMPONENTS':
            case 'PROFILE_DEFAULT_GEOMETRY':
            case 'PROFILE_DEFAULT_BOUNDINGBOX':
            case 'PROFILE_COMPONENT_INFO':
                return $this->profile($name, $inputs);
            case 'NAME_OF_FILL':
                return $this->name('fills', $in);
            case 'NAME_OF_LINE_TYPE':
                return $this->name('lineTypes', $in);
            case 'RGB_OF_PEN':
                // always returns 3; undefined pen → 1, 1, 1
                $p = is_numeric($in) ? $this->attributes->pen((int) $in) : null;
                return [3.0, $p === null ? [1.0, 1.0, 1.0] : $p['color']];
            case 'PEN_OF_RGB':
                return $this->penOfRgb((string) $in);
        }

        return $this->fallback?->request($name, $inputs, $outputCount);
    }

    /**
     * Profile requests (Reference 28, AC 21+) from the profiles of the attribute export; the return value is the
     * number of values, 0 for an unknown profile or component.
     */
    private function profile(string $name, array $inputs): array
    {
        $in = $inputs[0] ?? null;
        $idx = is_string($in) && !is_numeric($in) ? $this->attributes->indexOf('PROFILE', $in) : (int) $in;
        $p = $idx === null ? null : $this->attributes->profile($idx);
        $components = $p['components'] ?? [];
        if ($p === null || $components === []) {
            return [0.0, []];
        }
        $values = [];
        switch ($name) {
            case 'PROFILE_COMPONENTS':
                $values = [(float) count($components), ...array_map(fn ($c) => (float) $c['type'], $components)];
                break;
            case 'PROFILE_DEFAULT_BOUNDINGBOX':
                $values = ProfileGeometry::boundingBox($p) ?? [];
                break;
            case 'PROFILE_DEFAULT_GEOMETRY':
                $nodes = array_map(fn ($c) => ProfileGeometry::nodes($c), $components);
                $values = array_map(fn ($n) => (float) count($n), $nodes);
                foreach ($nodes as $list) {
                    foreach ($list as $node) {
                        array_push($values, (float) $node[0], (float) $node[1], (float) $node[2], (float) $node[3], (float) $node[4]);
                    }
                }
                break;
            case 'PROFILE_COMPONENT_INFO':
                $c = $components[(int) ($inputs[1] ?? 0) - 1] ?? null;
                if ($c === null) {
                    return [0.0, []];
                }
                $bm = $this->attributes->buildingMaterial((int) $c['bmat']);
                $surface = (float) ($c['surface'] > 0 ? $c['surface'] : ($bm['surface'] ?? 0));
                // per edge: one value per node of the component as PROFILE_DEFAULT_GEOMETRY returns it
                $perEdge = fn (float $v): array => array_fill(0, count(ProfileGeometry::nodes($c)), $v);
                $values = match (strtolower((string) ($inputs[2] ?? ''))) {
                    'gs_profile_bmat' => [(float) $c['bmat']],
                    'gs_profile_surface' => [$surface],
                    'gs_profile_showoutline' => [(float) $c['showOutline']],
                    'gs_profile_outlinetype' => [(float) $c['lineType']],
                    'gs_profile_outlinepen' => [(float) $c['pen']],
                    'gs_profile_comp_surfaces' => $perEdge($surface),
                    'gs_profile_comp_pens' => $perEdge((float) $c['pen']),
                    'gs_profile_comp_linetypes' => $perEdge((float) $c['lineType']),
                    default => [],
                };
                break;
        }

        return [(float) count($values), $values];
    }

    /**
     * REQUEST{2}("Material_info", name or index, key, values …) — selfGDL: return value = number of values, 0 for an
     * unknown material. Percent values of the attribute table → 0…1 (shininess 0…100 stays). Keys the table does
     * not hold (specular/emission colour, fill) stay unanswered → warning.
     *
     * @return array{0: float, 1: list<float|string>}|null
     */
    private function materialInfo(mixed $in, string $key): ?array
    {
        $idx = is_string($in) && !is_numeric($in) ? $this->attributes->indexOf('MATERIAL', $in) : (int) $in;
        $m = $idx === null ? null : $this->attributes->material($idx);
        if ($m === null) {
            return [0.0, []];
        }
        $tex = $m['texture'] ?? null;
        $values = match ($key) {
            'gs_mat_surface_rgb' => array_map('floatval', $m['color']),
            'gs_mat_transparent' => [(float) ($m['transparency'] ?? 0) / 100],
            'gs_mat_ambient' => [(float) ($m['ambient'] ?? 0) / 100],
            'gs_mat_diffuse' => [(float) ($m['diffuse'] ?? 0) / 100],
            'gs_mat_specular' => [(float) ($m['specular'] ?? 0) / 100],
            'gs_mat_shining' => [(float) ($m['shine'] ?? 0)],
            // name, width, height, mask, angle; ASSUMPTION: mask 0 (not in the attribute export)
            'gs_mat_texture' => $tex === null ? [] : [(string) $tex['name'], (float) $tex['size'][0], (float) $tex['size'][1], 0.0, (float) ($tex['rotation'] ?? 0)],
            default => null,
        };

        return $values === null ? null : [(float) count($values), $values];
    }

    /** NAME_OF_…(index, name): returns 0 when the index is unknown. */
    private function name(string $kind, mixed $idx): array
    {
        $name = is_numeric($idx) ? $this->attributes->name($kind, (int) $idx) : null;

        return $name === null ? [0.0, ['']] : [1.0, [$name]];
    }

    /** PEN_OF_RGB("r g b", pen): the most similar pen of the active pen table. */
    private function penOfRgb(string $rgb): array
    {
        $want = array_map('floatval', preg_split('/\s+/', trim($rgb)) ?: []);
        if (count($want) !== 3) {
            return [0.0, [0.0]];
        }
        $best = 0;
        $bestD = INF;
        for ($i = 1; $i <= 255; $i++) {
            $p = $this->attributes->pen($i);
            if ($p === null) {
                continue;
            }
            $d = ($p['color'][0] - $want[0]) ** 2 + ($p['color'][1] - $want[1]) ** 2 + ($p['color'][2] - $want[2]) ** 2;
            if ($d < $bestD) {
                [$best, $bestD] = [$i, $d];
            }
        }

        return [1.0, [(float) $best]];
    }
}
