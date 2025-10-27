<?php

declare(strict_types=1);

namespace KaririCode\Parser\Lexer;

use KaririCode\Parser\Contract\Position as PositionContract;
use KaririCode\Parser\Lexer\TokenType;
use KaririCode\Parser\Position;

// use KaririCode\Parser\Position;

/**
 * Immutable token representation with type safety and position tracking.
 *
 * Token is the fundamental unit of lexical analysis, representing a meaningful
 * piece of source code with:
 * - Type: What kind of token (keyword, operator, identifier, etc.)
 * - Value: The actual text from source code
 * - Position: Exact location in the source file
 *
 * Design Principles:
 * - Immutability: Tokens never change after creation
 * - Type Safety: TokenType enum eliminates invalid types
 * - Memory Efficiency: ~250 bytes per token (acceptable for 100K+ tokens)
 * - Performance: O(1) access to all properties
 *
 * Advantages over nikic/php-parser:
 * - Type-safe TokenType enum vs integer constants
 * - Immutable by design (no accidental mutations)
 * - Rich position tracking (line, column, file)
 * - Clean API (no array destructuring)
 *
 * @package KaririCode\Parser\Lexer
 * @author  Walmir Silva <walmir.silva@kariricode.org>
 * @link    https://kariricode.org/parser
 * @since   1.0.0
 *
 * @example Creating Tokens
 * ```php
 * $token = new Token(
 *     type: TokenType::T_VARIABLE,
 *     value: '$user',
 *     position: new Position(10, 5, 10, 10, 'User.php')
 * );
 *
 * echo $token->type()->name;     // 'T_VARIABLE'
 * echo $token->value();          // '$user'
 * echo $token->position();       // 'User.php:10:5'
 * ```
 *
 * @example Token Matching
 * ```php
 * if ($token->is(TokenType::T_FUNCTION)) {
 *     echo "Found function keyword";
 * }
 *
 * if ($token->isOneOf(TokenType::T_PUBLIC, TokenType::T_PROTECTED, TokenType::T_PRIVATE)) {
 *     echo "Found visibility modifier";
 * }
 * ```
 */
