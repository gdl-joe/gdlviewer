<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

/**
 * 3×4 row-major affine matrices [r00 r01 r02 tx, r10 r11 r12 ty, r20 r21 r22 tz].
 * Angles in degrees (GDL convention).
 */
final class Matrix
{
    public static function identity(): array
    {
        return [1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0];
    }

    public static function translate(float $x, float $y, float $z): array
    {
        return [1.0, 0.0, 0.0, $x, 0.0, 1.0, 0.0, $y, 0.0, 0.0, 1.0, $z];
    }

    public static function scale(float $x, float $y, float $z): array
    {
        return [$x, 0.0, 0.0, 0.0, 0.0, $y, 0.0, 0.0, 0.0, 0.0, $z, 0.0];
    }

    public static function rotX(float $deg): array
    {
        [$c, $s] = self::cs($deg);

        return [1.0, 0.0, 0.0, 0.0, 0.0, $c, -$s, 0.0, 0.0, $s, $c, 0.0];
    }

    public static function rotY(float $deg): array
    {
        [$c, $s] = self::cs($deg);

        return [$c, 0.0, $s, 0.0, 0.0, 1.0, 0.0, 0.0, -$s, 0.0, $c, 0.0];
    }

    public static function rotZ(float $deg): array
    {
        [$c, $s] = self::cs($deg);

        return [$c, -$s, 0.0, 0.0, $s, $c, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0];
    }

    /** Rotation around an arbitrary axis through the origin (Rodrigues). */
    public static function rotAxis(float $x, float $y, float $z, float $deg): array
    {
        $len = sqrt($x * $x + $y * $y + $z * $z);
        if ($len == 0.0) {
            return self::identity();
        }
        $x /= $len;
        $y /= $len;
        $z /= $len;
        [$c, $s] = self::cs($deg);
        $t = 1 - $c;

        return [
            $t * $x * $x + $c, $t * $x * $y - $s * $z, $t * $x * $z + $s * $y, 0.0,
            $t * $x * $y + $s * $z, $t * $y * $y + $c, $t * $y * $z - $s * $x, 0.0,
            $t * $x * $z - $s * $y, $t * $y * $z + $s * $x, $t * $z * $z + $c, 0.0,
        ];
    }

    /** A · B */
    public static function multiply(array $a, array $b): array
    {
        $r = [];
        for ($row = 0; $row < 3; $row++) {
            $o = $row * 4;
            for ($col = 0; $col < 4; $col++) {
                $v = $a[$o] * $b[$col] + $a[$o + 1] * $b[4 + $col] + $a[$o + 2] * $b[8 + $col];
                if ($col === 3) {
                    $v += $a[$o + 3];
                }
                $r[] = $v;
            }
        }

        return $r;
    }

    /** @return array{0: float, 1: float, 2: float} */
    public static function apply(array $m, float $x, float $y, float $z): array
    {
        return [
            $m[0] * $x + $m[1] * $y + $m[2] * $z + $m[3],
            $m[4] * $x + $m[5] * $y + $m[6] * $z + $m[7],
            $m[8] * $x + $m[9] * $y + $m[10] * $z + $m[11],
        ];
    }

    /** @return array{0: float, 1: float} cos/sin with exact values for multiples of 90° */
    private static function cs(float $deg): array
    {
        $r = fmod($deg, 360.0);
        if ($r < 0) {
            $r += 360.0;
        }
        foreach ([0.0 => [1.0, 0.0], 90.0 => [0.0, 1.0], 180.0 => [-1.0, 0.0], 270.0 => [0.0, -1.0]] as $a => $cs) {
            if (abs($r - $a) < 1e-12) {
                return $cs;
            }
        }
        $rad = deg2rad($deg);

        return [cos($rad), sin($rad)];
    }

    /** Inverse of an affine 3×4 matrix (identity if singular). */
    public static function invert(array $m): array
    {
        [$a, $b, $c, $tx, $d, $e, $f, $ty, $g, $h, $k, $tz] = $m;
        $det = $a * ($e * $k - $f * $h) - $b * ($d * $k - $f * $g) + $c * ($d * $h - $e * $g);
        if (abs($det) < 1e-15) {
            return [1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0];
        }
        $i = [
            ($e * $k - $f * $h) / $det, ($c * $h - $b * $k) / $det, ($b * $f - $c * $e) / $det,
            ($f * $g - $d * $k) / $det, ($a * $k - $c * $g) / $det, ($c * $d - $a * $f) / $det,
            ($d * $h - $e * $g) / $det, ($b * $g - $a * $h) / $det, ($a * $e - $b * $d) / $det,
        ];

        return [
            $i[0], $i[1], $i[2], -($i[0] * $tx + $i[1] * $ty + $i[2] * $tz),
            $i[3], $i[4], $i[5], -($i[3] * $tx + $i[4] * $ty + $i[5] * $tz),
            $i[6], $i[7], $i[8], -($i[6] * $tx + $i[7] * $ty + $i[8] * $tz),
        ];
    }
}
