<?php

declare(strict_types=1);

namespace GdlWeb\Gdl;

final class Token
{
    public const string NUM = 'num';
    public const string STR = 'str';
    public const string ID = 'id';
    public const string OP = 'op';

    /** Upper-case form of identifiers (GDL names are case-insensitive). */
    public readonly string $upper;

    public function __construct(
        public readonly string $type,
        public readonly string|float $value,
        public readonly int $line,
    ) {
        $this->upper = $type === self::ID ? strtoupper((string) $value) : '';
    }

    public function isOp(string $op): bool
    {
        return $this->type === self::OP && $this->value === $op;
    }

    public function isWord(string $upper): bool
    {
        return $this->type === self::ID && $this->upper === $upper;
    }
}
