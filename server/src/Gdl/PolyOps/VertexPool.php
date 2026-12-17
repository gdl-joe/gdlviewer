<?php

declare(strict_types=1);

namespace GdlWeb\Gdl\PolyOps;

/** Points with ids; points closer than the tolerance get the same id (grid hash). */
final class VertexPool
{
    /** @var list<array{0: float, 1: float}> */
    private array $points = [];
    /** @var array<string, list<int>> */
    private array $cells = [];

    public function __construct(private readonly float $tol)
    {
    }

    public function id(array $p): int
    {
        $cx = (int) floor($p[0] / $this->tol);
        $cy = (int) floor($p[1] / $this->tol);
        for ($x = $cx - 1; $x <= $cx + 1; $x++) {
            for ($y = $cy - 1; $y <= $cy + 1; $y++) {
                foreach ($this->cells["$x:$y"] ?? [] as $id) {
                    $q = $this->points[$id];
                    if (abs($q[0] - $p[0]) <= $this->tol && abs($q[1] - $p[1]) <= $this->tol) {
                        return $id;
                    }
                }
            }
        }
        $id = count($this->points);
        $this->points[] = [(float) $p[0], (float) $p[1]];
        $this->cells["$cx:$cy"][] = $id;

        return $id;
    }

    /** @return array{0: float, 1: float} */
    public function point(int $id): array
    {
        return $this->points[$id];
    }
}
