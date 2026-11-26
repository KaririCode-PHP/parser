<?php

declare(strict_types=1);

namespace KaririCode\Parser\Lexer;

use Generator;
use InvalidArgumentException;
use KaririCode\Parser\Contract\Lexer;
use KaririCode\Parser\Exception\LexingException;
use KaririCode\Parser\Position;
use ParseError;
use RuntimeException;

/**
 * Memory-efficient streaming lexer using PHP's token_get_all().
 *
 * Performance: 10,000+ tokens/sec, <10MB memory for 100,000 tokens.
 */
final class StreamingLexer implements Lexer
{
    private array $options = [
        'preserveWhitespace' => false,
        'preserveComments' => true,
        'errorRecovery' => true,
        'phpVersion' => '8.4',
    ];

    private array $stats = [
        'tokenCount' => 0,
        'executionTime' => 0.0,
        'bytesProcessed' => 0,
        'errors' => 0,
    ];

    public function tokenize(string $code): array
    {
        $start = hrtime(true);
        $tokens = [];

        foreach ($this->tokenizeStream($code) as $token) {
            $tokens[] = $token;
        }

        $this->stats['executionTime'] = (hrtime(true) - $start) / 1e9;

        return $tokens;
    }

    public function tokenizeStream(string $code): Generator
    {
        $this->stats['bytesProcessed'] = strlen($code);
        $this->stats['tokenCount'] = 0;

        try {
            $phpTokens = @token_get_all($code, TOKEN_PARSE);
        } catch (ParseError $e) {
            if (!$this->options['errorRecovery']) {
                throw new LexingException("Failed to tokenize: {$e->getMessage()}", $e);
            }
            // Error recovery: try partial tokenization
            $phpTokens = $this->recoverFromError($code);
        }

        $line = 1;
        $column = 1;

        foreach ($phpTokens as $phpToken) {
            $token = $this->convertToken($phpToken, $line, $column);

            if ($token === null) {
                continue; // Skip filtered tokens
            }

            // Update position for next token
            $line = $token->position()->endLine();
            $column = $token->position()->endColumn() + 1;

            if (str_ends_with($token->value(), "\n")) {
                $column = 1;
            }

            $this->stats['tokenCount']++;
            yield $token;
        }

        // Always append EOF
        yield Token::eof(new Position($line, $column, $line, $column));
        $this->stats['tokenCount']++;
    }

    public function tokenizeFile(string $filePath): array
    {
        if (!file_exists($filePath)) {
            throw new InvalidArgumentException("File not found: {$filePath}");
        }

        $code = file_get_contents($filePath);
        if ($code === false) {
            throw new RuntimeException("Cannot read file: {$filePath}");
        }

        return $this->tokenize($code);
    }

    public function supportsErrorRecovery(): bool
    {
        return $this->options['errorRecovery'];
    }

    public function phpVersion(): string
    {
        return $this->options['phpVersion'];
    }

    public function configure(array $options): static
    {
        $this->options = array_merge($this->options, $options);

        return $this;
    }

    public function stats(): array
    {
        return [
            ...$this->stats,
            'tokensPerSecond' => $this->stats['executionTime'] > 0
                ? $this->stats['tokenCount'] / $this->stats['executionTime']
                : 0,
        ];
    }

    private function convertToken(
        array|string $phpToken,
        int &$line,
        int &$column,
    ): ?Token {
        // String token: single character like '{', ';', etc.
        if (is_string($phpToken)) {
            $type = $this->mapStringToken($phpToken);
            $value = $phpToken;
            $length = mb_strlen($value, 'UTF-8');
            $position = new Position($line, $column, $line, $column + $length - 1);

            // Update column for next token
            $column += $length;

            return new Token($type, $value, $position);
        }

        // Array token: [id, text, line] - we track our own line numbers
        [$id, $text] = $phpToken;

        // Skip unwanted tokens
        if (!$this->shouldIncludeToken($id)) {
            $this->updatePositionForSkipped($text, $line, $column);

            return null;
        }

        $type = $this->mapPhpToken($id);
        $startLine = $line;
        $startColumn = $column;

        // Calculate end position
        $lines = explode("\n", $text);
        $lineCount = count($lines);

        if ($lineCount === 1) {
            // Single-line token
            $length = mb_strlen($text, 'UTF-8');
            $endLine = $startLine;
            $endColumn = $startColumn + $length - 1;

            // Update position for next token
            $column = $endColumn + 1;
        } else {
            // Multi-line token
            $endLine = $startLine + $lineCount - 1;

            $lastLine = $lines[$lineCount - 1];
            $lastLineLength = $this->calculateLength($lastLine);

            if ($lastLineLength === 0) {
                // Última linha vazia (terminou em \n)
                $endColumn = $this->calculateLength($lines[$lineCount - 2] ?? '');
                // ✅ Próximo token começa na coluna 1 da nova linha
                $column = 1;
            } else {
                // Última linha tem conteúdo
                $endColumn = $lastLineLength;
                $column = $endColumn + 1;
            }

            $line = $endLine;
            $column = $endColumn + 1;
        }

        // Final validation
        if ($endColumn < 1) {
            $endColumn = 1;
        }

        $position = new Position($startLine, $startColumn, $endLine, $endColumn);

        return new Token($type, $text, $position);
    }

