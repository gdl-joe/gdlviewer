<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

/**
 * Number of values of shape commands (base form, no {n} variant). Archicad stops the script on a
 * wrong count — measured with the AC 27 compiler (-checkall), 2026-10-07: "Not enough parameters",
 * "Too many parameters", "Missing parameter(s)" (also for an incomplete last point). Syntax from
 * GDL Reference 28 / selfGDL. Checked after evaluation, so PUT/GET lists count with their values.
 */
final class Arity
{
    /** exact number of values */
    private const array FIXED = [
        'BLOCK' => 3, 'BRICK' => 3, 'CYLIND' => 2, 'SPHERE' => 1, 'ELLIPS' => 2, 'CONE' => 5, 'ELBOW' => 3,
        'ARC' => 3, 'CIRCLE' => 1, 'RECT' => 2, 'LIN_' => 6,
        'LINE2' => 4, 'RECT2' => 4, 'CIRCLE2' => 3, 'ARC2' => 5,
    ];

    /** at least (optional values follow; HOTSPOT parameter references have rules of their own) */
    private const array MIN = ['HOTSPOT' => 3, 'HOTSPOT2' => 2];

    /** point lists: [position of n, values before the points, values per point] */
    private const array POINTS = [
        'PRISM' => [0, 2, 2], 'PRISM_' => [0, 2, 3], 'CPRISM_' => [3, 5, 3], 'BPRISM_' => [3, 6, 3],
        'FPRISM_' => [4, 8, 3], 'HPRISM_' => [4, 9, 3], 'SPRISM_' => [3, 10, 3],
        'SLAB' => [0, 2, 3], 'SLAB_' => [0, 2, 4], 'CSLAB_' => [3, 5, 4],
        'PYRAMID' => [0, 3, 3], 'EXTRUDE' => [0, 5, 3], 'REVOLVE' => [0, 3, 3],
        'POLY' => [0, 1, 2], 'POLY_' => [0, 1, 3], 'PLANE' => [0, 1, 3], 'PLANE_' => [0, 1, 4],
        'POLY2' => [0, 2, 2], 'POLY2_' => [0, 2, 3], 'POLY2_A' => [0, 3, 3], 'POLY2_B' => [0, 4, 3],
    ];

    /** @param list<mixed> $args evaluated values */
    public static function check(string $cmd, ?int $suffix, array $args, int $line): void
    {
        if ($suffix !== null) {
            return;
        }
        $given = count($args);
        if (isset(self::FIXED[$cmd])) {
            self::compare($cmd, self::FIXED[$cmd], $given, $line);
        } elseif (isset(self::MIN[$cmd]) && $given < self::MIN[$cmd]) {
            throw new GdlError("$cmd: zu wenige Parameter (mindestens " . self::MIN[$cmd] . " erwartet, $given angegeben)", $line);
        } elseif (isset(self::POINTS[$cmd])) {
            [$at, $head, $stride] = self::POINTS[$cmd];
            if ($given <= $at || !is_float($args[$at])) {
                self::compare($cmd, $head, $given, $line); // the count n itself is missing
                return;
            }
            self::compare($cmd, $head + $stride * max(0, (int) $args[$at]), $given, $line);
        }
    }

    private static function compare(string $cmd, int $expected, int $given, int $line): void
    {
        if ($given < $expected) {
            throw new GdlError("$cmd: zu wenige Parameter ($expected erwartet, $given angegeben)", $line);
        }
        if ($given > $expected) {
            throw new GdlError("$cmd: zu viele Parameter ($expected erwartet, $given angegeben)", $line);
        }
    }
}