final readonly class Token
{
    /**
     * Creates a new immutable token.
     *
     * @param TokenType $type Token type (keyword, operator, etc.)
     * @param string $value Actual text from source code
     * @param PositionContract $position Location in source file
     */
    public function __construct(
        private TokenType $type,
        private string $value,
        private PositionContract $position,
    ) {
    }

    /**
     * Returns the token type.
     *
     * TokenType is a type-safe enum representing what kind of token this is:
     * - Keywords: T_FUNCTION, T_CLASS, T_IF, etc.
     * - Operators: T_PLUS, T_EQUAL, T_BOOLEAN_AND, etc.
     * - Identifiers: T_STRING, T_VARIABLE
     * - Literals: T_LNUMBER, T_CONSTANT_ENCAPSED_STRING
     *
     * @return TokenType Type-safe token type enum
     *
     * @example
     * ```php
     * $type = $token->type();
     * echo $type->name; // 'T_FUNCTION'
     * echo $type->value; // 'T_FUNCTION'
     *
     * if ($type === TokenType::T_FUNCTION) {
     *     echo "This is a function keyword";
     * }
     * ```
     */
    public function type(): TokenType
    {
        return $this->type;
    }

    /**
     * Returns the token value (actual source code text).
     *
     * The value is the exact string from the source code that this token represents:
     * - Keywords: 'function', 'class', 'if'
     * - Operators: '+', '==', '->'
     * - Identifiers: 'getUserName', '$user'
     * - Literals: '123', '"hello"', 'true'
     *
     * @return string Original source code text
     *
     * @example
     * ```php
     * $token = new Token(TokenType::T_VARIABLE, '$userName', $position);
     * echo $token->value(); // '$userName'
     *
     * $token = new Token(TokenType::T_LNUMBER, '42', $position);
     * echo $token->value(); // '42'
     * ```
     */
    public function value(): string
    {
        return $this->value;
    }

    /**
     * Returns the token position in the source file.
     *
     * Position includes:
     * - Start line and column (where token begins)
     * - End line and column (where token ends)
     * - File path (optional)
     *
     * Essential for:
     * - Error reporting: "Syntax error at User.php:42:15"
     * - IDE integration: Jump-to-definition, hover tooltips
     * - Code formatters: Preserve original formatting
     *
     * @return PositionContract Token location in source
     *
     * @example
     * ```php
     * $pos = $token->position();
     * echo "Token at line {$pos->startLine()}, column {$pos->startColumn()}";
     * echo "File: {$pos->file()}";
     * ```
     */
    public function position(): PositionContract
    {
        return $this->position;
    }

    /**
     * Checks if this token matches a specific type.
     *
     * Convenience method for type checking without explicit comparison.
     * More readable than `$token->type() === TokenType::T_FUNCTION`.
     *
     * @param TokenType $type Type to check against
     *
     * @return bool True if token matches the given type
     *
     * @example
     * ```php
     * if ($token->is(TokenType::T_FUNCTION)) {
     *     echo "Found function declaration";
     * }
     *
     * // Instead of:
     * if ($token->type() === TokenType::T_FUNCTION) {
     *     echo "Found function declaration";
     * }
     * ```
     */
    public function is(TokenType $type): bool
    {
        return $this->type === $type;
    }

    /**
     * Checks if this token matches any of the given types.
     *
     * Efficient way to check multiple types without multiple comparisons.
     * Especially useful for groups of related tokens (visibility modifiers,
     * comparison operators, etc.).
     *
     * @param TokenType ...$types Types to check against
     *
     * @return bool True if token matches any given type
     *
     * @example
     * ```php
     * // Check visibility modifiers
     * if ($token->isOneOf(TokenType::T_PUBLIC, TokenType::T_PROTECTED, TokenType::T_PRIVATE)) {
     *     echo "Found visibility modifier: {$token->value()}";
     * }
     *
     * // Check comparison operators
     * if ($token->isOneOf(TokenType::T_IS_EQUAL, TokenType::T_IS_IDENTICAL)) {
     *     echo "Found equality check";
     * }
     * ```
     */
    public function isOneOf(TokenType ...$types): bool
    {
        foreach ($types as $type) {
            if ($this->type === $type) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks if this token is a PHP keyword.
     *
     * Delegates to TokenType::isKeyword() for centralized logic.
     * Keywords are reserved words with special meaning in PHP.
     *
     * @return bool True if token is a keyword
     *
     * @example
     * ```php
     * if ($token->isKeyword()) {
     *     echo "Cannot use '{$token->value()}' as identifier (reserved keyword)";
     * }
     * ```
     */
    public function isKeyword(): bool
    {
        return $this->type->isKeyword();
    }

    /**
     * Checks if this token is an operator.
     *
     * Operators include:
     * - Arithmetic: +, -, *, /
     * - Comparison: ==, ===, <, >
     * - Logical: &&, ||, !
     * - Assignment: =, +=, -=
     *
     * @return bool True if token is an operator
     *
     * @example
     * ```php
     * if ($token->isOperator()) {
     *     echo "Found operator: {$token->value()}";
     * }
     * ```
     */
    public function isOperator(): bool
    {
        return $this->type->isOperator();
    }

    /**
     * Checks if this token is a literal value.
     *
     * Literals include:
     * - Numbers: 123, 45.67
     * - Strings: "hello", 'world'
     * - Booleans: true, false
     * - Null: null
     *
     * @return bool True if token is a literal
     *
     * @example
     * ```php
     * if ($token->isLiteral()) {
     *     echo "Found constant value: {$token->value()}";
     * }
     * ```
     */
    public function isLiteral(): bool
    {
        return $this->type->isLiteral();
    }

    /**
     * Checks if this token is a comment.
     *
     * Comments include:
     * - Single-line: // comment
     * - Multi-line: /* comment *\/
     * - DocBlock: /** @param string $name *\/
     *
     * @return bool True if token is a comment
     *
     * @example
     * ```php
     * if ($token->isComment()) {
     *     echo "Skipping comment";
     *     continue;
     * }
     * ```
     */
    public function isComment(): bool
    {
        return $this->type->isComment();
    }

    /**
     * Checks if this token should be ignored during parsing.
     *
     * Trivia tokens include:
     * - Whitespace: spaces, tabs, newlines
     * - Comments: //, /* *\/, /** *\/
     *
     * Most parsers skip trivia tokens as they don't affect semantics.
     * However, formatters and pretty-printers preserve them.
     *
     * @return bool True if token is trivia (whitespace/comments)
     *
     * @example
     * ```php
     * // Skip trivia during parsing
     * if ($token->isTrivia()) {
     *     continue; // Don't process whitespace/comments
     * }
     * ```
     */
    public function isTrivia(): bool
    {
        return $this->type->isTrivia();
    }

    /**
     * Checks if this token is the end-of-file marker.
     *
     * EOF token marks the end of the token stream. The lexer always
     * appends an EOF token so parsers can detect completion.
     *
     * @return bool True if token is EOF
     *
     * @example
     * ```php
     * while (!$token->isEof()) {
     *     // Process tokens
     *     $token = $lexer->nextToken();
     * }
     * ```
     */
    public function isEof(): bool
    {
        return $this->type === TokenType::T_EOF;
    }

    /**
     * Returns the length of the token value in characters.
     *
     * Useful for:
     * - Position calculations
     * - Column offset tracking
     * - String manipulation
     *
     * Note: This is character count, not byte count (UTF-8 safe).
     *
     * @return int Number of characters in token value
     *
     * @example
     * ```php
     * $token = new Token(TokenType::T_VARIABLE, '$userName', $position);
     * echo $token->length(); // 9
     *
     * $token = new Token(TokenType::T_PLUS, '+', $position);
     * echo $token->length(); // 1
     * ```
     */
    public function length(): int
    {
        return mb_strlen($this->value, 'UTF-8');
    }

    /**
     * Returns a human-readable string representation.
     *
     * Format: "TokenType:value@position"
     * Examples:
     * - "T_VARIABLE:$user@User.php:10:5"
     * - "T_PLUS:+@10:5"
     * - "T_STRING:getUserName@42:10"
     *
     * Useful for debugging and error messages.
     *
     * @return string Human-readable token representation
     *
     * @example
     * ```php
     * echo $token->toString();
     * // Output: "T_VARIABLE:$user@User.php:10:5"
     *
     * echo (string) $token; // Same via __toString()
     * ```
     */
    public function toString(): string
    {
        return sprintf(
            '%s:%s@%s',
            $this->type->value,
            $this->value,
            $this->position->toString()
        );
    }

    /**
     * Magic method for string conversion.
     *
     * Enables using Token in string contexts:
     * - echo $token;
     * - (string) $token;
     * - "{$token}"
     *
     * @return string String representation
     */
    public function __toString(): string
    {
        return $this->toString();
    }

    /**
     * Serializes token to array for JSON/cache.
     *
     * Array structure:
     * ```php
     * [
     *     'type' => 'T_VARIABLE',
     *     'value' => '$user',
     *     'position' => [
     *         'startLine' => 10,
     *         'startColumn' => 5,
     *         'endLine' => 10,
     *         'endColumn' => 10,
     *         'file' => 'User.php',
     *     ],
     * ]
     * ```
     *
     * @return array{type: string, value: string, position: array} Array representation
     * @psalm-return array{type: string, value: string, position: array<string, mixed>}
     * @example
     * ```php
     * $json = json_encode($token->toArray(), JSON_PRETTY_PRINT);
     * file_put_contents('token.json', $json);
     * ```
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type->value,
            'value' => $this->value,
            'position' => $this->position->toArray(),
        ];
    }

    /**
     * Creates a token from array representation (inverse of toArray).
     *
     * @param array{type: string, value: string, position: array{startLine: int, startColumn: int, endLine: int, endColumn: int, file?: string|null}} $data
     *
     * @return self Reconstructed token
     *
     * @throws \InvalidArgumentException If data is invalid
     */
    public static function fromArray(array $data): self
    {
        if (!isset($data['type'], $data['value'], $data['position'])) {
            throw new \InvalidArgumentException('Invalid token data: missing required fields');
        }

        if (!is_array($data['position'])) {
            throw new \InvalidArgumentException('Invalid token data: position must be an array');
        }

        // Validate position array structure before passing to Position::fromArray
        $requiredPosKeys = ['startLine', 'startColumn', 'endLine', 'endColumn'];
        foreach ($requiredPosKeys as $key) {
            if (!array_key_exists($key, $data['position'])) {
                throw new \InvalidArgumentException("Invalid position data: missing required field '{$key}'");
            }
            if (!is_int($data['position'][$key])) {
                throw new \InvalidArgumentException("Invalid position data: '{$key}' must be an integer");
            }
        }

        // Optional 'file' field validation
        // if (
        //     array_key_exists('file', $data['position'])
        //     && $data['position']['file'] !== null
        //     && !is_string($data['position']['file'])
        // ) {
        //     throw new \InvalidArgumentException("Invalid position data: 'file' must be a string or null");
        // }

        return new self(
            type: TokenType::from($data['type']),
            value: $data['value'],
            position: Position::fromArray($data['position']),
        );
    }

    /**
     * Creates an EOF (End Of File) token at the given position.
     *
     * Convenience factory method for creating EOF tokens.
     * Lexers append EOF tokens to mark the end of the token stream.
     *
     * @param PositionContract $position Position after last token
     *
     * @return self EOF token
     *
     * @example
     * ```php
     * $tokens[] = Token::eof(new Position($lastLine, $lastColumn + 1));
     * ```
     */
    public static function eof(PositionContract $position): self
    {
        return new self(
            type: TokenType::T_EOF,
            value: '',
            position: $position,
        );
    }
}
