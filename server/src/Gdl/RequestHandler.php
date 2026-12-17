<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

/**
 * Answers REQUEST("name", specifier, out…) without Archicad.
 * Returns null when the request is unknown (the interpreter then warns and returns 0).
 */
interface RequestHandler
{
    /**
     * @param list<float|string> $inputs the arguments before the output variables (name excluded)
     * @return array{0: float, 1: list<float|string|array>}|null return value and output values
     */
    public function request(string $name, array $inputs, int $outputCount): ?array;
}
