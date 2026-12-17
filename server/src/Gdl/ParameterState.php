<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

/**
 * Outcome of the parameter script: final values plus the dialog restrictions of the last run.
 */
final class ParameterState
{
    /** @var array<string, mixed> upper-case name → value */
    public array $values = [];

    public int $rounds = 0;

    public ?RunResult $result = null;

    /** @var list<array{script: string, line: int, message: string}> */
    public array $warnings = [];

    public function isLocked(string $name): bool
    {
        $r = $this->result;
        $n = strtoupper($name);
        if ($r === null) {
            return false;
        }
        if ($r->lockAllExcept !== null && !in_array($n, $r->lockAllExcept, true)) {
            return true;
        }

        return isset($r->locked[$n]);
    }

    public function isHidden(string $name): bool
    {
        $r = $this->result;
        $n = strtoupper($name);
        if ($r === null) {
            return false;
        }
        if ($r->hideAllExcept !== null && !in_array($n, $r->hideAllExcept, true)) {
            return true;
        }

        return isset($r->hidden[$n]);
    }

    /** @return array<string, mixed>|null VALUES definition */
    public function restriction(string $name): ?array
    {
        return $this->result?->values[strtoupper($name)] ?? null;
    }
}
