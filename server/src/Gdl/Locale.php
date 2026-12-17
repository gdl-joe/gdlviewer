<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

/**
 * Number separators used by STR(). Archicad takes them from the operating system;
 * the measurements in reference/ were made on a German system.
 */
final class Locale
{
    public function __construct(
        public readonly string $decimal = ',',
        public readonly string $thousands = '.',
    ) {
    }

    public static function german(): self
    {
        return new self(',', '.');
    }

    public static function english(): self
    {
        return new self('.', ',');
    }
}
