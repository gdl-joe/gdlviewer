<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\Geometry;

/**
 * Hotspot for display: position, type and whether Archicad shows it (selfGDL HOTSPOT2:
 * type = j1 + 128 hidden + 256 editable + 512 clockwise + 1024 paper size;
 * j1 = 0 plain, 1/2/3 length base/moving/reference, 4/5/6 angle base/moving/centre, 7 (3D only)
 * reference of the angle axis centre → reference; reference (3), centre (6) and 7 are always hidden).
 */
final class Hotspot
{
    /** @param list<float> $p world position @return array<string, mixed> */
    public static function describe(array $p, array $element, int $flagsIndex): array
    {
        $flags = (int) round((float) ($element['args'][$flagsIndex] ?? 0));
        $type = $flags & 127;
        $out = [
            'p' => array_map(fn ($v) => round((float) $v, 6), $p),
            'type' => $type,
            // reference (3), centre (6) and the 3D angle axis point (7, selfGDL HOTSPOT) are never shown
            'hidden' => ($flags & 128) === 128 || $type === 3 || $type === 6 || $type === 7,
        ];
        if (isset($element['ref'])) {
            $out['param'] = $element['ref']['name'];
            if ($element['ref']['idx'] !== []) {
                $out['idx'] = $element['ref']['idx']; // array element, e.g. x[4]
            }
            if (($flags & 256) === 256) {
                $out['editableBase'] = true;
            }
            if (($flags & 512) === 512) {
                $out['clockwise'] = true;
            }
            if (($flags & 1024) === 1024) {
                $out['paper'] = true; // value in paper millimetres (length parameters)
            }
        }

        return $out;
    }
}
