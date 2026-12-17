<?php

declare(strict_types=1);

namespace GdlWeb\Service;

use GdlWeb\Attributes\AttributeTable;

/**
 * Wall build-ups the viewer offers around doors and windows (resources/wall-presets.json,
 * 2026-10-08: a few favourites, no free configuration). A preset becomes a short GDL block that runs
 * after resources/context.gdl and replaces the wall globals: WALL_SKINS_NUMBER, WALL_SKINS_PARAMS
 * (19 columns, Reference 28; values from the building materials of the attribute table, the other
 * columns as in context.gdl), WALL_SKINS_BMAT_NAMES, WALL_THICKNESS, WALL_COMPS_NAME.
 */
final class WallPresets
{
    private const string FILE = __DIR__ . '/../../resources/wall-presets.json';

    /** @return list<array{id: string, name: string, layers: list<array{bm: string, d: float, core?: bool}>}> */
    public static function all(): array
    {
        $data = json_decode((string) file_get_contents(self::FILE), true);

        return is_array($data['presets'] ?? null) ? $data['presets'] : [];
    }

    /** @return list<array{id: string, name: string, thickness: float}> for the selection in the viewer */
    public static function choices(): array
    {
        return array_map(fn (array $p): array => ['id' => $p['id'], 'name' => $p['name'],
            'thickness' => round(array_sum(array_column($p['layers'], 'd')), 4)], self::all());
    }

    /** @return array{id: string, name: string, layers: list<array{bm: string, d: float, core?: bool}>}|null */
    public static function find(string $id): ?array
    {
        foreach (self::all() as $p) {
            if ($p['id'] === $id) {
                return $p;
            }
        }
        return null;
    }

    /** GDL that sets the wall globals of a preset (empty for an unknown id: context.gdl stays as it is). */
    public static function contextGdl(string $id, AttributeTable $attributes): string
    {
        $p = self::find($id);
        if ($p === null || $p['layers'] === []) {
            return '';
        }
        $n = count($p['layers']);
        $q = fn (string $s): string => '"' . str_replace('"', "'", $s) . '"';
        $num = fn (float $v): string => rtrim(rtrim(sprintf('%.6F', $v), '0'), '.');
        $out = ["! wall preset {$p['id']} (WallPresets)", 'WALL_COMPS_NAME = ' . $q($p['name']), "WALL_SKINS_NUMBER = $n",
            "DIM WALL_SKINS_PARAMS[$n][19]", "DIM WALL_SKINS_BMAT_NAMES[$n][1]"];
        $total = 0.0;
        foreach ($p['layers'] as $i => $layer) {
            $k = $i + 1;
            $bmIndex = $attributes->indexOf('BUILDING_MATERIAL', $layer['bm']) ?? 0;
            $bm = $bmIndex > 0 ? ($attributes->buildingMaterial($bmIndex) ?? []) : [];
            $d = (float) $layer['d'];
            $total += $d;
            // columns: fill, thickness, (old contour pen), fill pen, background pen, core status,
            // upper line pen/type, lower line pen/type, end face pen, fill orientation, skin type,
            // end face line type, finish, oriented fill, trapezoid, building material, surface
            $row = [(float) ($bm['cutFill'] ?? 1), $d, 1, (float) ($bm['cutFillPen'] ?? 1), (float) ($bm['cutFillBackgroundPen'] ?? 0),
                !empty($layer['core']) ? 3 : 0, 1, 1, 1, 1, 1, 0, 0, 1, 0, 0, 0, (float) $bmIndex, (float) ($bm['surface'] ?? 0)];
            foreach ($row as $c => $v) {
                $out[] = "WALL_SKINS_PARAMS[$k][" . ($c + 1) . '] = ' . $num((float) $v);
            }
            $out[] = "WALL_SKINS_BMAT_NAMES[$k][1] = " . $q($layer['bm']);
        }
        $out[] = 'WALL_THICKNESS = ' . $num($total);
        // legacy short name, a copy made in context.gdl (C_ = WALL_THICKNESS) — a window object cuts its niches C_ deep
        $out[] = 'C_ = WALL_THICKNESS';

        return implode("\n", $out) . "\n";
    }
}
