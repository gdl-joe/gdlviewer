<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

use GdlWeb\Attributes\AttributeTable;

/**
 * Attributes defined in a script (DEFINE MATERIAL, TEXTURE, FILL …, LINE_TYPE …). Reference 28 IND:
 * "The result is negative for inline definitions" — each kind counts -1, -2 … in the order of
 * definition; a name defined again keeps its index and takes the new values. Stored per run in
 * RunResult::$defined (kind → upper-case name → definition) and laid over the project attributes
 * by AttributeTable::withLocal() when the scene is built.
 */
final class InlineAttributes
{
    /** Kind in the table (AttributeTable data keys) per DEFINE keyword. */
    public const array TABLE_KIND = ['MATERIAL' => 'materials', 'TEXTURE' => 'textures', 'LINE_TYPE' => 'lineTypes', 'SYMBOL_LINE' => 'lineTypes',
        'FILL' => 'fills', 'FILLA' => 'fills', 'SYMBOL_FILL' => 'fills', 'EMPTY_FILL' => 'fills', 'SOLID_FILL' => 'fills',
        'LINEAR_GRADIENT_FILL' => 'fills', 'RADIAL_GRADIENT_FILL' => 'fills', 'TRANSLUCENT_FILL' => 'fills', 'IMAGE_FILL' => 'fills'];

    /**
     * Surface transparency (%) of the simple glass types 5/15/25. Archicad 27 shows type 5 see-through in the 3D
     * window although MATERIAL_INFO reports 0; about 90 % ESTIMATED from the pixels of that picture (run 7b,
     * reference/BEFUNDE.md). The other simple types are opaque.
     */
    private const float GLASS_TRANSPARENCY = 90.0;

    /**
     * Store one definition; returns its index (negative).
     *
     * @param array<string, array<string, array<string, mixed>>> $defined RunResult::$defined
     * @param list<mixed> $a evaluated values after the name
     * @param array<string, mixed> $params BASED_ON / SYMBOL_FILL parameters (upper-case name → value)
     */
    public static function define(array &$defined, string $keyword, string $name, array $a, array $params, ?string $basedOn, ?AttributeTable $table): int
    {
        $kind = self::TABLE_KIND[$keyword];
        $def = match ($kind) {
            'materials' => $basedOn !== null ? self::basedOn($defined, $basedOn, $params, $table) : self::material($a),
            'textures' => self::texture($a),
            'lineTypes' => self::lineType($keyword, $a),
            default => self::fill($keyword, $a),
        };
        $key = mb_strtoupper($name);
        $idx = $defined[$kind][$key]['idx'] ?? -(count($defined[$kind] ?? []) + 1);
        $defined[$kind][$key] = ['idx' => $idx, 'name' => $name] + $def;

        return $idx;
    }

    /** Index of an inline definition (IND), null if the name is not defined in the script. */
    public static function index(array $defined, string $gdlKind, string $name): ?int
    {
        $kind = self::TABLE_KIND[strtoupper($gdlKind)] ?? null;

        return $kind === null ? null : ($defined[$kind][mb_strtoupper($name)]['idx'] ?? null);
    }

    /**
     * DEFINE MATERIAL name type, r, g, b [, …]: type = 10 × tier + base. Base 0 general (13 more values),
     * 1 simple (6 more), 2 matt, 3 metal, 4 plastic, 5 glass, 6 glossy, 7 constant (no more values);
     * tier 1 adds fill_index, tier 2 fill_index, fillcolor_index, texture_index (selfGDL DEFINE MATERIAL).
     */
    private static function material(array $a): array
    {
        $n = fn (int $i): float => is_numeric($a[$i] ?? null) ? (float) $a[$i] : 0.0;
        $type = (int) $n(0);
        [$tier, $base] = [intdiv($type, 10), $type % 10];
        $extra = match ($base) {
            0 => 13,
            1 => 6,
            default => 0,
        };
        $transparency = match ($base) {
            0, 1 => round(max(0.0, min(1.0, $n(7))) * 100, 2),
            5 => self::GLASS_TRANSPARENCY,
            default => 0.0,
        };

        // reflection for the viewer, in the units of the attribute table (specular 0–100, shine 0–10000): general and
        // simple types carry ambient, diffuse, specular, transparent, shining (0–100) after r, g, b;
        // ASSUMPTION: the predefined types (metal, plastic, glass, glossy) with typical values — not measured
        [$diffuse, $specular, $shine] = match ($base) {
            0, 1 => [self::unit($n(5)) * 100, self::unit($n(6)) * 100, max(0.0, min(100.0, $n(8))) * 100],
            3 => [30.0, 95.0, 6000.0],
            4 => [70.0, 35.0, 3000.0],
            5 => [60.0, 100.0, 8000.0],
            6 => [70.0, 60.0, 5000.0],
            default => [70.0, 0.0, 0.0],
        };

        return [
            'color' => [self::unit($n(1)), self::unit($n(2)), self::unit($n(3))],
            'transparency' => $transparency,
            'diffuse' => $diffuse,
            'specular' => $specular,
            'shine' => $shine,
            'fill' => $tier >= 1 ? (int) $n(4 + $extra) : 0,
            'textureRef' => $tier >= 2 ? (int) $n(6 + $extra) : 0,
        ];
    }

