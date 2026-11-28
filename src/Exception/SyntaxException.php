<?php

declare(strict_types=1);

namespace KaririCode\Parser\Exception;

final class SyntaxException extends ParserException
{
    public static function unexpectedToken(string $lexeme, string $kind, string $expected, int $line, int $col): self
    {
        return new self(
            "Unexpected '{$lexeme}' ({$kind}), expected {$expected} at {$line}:{$col}",
            9101,
        );
    }

    public static function unexpectedEof(string $expected): self
    {
        return new self("Unexpected end of file; expected {$expected}", 9102);
    }
}