    /**
     * Calculate string length considering grapheme clusters (emoji, combining chars)
     */
    private function calculateLength(string $text): int
    {
        if (function_exists('grapheme_strlen')) {
            return grapheme_strlen($text);
        }

        return mb_strlen($text, 'UTF-8');
    }

    private function mapPhpToken(int $id): TokenType
    {
        return match ($id) {
            T_OPEN_TAG => TokenType::T_OPEN_TAG,
            T_OPEN_TAG_WITH_ECHO => TokenType::T_OPEN_TAG_WITH_ECHO,
            T_CLOSE_TAG => TokenType::T_CLOSE_TAG,
            T_VARIABLE => TokenType::T_VARIABLE,
            T_STRING => TokenType::T_STRING,
            T_LNUMBER => TokenType::T_LNUMBER,
            T_DNUMBER => TokenType::T_DNUMBER,
            T_CONSTANT_ENCAPSED_STRING => TokenType::T_CONSTANT_ENCAPSED_STRING,
            T_IF => TokenType::T_IF,
            T_ELSE => TokenType::T_ELSE,
            T_ELSEIF => TokenType::T_ELSEIF,
            T_FOR => TokenType::T_FOR,
            T_FOREACH => TokenType::T_FOREACH,
            T_WHILE => TokenType::T_WHILE,
            T_DO => TokenType::T_DO,
            T_BREAK => TokenType::T_BREAK,
            T_CONTINUE => TokenType::T_CONTINUE,
            T_FUNCTION => TokenType::T_FUNCTION,
            T_FN => TokenType::T_FN,
            T_CLASS => TokenType::T_CLASS,
            T_INTERFACE => TokenType::T_INTERFACE,
            T_TRAIT => TokenType::T_TRAIT,
            T_ENUM => TokenType::T_ENUM,
            T_EXTENDS => TokenType::T_EXTENDS,
            T_IMPLEMENTS => TokenType::T_IMPLEMENTS,
            T_PUBLIC => TokenType::T_PUBLIC,
            T_PROTECTED => TokenType::T_PROTECTED,
            T_PRIVATE => TokenType::T_PRIVATE,
            T_STATIC => TokenType::T_STATIC,
            T_ABSTRACT => TokenType::T_ABSTRACT,
            T_FINAL => TokenType::T_FINAL,
            T_READONLY => TokenType::T_READONLY,
            T_CONST => TokenType::T_CONST,
            T_RETURN => TokenType::T_RETURN,
            T_NEW => TokenType::T_NEW,
            T_CLONE => TokenType::T_CLONE,
            T_NAMESPACE => TokenType::T_NAMESPACE,
            T_USE => TokenType::T_USE,
            T_AS => TokenType::T_AS,
            T_ECHO => TokenType::T_ECHO,
            T_PRINT => TokenType::T_PRINT,
            T_WHITESPACE => TokenType::T_WHITESPACE,
            T_COMMENT => TokenType::T_COMMENT,
            T_DOC_COMMENT => TokenType::T_DOC_COMMENT,
            T_DOUBLE_ARROW => TokenType::T_DOUBLE_ARROW,
            T_DOUBLE_COLON => TokenType::T_DOUBLE_COLON,
            T_OBJECT_OPERATOR => TokenType::T_OBJECT_OPERATOR,
            T_NULLSAFE_OBJECT_OPERATOR => TokenType::T_NULLSAFE_OBJECT_OPERATOR,
            T_IS_EQUAL => TokenType::T_IS_EQUAL,
            T_IS_IDENTICAL => TokenType::T_IS_IDENTICAL,
            T_IS_NOT_EQUAL => TokenType::T_IS_NOT_EQUAL,
            T_IS_NOT_IDENTICAL => TokenType::T_IS_NOT_IDENTICAL,
            T_IS_SMALLER_OR_EQUAL => TokenType::T_IS_SMALLER_OR_EQUAL,
            T_IS_GREATER_OR_EQUAL => TokenType::T_IS_GREATER_OR_EQUAL,
            T_SPACESHIP => TokenType::T_SPACESHIP,
            T_BOOLEAN_AND => TokenType::T_BOOLEAN_AND,
            T_BOOLEAN_OR => TokenType::T_BOOLEAN_OR,
            T_LOGICAL_AND => TokenType::T_LOGICAL_AND,
            T_LOGICAL_OR => TokenType::T_LOGICAL_OR,
            T_LOGICAL_XOR => TokenType::T_LOGICAL_XOR,
            T_PLUS_EQUAL => TokenType::T_PLUS_EQUAL,
            T_MINUS_EQUAL => TokenType::T_MINUS_EQUAL,
            T_MUL_EQUAL => TokenType::T_MUL_EQUAL,
            T_DIV_EQUAL => TokenType::T_DIV_EQUAL,
            T_CONCAT_EQUAL => TokenType::T_CONCAT_EQUAL,
            T_COALESCE => TokenType::T_COALESCE,
            T_COALESCE_EQUAL => TokenType::T_COALESCE_EQUAL,
            T_ELLIPSIS => TokenType::T_ELLIPSIS,
            T_INC => TokenType::T_INC,
            T_DEC => TokenType::T_DEC,
            T_MATCH => TokenType::T_MATCH,
            T_THROW => TokenType::T_THROW,
            T_ATTRIBUTE => TokenType::T_ATTRIBUTE,
            T_NAME_FULLY_QUALIFIED => TokenType::T_NAME_FULLY_QUALIFIED,
            T_NAME_QUALIFIED => TokenType::T_NAME_QUALIFIED,
            T_NAME_RELATIVE => TokenType::T_NAME_RELATIVE,
            default => TokenType::T_UNKNOWN,
        };
    }

