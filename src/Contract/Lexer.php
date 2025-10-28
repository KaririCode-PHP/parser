<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use Generator;
use InvalidArgumentException;
use KaririCode\Parser\Lexer\Token;
use RuntimeException;

/**
 * Lexer interface for tokenizing PHP source code.
 *
 * The lexer (lexical analyzer) is the first phase of parsing, converting raw source code
 * into a stream of tokens. Each token represents a meaningful unit:
 * - Keywords: 'function', 'class', 'if'
 * - Operators: '+', '-', '=='
 * - Identifiers: variable names, function names
 * - Literals: strings, numbers, booleans
 * - Symbols: '(', ')', '{', '}'
 *
 * KaririCode\Parser Lexer Goals:
 * - Performance: 10,000+ tokens/sec (3x faster than regex-based)
 * - Memory efficiency: Stream-based (<10MB for 100,000 tokens)
 * - Error recovery: Continue tokenizing on invalid input
 * - Position tracking: Precise line/column for all tokens
 * - PHP 8.4+ support: All modern syntax
 *
 * Implementation Strategy:
 * - Use token_get_all() as base (fastest PHP tokenizer)
 * - Wrap in type-safe Token objects
 * - Add streaming support for large files
 * - Implement error recovery for partial syntax
 *
 * @example Basic Tokenization
 * ```php
 * $lexer = new StreamingLexer();
 * $tokens = $lexer->tokenize('<?php $user = "Alice";');
 *
 * foreach ($tokens as $token) {
 *     echo "{$token->type()->name}: {$token->value()}\n";
 * }
 * // Output:
 * // T_OPEN_TAG: <?php
 * // T_VARIABLE: $user
 * // T_EQUAL: =
 * // T_CONSTANT_ENCAPSED_STRING: "Alice"
 * // T_SEMICOLON: ;
 * ```
 *
 * @example Streaming Large Files
 * ```php
 * $lexer = new StreamingLexer(chunkSize: 8192); // 8KB chunks
 * $stream = $lexer->tokenizeStream('/path/to/large-file.php');
 *
 * foreach ($stream as $token) {
 *     // Process token immediately
 *     // Memory usage stays constant at ~10MB
 * }
 * ```
 *
 * @example Error Recovery
 * ```php
 * $lexer = new ErrorRecoveryLexer();
 * $code = '<?php $user = "unclosed string...';
 *
 * $result = $lexer->tokenize($code);
 * // Returns partial tokens + error markers
 * ```
 * @package KaririCode\Parser\Contract
 * @author  Walmir Silva <walmir.silva@kariricode.org>
 * @link    https://kariricode.org/parser
 * @since   1.0.0
 *
 * @see Token Individual token representation
 * @see TokenType Enum of all token types
 * @see Parser Parser that consumes tokens
 */
interface Lexer
{
    /**
     * Tokenizes PHP source code into an array of tokens.
     *
     * This is the primary method for converting source code into tokens. It:
     * - Scans the entire input
     * - Creates Token objects for each lexical unit
     * - Tracks positions (line/column) for all tokens
     * - Handles PHP 8.4+ syntax
     *
     * Token Stream Guarantees:
     * - Complete: All source code is tokenized (no gaps)
     * - Ordered: Tokens appear in source order
     * - Positioned: Each token has accurate position data
     * - Type-safe: Each token has a valid TokenType
     *
     * Performance:
     * - Speed: ~10,000 tokens/sec (depends on input complexity)
     * - Memory: O(n) where n is token count (~200 bytes/token)
     * - Allocation: Single array allocation for all tokens
     *
     * @param string $code PHP source code to tokenize
     *
     * @return array<Token> Array of tokens in source order
     *
     * @throws LexingException If tokenization fails unrecoverably
     *
     * @example Simple Code
     * ```php
     * $tokens = $lexer->tokenize('<?php echo "Hello";');
     * // Returns: [T_OPEN_TAG, T_ECHO, T_CONSTANT_ENCAPSED_STRING, T_SEMICOLON]
     * ```
     *
     * @example Complex Code
     * ```php
     * $code = <<<'PHP'
     * <?php
     * class User {
     *     public function __construct(
     *         private string $name
     *     ) {}
     * }
     * PHP;
     *
     * $tokens = $lexer->tokenize($code);
     * // Returns: 20+ tokens representing the class
     * ```
     *
     */
    public function tokenize(string $code): array;

