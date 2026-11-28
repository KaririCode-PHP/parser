<?php

declare(strict_types=1);

namespace KaririCode\Parser\Exception;

final class LexerException extends ParserException
{
    public static function unterminatedString(int $line): self
    {
        return new self("Unterminated string literal starting at line {$line}", 9001);
    }

    public static function unterminatedHeredoc(string $label, int $line): self
    {
        return new self("Unterminated heredoc '{$label}' starting at line {$line}", 9002);
    }

    public static function invalidCharacter(string $hex, int $line, int $col): self
    {
        return new self("Invalid character U+{$hex} at {$line}:{$col}", 9003);
    }

    public static function unterminatedBlockComment(int $line, int $col): self
    {
        return new self("Unterminated block comment starting at {$line}:{$col}", 9004);
    }
}
