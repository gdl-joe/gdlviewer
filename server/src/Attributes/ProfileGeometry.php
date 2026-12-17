<?php

declare(strict_types=1);

namespace GdlWeb\Attributes;

/**
 * Nodes of a profile component as REQUEST("PROFILE_DEFAULT_GEOMETRY") returns them — measured in Archicad 27
 * (run 8, reference/expected/archicad_ref_lauf8_prof_2026-10-08.txt, profile "Holz Handlauf"):
 * x, y, edgeVisible, vertEdgeVisible, additionalStatus per node.
 *
 * - A node is listed where a contour starts and after every straight edge; an arc follows as its centre
 *   (cx, cy, 0, 0, 900) and (0, angle in degrees, …, 4000) — its end point is not repeated.
 * - edgeVisible: 1 on nodes and arc rows (0 when "Show Outline" is off), 0 on centres and the closing node.
 * - vertEdgeVisible: 1 where a straight edge starts or the contour ends, else 0 (matches all 36 measured rows).
 * - Every contour ends with its first node again, status -1, flags 0.
 */
final class ProfileGeometry
{
    private const float EPS = 1e-9;

    /** @return list<array{0: float, 1: float, 2: int, 3: int, 4: int}> */
    public static function nodes(array $component): array
    {
        $edge = (int) ($component['showOutline'] ?? 1) ? 1 : 0;
        $out = [];
        foreach ($component['contours'] ?? [] as $ring) {
            $n = count($ring);
            $straight = fn (int $j): bool => abs((float) $ring[$j % $n][2]) < self::EPS;
            for ($i = 0; $i < $n; $i++) {
                [$x, $y, $angle] = $ring[$i];
                if ($i === 0 || $straight($i - 1)) {
                    $out[] = [(float) $x, (float) $y, $edge, $straight($i) ? 1 : 0, 0];
                }
                if (!$straight($i)) {
                    [$cx, $cy] = self::centre($ring[$i], $ring[($i + 1) % $n]);
                    $end = ($i + 1) % $n;
                    $out[] = [round($cx, 9), round($cy, 9), 0, 0, 900];
                    $out[] = [0.0, round(rad2deg((float) $angle), 9), $edge, $end === 0 || $straight($end) ? 1 : 0, 4000];
                }
            }
            $out[] = [(float) $ring[0][0], (float) $ring[0][1], 0, 0, -1];
        }

        return $out;
    }

    /** @return array{0: float, 1: float, 2: float, 3: float}|null xmin, ymin, xmax, ymax over all components, arcs included */
    public static function boundingBox(array $profile): ?array
    {
        $box = null;
        $add = function (float $x, float $y) use (&$box): void {
            $box = $box === null ? [$x, $y, $x, $y] : [min($box[0], $x), min($box[1], $y), max($box[2], $x), max($box[3], $y)];
        };
        foreach ($profile['components'] ?? [] as $c) {
            foreach ($c['contours'] ?? [] as $ring) {
                $n = count($ring);
                foreach ($ring as $i => $a) {
                    $add((float) $a[0], (float) $a[1]);
                    $angle = (float) $a[2];
                    if (abs($angle) < self::EPS) {
                        continue;
                    }
                    // the arc reaches beyond its end points where it passes 0°, 90°, 180° or 270°
                    [$cx, $cy] = self::centre($a, $ring[($i + 1) % $n]);
                    $r = hypot($a[0] - $cx, $a[1] - $cy);
                    $a0 = atan2($a[1] - $cy, $a[0] - $cx);
                    for ($k = -6; $k <= 6; $k++) {
                        $t = ($k * M_PI / 2 - $a0) / $angle;
                        if ($t > 0 && $t < 1) {
                            $add($cx + $r * cos($k * M_PI / 2), $cy + $r * sin($k * M_PI / 2));
                        }
                    }
                }
            }
        }

        return $box === null ? null : array_map(fn ($v) => round($v, 9), $box);
    }

    /**
     * Centre of the arc from a to b with the sweep angle of a (rad, counter-clockwise positive): on the left of the
     * chord for a counter-clockwise arc.
     *
     * @return array{0: float, 1: float}
     */
    private static function centre(array $a, array $b): array
    {
        $t = tan((float) $a[2] / 2);
        $d = abs($t) < 1e-12 ? 0.0 : 0.5 / $t;
        $dx = $b[0] - $a[0];
        $dy = $b[1] - $a[1];

        return [($a[0] + $b[0]) / 2 - $dy * $d, ($a[1] + $b[1]) / 2 + $dx * $d];
    }
}