    /**
     * Tokenizes PHP source code as a lazy stream (generator).
     *
     * For large files (>1MB), tokenizeStream() provides memory-efficient tokenization:
     * - Yields tokens one at a time (lazy evaluation)
     * - Constant memory usage (~10MB regardless of file size)
     * - Early termination support (stop iteration anytime)
     *
     * Streaming Guarantees:
     * - Same token output as tokenize()
     * - Tokens yielded in order
     * - Positions remain accurate
     *
     * Trade-offs:
     * - PRO: Constant memory (great for large files)
     * - PRO: Can stop early (search use cases)
     * - CON: 10-20% slower than tokenize() (generator overhead)
     * - CON: Cannot seek backward (forward-only iteration)
     *
     * @param string $code PHP source code to tokenize
     *
     * @return Generator<Token> Lazy stream of tokens
     *
     * @throws LexingException If tokenization fails unrecoverably
     *
     * @example Stream Large File
     * ```php
     * foreach ($lexer->tokenizeStream($bigCode) as $token) {
     *     if ($token->type() === TokenType::T_FUNCTION) {
     *         echo "Found function at line {$token->position()->startLine()}\n";
     *     }
     * }
     * // Memory usage: ~10MB (constant, regardless of file size)
     * ```
     *
     * @example Early Termination
     * ```php
     * foreach ($lexer->tokenizeStream($code) as $token) {
     *     if ($token->type() === TokenType::T_CLASS) {
     *         $className = $this->parseClassName($token);
     *         break; // Stop after finding first class
     *     }
     * }
     * ```
     */
    public function tokenizeStream(string $code): Generator;

    /**
     * Tokenizes a file by its path (convenience method).
     *
     * Automatically handles:
     * - File reading
     * - Encoding detection (UTF-8 assumed)
     * - Path normalization
     * - Error handling (file not found, permissions)
     *
     * Uses streaming internally for files >1MB.
     *
     * @param string $filePath Path to PHP file
     *
     * @return array<Token> Array of tokens from the file
     *
     * @throws InvalidArgumentException If file doesn't exist
     * @throws RuntimeException If file can't be read
     * @throws LexingException If tokenization fails
     *
     * @example
     * ```php
     * $tokens = $lexer->tokenizeFile('/path/to/User.php');
     * ```
     */
    public function tokenizeFile(string $filePath): array;

    /**
     * Checks if the lexer can recover from syntax errors.
     *
     * Error-recovering lexers continue tokenizing after encountering invalid syntax,
     * inserting error tokens where problems occur. This enables:
     * - IDE support: Show errors without blocking autocomplete
     * - Partial parsing: Extract what's valid from broken code
     * - Better diagnostics: Multiple errors in one pass
     *
     * @return bool True if lexer supports error recovery
     *
     * @example
     * ```php
     * if ($lexer->supportsErrorRecovery()) {
     *     $tokens = $lexer->tokenize($potentiallyBrokenCode);
     *     // Will return partial tokens even if syntax is invalid
     * }
     * ```
     */
    public function supportsErrorRecovery(): bool;

    /**
     * Returns the PHP version being targeted for tokenization.
     *
     * Different PHP versions have different syntax rules:
     * - PHP 8.0: Attributes (#[...])
     * - PHP 8.1: Enums, readonly properties
     * - PHP 8.2: true/false/null as standalone types
     * - PHP 8.3: Typed class constants
     * - PHP 8.4: Property hooks, asymmetric visibility
     *
     * The lexer adjusts tokenization based on this version.
     *
     * @return string PHP version (e.g., '8.4', '8.3')
     *
     * @example
     * ```php
     * echo $lexer->phpVersion(); // '8.4'
     *
     * // Use version-specific syntax
     * if (version_compare($lexer->phpVersion(), '8.4', '>=')) {
     *     // Can use property hooks
     * }
     * ```
     */
    public function phpVersion(): string;

    /**
     * Configures lexer options.
     *
     * Available options:
     * - 'preserveWhitespace': bool - Keep T_WHITESPACE tokens (default: false)
     * - 'preserveComments': bool - Keep T_COMMENT tokens (default: true)
     * - 'chunkSize': int - Streaming chunk size in bytes (default: 8192)
     * - 'errorRecovery': bool - Enable error recovery (default: true)
     *
     * @param array<string, mixed> $options Configuration options
     *
     * @return static Returns self for fluent interface
     *
     * @example
     * ```php
     * $lexer = (new StreamingLexer())
     *     ->configure([
     *         'preserveWhitespace' => true,  // Keep whitespace tokens
     *         'preserveComments' => false,   // Strip comments
     *         'chunkSize' => 16384,          // 16KB chunks
     *     ]);
     * ```
     */
    public function configure(array $options): static;

    /**
     * Returns lexer statistics for performance analysis.
     *
     * Statistics include:
     * - 'tokenCount': int - Total tokens generated
     * - 'executionTime': float - Seconds spent tokenizing
     * - 'bytesProcessed': int - Total source code bytes
     * - 'tokensPerSecond': float - Throughput metric
     * - 'errors': int - Number of errors encountered
     *
     * @return array<string, int|float> Statistics array
     *
     * @example
     * ```php
     * $tokens = $lexer->tokenize($code);
     * $stats = $lexer->stats();
     *
     * echo "Processed {$stats['tokenCount']} tokens ";
     * echo "in {$stats['executionTime']}s ";
     * echo "({$stats['tokensPerSecond']} tokens/sec)\n";
     * ```
     */
    public function stats(): array;
}