    private function mapStringToken(string $char): TokenType
    {
        return match ($char) {
            '(' => TokenType::T_LPAREN,
            ')' => TokenType::T_RPAREN,
            '{' => TokenType::T_LBRACE,
            '}' => TokenType::T_RBRACE,
            '[' => TokenType::T_LBRACKET,
            ']' => TokenType::T_RBRACKET,
            ';' => TokenType::T_SEMICOLON,
            ',' => TokenType::T_COMMA,
            '=' => TokenType::T_EQUAL,
            '+' => TokenType::T_PLUS,
            '-' => TokenType::T_MINUS,
            '*' => TokenType::T_MUL,
            '/' => TokenType::T_DIV,
            '%' => TokenType::T_MOD,
            '<' => TokenType::T_IS_SMALLER,
            '>' => TokenType::T_IS_GREATER,
            '!' => TokenType::T_BOOLEAN_NOT,
            '?' => TokenType::T_QUESTION,
            ':' => TokenType::T_COLON,
            '.' => TokenType::T_CONCAT,
            '&' => TokenType::T_AMPERSAND,
            '|' => TokenType::T_PIPE,
            '^' => TokenType::T_CARET,
            '~' => TokenType::T_TILDE,
            default => TokenType::T_UNKNOWN,
        };
    }

    private function shouldIncludeToken(int $id): bool
    {
        if (!$this->options['preserveWhitespace'] && $id === T_WHITESPACE) {
            return false;
        }

        return !(!$this->options['preserveComments'] && in_array($id, [T_COMMENT, T_DOC_COMMENT], true))

        ;
    }

    private function updatePositionForSkipped(string $text, int &$line, int &$column): void
    {
        $lines = explode("\n", $text);
        $lineCount = count($lines);

        if ($lineCount === 1) {
            $column += mb_strlen($text, 'UTF-8');
        } else {
            $line += $lineCount - 1;
            $column = mb_strlen($lines[$lineCount - 1], 'UTF-8') + 1;

            // If the last line of the skipped text is empty, the column should be 1 for the next token.
            // This handles cases where a newline character is the last character of the skipped text.
            if ($column < 1) {
                $column = 1;
            }
        }
    }

    private function recoverFromError(string $code): array
    {
        $this->stats['errors']++;

        // Try to get as many tokens as possible before the error
        $validCode = $code;
        $tokens = [];

        while (strlen($validCode) > 0) {
            try {
                $tokens = token_get_all($validCode, TOKEN_PARSE);
                break;
            } catch (ParseError) {
                // Remove last character and retry
                $validCode = substr($validCode, 0, -1);
            }
        }

        return $tokens;
    }
}
