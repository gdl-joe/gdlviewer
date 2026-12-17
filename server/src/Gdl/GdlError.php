<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

use RuntimeException;

/**
 * Parse or runtime error in a GDL script. Line numbers are 1-based and relative
 * to the script file (as Archicad reports them).
 */
final class GdlError extends RuntimeException
{
    public function __construct(string $message, public readonly int $gdlLine = 0, public readonly string $script = '')
    {
        parent::__construct($message);
    }

    public function withScript(string $script): self
    {
        return new self($this->getMessage(), $this->gdlLine, $script);
    }
}