    /**
     * DEFINE MATERIAL name BASED_ON orig PARAMETERS gs_mat_… = value: the original (inline or project)
     * with the given values replaced; unknown names are left alone.
     */
    private static function basedOn(array $defined, string $orig, array $params, ?AttributeTable $table): array
    {
        $src = $defined['materials'][mb_strtoupper($orig)] ?? null;
        if ($src === null && $table !== null && ($i = $table->indexOf('MATERIAL', $orig)) !== null) {
            $m = $table->material($i) ?? [];
            $src = ['color' => $m['color'] ?? [0.75, 0.75, 0.75], 'transparency' => (float) ($m['transparency'] ?? 0), 'fill' => 0,
                'textureRef' => 0, 'texture' => $m['texture'] ?? null, 'diffuse' => (float) ($m['diffuse'] ?? 70),
                'specular' => (float) ($m['specular'] ?? 0), 'shine' => (float) ($m['shine'] ?? 0)];
        }
        $src ??= ['color' => [0.75, 0.75, 0.75], 'transparency' => 0.0, 'fill' => 0, 'textureRef' => 0];
        unset($src['idx'], $src['name']);
        foreach (['GS_MAT_SURFACE_R' => 0, 'GS_MAT_SURFACE_G' => 1, 'GS_MAT_SURFACE_B' => 2] as $p => $c) {
            if (is_numeric($params[$p] ?? null)) {
                $src['color'][$c] = self::unit((float) $params[$p]);
            }
        }
        if (is_numeric($params['GS_MAT_TRANSPARENT'] ?? null)) {
            $src['transparency'] = round(max(0.0, min(1.0, (float) $params['GS_MAT_TRANSPARENT'])) * 100, 2);
        }
        if (is_numeric($params['GS_MAT_SPECULAR'] ?? null)) {
            $src['specular'] = round(max(0.0, min(1.0, (float) $params['GS_MAT_SPECULAR'])) * 100, 2);
        }
        if (is_numeric($params['GS_MAT_SHINING'] ?? null)) {
            $src['shine'] = max(0.0, min(100.0, (float) $params['GS_MAT_SHINING'])) * 100;
        }
        if (is_numeric($params['GS_MAT_FILL_IND'] ?? null)) {
            $src['fill'] = (int) $params['GS_MAT_FILL_IND'];
        }
        if (is_numeric($params['GS_MAT_TEXTURE_IND'] ?? null)) {
            $src['textureRef'] = (int) $params['GS_MAT_TEXTURE_IND'];
            unset($src['texture']);
        }

        return $src;
    }

    /** DEFINE TEXTURE name image, width, height, status, angle — image: library picture name or index. */
    private static function texture(array $a): array
    {
        $n = fn (int $i): float => is_numeric($a[$i] ?? null) ? (float) $a[$i] : 0.0;

        return ['image' => $a[0] ?? '', 'size' => [$n(1) > 0 ? $n(1) : 1.0, $n(2) > 0 ? $n(2) : 1.0], 'status' => (int) $n(3), 'rotation' => $n(4)];
    }

    /**
     * DEFINE LINE_TYPE name spacing, n, length1 … lengthn: dashes and gaps alternate, starting with a
     * dash; lengths × spacing are metres on paper (selfGDL). Stored like an imported line type (paper mm).
     * DEFINE SYMBOL_LINE draws a library part along the line — shown as a solid line.
     */
    private static function lineType(string $keyword, array $a): array
    {
        if ($keyword === 'SYMBOL_LINE') {
            return ['kind' => 'SolidLine', 'period' => 0.0, 'height' => 0.0, 'items' => [], 'symbol' => true];
        }
        $spacing = is_numeric($a[0] ?? null) ? (float) $a[0] : 1.0;
        $count = is_numeric($a[1] ?? null) ? (int) $a[1] : 0;
        $items = [];
        $pos = 0.0;
        for ($i = 0; $i < $count; $i++) {
            $len = (is_numeric($a[2 + $i] ?? null) ? (float) $a[2 + $i] : 0.0) * $spacing * 1000;
            if ($i % 2 === 0) {
                $items[] = ['t' => 'dash', 'b' => round($pos, 6), 'l' => round($len, 6)];
            }
            $pos += $len;
        }
        if ($count < 2 || $pos <= 0) {
            return ['kind' => 'SolidLine', 'period' => 0.0, 'height' => 0.0, 'items' => []];
        }

        return ['kind' => 'DashedLine', 'period' => round($pos, 6), 'height' => 0.0, 'items' => $items];
    }

    /**
     * Fills: the browser draws the 8 × 8 bitmap pattern (pat1 … pat8, like the imported fills).
     * EMPTY_FILL shows the background only, SOLID_FILL and the gradients the foreground only.
     * IMAGE_FILL: image name first, then the pattern.
     */
    private static function fill(string $keyword, array $a): array
    {
        $pattern = fn (int $from): string => implode('', array_map(
            fn (int $i): string => sprintf('%02X', ((int) (is_numeric($a[$from + $i] ?? null) ? $a[$from + $i] : 0)) & 0xFF),
            range(0, 7),
        ));

        return match ($keyword) {
            'EMPTY_FILL' => ['type' => 'EmptyFill', 'pattern' => '0000000000000000'],
            'SOLID_FILL' => ['type' => 'SolidFill', 'pattern' => 'FFFFFFFFFFFFFFFF'],
            'LINEAR_GRADIENT_FILL' => ['type' => 'LinearGradientFill', 'pattern' => 'FFFFFFFFFFFFFFFF'],
            'RADIAL_GRADIENT_FILL' => ['type' => 'RadialGradientFill', 'pattern' => 'FFFFFFFFFFFFFFFF'],
            'IMAGE_FILL' => ['type' => 'ImageFill', 'pattern' => $pattern(1)],
            'SYMBOL_FILL' => ['type' => 'SymbolFill', 'pattern' => $pattern(0)],
            'TRANSLUCENT_FILL' => ['type' => 'TranslucentFill', 'pattern' => $pattern(0)],
            default => ['type' => 'VectorFill', 'pattern' => $pattern(0)],
        };
    }

    private static function unit(float $v): float
    {
        return round(max(0.0, min(1.0, $v)), 4);
    }
}
