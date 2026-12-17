<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

/**
 * Everything a script run produced. Contains no GDL source.
 */
final class RunResult
{
    /** @var list<array<string, mixed>> recorded drawing/geometry/UI commands with evaluated args */
    public array $elements = [];

    /** @var list<array{script: string, line: int, text: string}> */
    public array $prints = [];

    /** @var list<array{script: string, line: int, message: string}> */
    public array $warnings = [];

    /** @var array{script: string, line: int, message: string}|null */
    public ?array $error = null;

    /** @var array<string, mixed> PARAMETERS write-backs (upper-case name → value) */
    public array $paramChanges = [];

    /**
     * VALUES / VALUES{2} restrictions (upper-case name → definition):
     * ['two' => bool, 'values' => list, 'descriptions' => list, 'ranges' => list, 'custom' => bool]
     *
     * @var array<string, array<string, mixed>>
     */
    public array $values = [];

    /** @var array<string, true> LOCK (upper-case names) */
    public array $locked = [];

    /** @var array<string, true> HIDEPARAMETER (upper-case names) */
    public array $hidden = [];

    /** @var list<string>|null LOCK ALL: null = not used, otherwise the exceptions (upper-case) */
    public ?array $lockAllExcept = null;

    /** @var list<string>|null HIDEPARAMETER ALL: null = not used, otherwise the exceptions */
    public ?array $hideAllExcept = null;

    /** @var array<string, array{font: string, size: float, anchor: int, face: int}> DEFINE STYLE (upper-case name) */
    public array $styles = [];

    /** @var array<string, array<string, array<string, mixed>>> DEFINE MATERIAL/TEXTURE/FILL…/LINE_TYPE… (InlineAttributes) */
    public array $defined = [];

    /** @var array<string, string> files written via the TEXT/DATA add-on (name → content) */
    public array $files = [];

    public int $ops = 0;

    public float $ms = 0.0;

    public function ok(): bool
    {
        return $this->error === null;
    }
}
