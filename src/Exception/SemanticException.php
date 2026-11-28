<?php

declare(strict_types=1);

namespace KaririCode\Parser\Exception;

final class SemanticException extends ParserException
{
    public static function undefinedSymbol(string $kind, string $name, int $line, int $col): self
    {
        return new self("Undefined {$kind} '{$name}' at {$line}:{$col}", 9200);
    }

    public static function duplicateDeclaration(string $kind, string $name, int $line, int $col): self
    {
        return new self("Duplicate {$kind} declaration '{$name}' at {$line}:{$col}", 9201);
    }
}
