<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

/**
 * A parsed script: flat statement list (array nodes) plus label table.
 * Several programs can be concatenated (Archicad prepends the master script).
 */
final class Program
{
    /**
     * @param list<array<string, mixed>> $stmts every statement carries 'line' and 'script'
     * @param array<string, int> $labels label key → statement index
     */
    public function __construct(
        public readonly array $stmts,
        public readonly array $labels,
    ) {
    }

    /** Master first, then the script — labels of both are reachable. */
    public static function concat(self $first, self $second): self
    {
        $offset = count($first->stmts);
        $stmts = $first->stmts;
        foreach ($second->stmts as $st) {
            $stmts[] = self::shift($st, $offset);
        }
        $labels = $first->labels;
        foreach ($second->labels as $key => $idx) {
            $labels[$key] ??= $idx + $offset;
        }

        return new self($stmts, $labels);
    }

    /** Re-base resolved jump indices after concatenation. */
    private static function shift(array $st, int $offset): array
    {
        foreach (['else', 'end', 'next', 'for', 'while', 'do', 'repeat'] as $key) {
            if (isset($st[$key]) && is_int($st[$key])) {
                $st[$key] += $offset;
            }
        }

        return $st;
    }
}
