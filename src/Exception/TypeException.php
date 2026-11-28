<?php

declare(strict_types=1);

namespace KaririCode\Parser\Exception;

final class TypeException extends ParserException
{
    public static function typeMismatch(string $expected, string $actual, int $line, int $col): self
    {
        return new self(
            "Type mismatch: expected {$expected}, got {$actual} at {$line}:{$col}",
            9300,
        );
    }

    public static function readonlyWithHook(string $name, int $line, int $col): self
    {
        return new self(
            "Property '{$name}': 'readonly' properties cannot have hooks at {$line}:{$col}",
            9311,
        );
    }
}
