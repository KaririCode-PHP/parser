<?php

// demo-article-2.php
// Demonstration: Implementing the Type-Safe Lexer
// KaririCode\Parser - Article 2 of 5

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

echo "╔════════════════════════════════════════════════════════════╗\n";
echo "║  KaririCode\\Parser - Article 2: Type-Safe Lexer          ║\n";
echo "╚════════════════════════════════════════════════════════════╝\n\n";

use KaririCode\Parser\Lexer\StreamingLexer;
use KaririCode\Parser\Lexer\TokenType;
use KaririCode\Parser\Lexer\Token;

// ============================================================================
// DEMO 2.1: Basic Tokenization
// ============================================================================
echo "═══ DEMO 2.1: Basic Tokenization ═══\n\n";

$code = '<?php $user = "Alice";';

$lexer = new StreamingLexer();
$tokens = $lexer->tokenize($code);

echo "Input Code:\n";
echo "  {$code}\n\n";

echo "Generated Tokens:\n";
foreach ($tokens as $i => $token) {
    printf(
        "  [%d] %-30s '%s' at %s\n",
        $i,
        $token->type()->value,
        $token->value(),
        $token->position()->toString()
    );
}

echo "\n";

// ============================================================================
// DEMO 2.2: Position Tracking
// ============================================================================
echo "═══ DEMO 2.2: Precise Position Tracking ═══\n\n";

$multilineCode = '<?php
$x = 10;
$y = 20;
$result = $x + $y;
';

$lexer = new StreamingLexer();
$tokens = $lexer->tokenize($multilineCode);

echo "Multi-line Code:\n";
$lines = explode("\n", $multilineCode);
foreach ($lines as $i => $line) {
    if (!empty($line)) {
        printf("  %d: %s\n", $i + 1, $line);
    }
}
echo "\n";

echo "Tokens with Exact Position:\n";
$significantTokens = array_filter($tokens, fn($t) => !$t->type()->isTrivia() && !$t->isEof());
foreach ($significantTokens as $token) {
    printf(
        "  %-15s at Line %d, Col %2d-%2d: '%s'\n",
        $token->type()->value,
        $token->position()->startLine(),
        $token->position()->startColumn(),
        $token->position()->endColumn(),
        str_replace("\n", "\\n", $token->value())
    );
}

echo "\n";

// ============================================================================
// DEMO 2.3: TokenType Categorization
// ============================================================================
echo "═══ DEMO 2.3: TokenType Categorization ═══\n\n";

$code = '<?php function test($x) { return $x + 10; }';

$lexer = new StreamingLexer();
$tokens = $lexer->tokenize($code);

$categories = [
    'keywords' => [],
    'operators' => [],
    'literals' => [],
    'identifiers' => [],
    'other' => [],
];

foreach ($tokens as $token) {
    $type = $token->type();
    $value = $token->value();

    if ($type->isKeyword()) {
        $categories['keywords'][] = $value;
    } elseif ($type->isOperator()) {
        $categories['operators'][] = $value;
    } elseif ($type->isLiteral()) {
        $categories['literals'][] = $value;
    } elseif ($type === TokenType::T_STRING || $type === TokenType::T_VARIABLE) {
        $categories['identifiers'][] = $value;
    } else {
        $categories['other'][] = $value;
    }
}

echo "Token Categorization:\n";
foreach ($categories as $category => $items) {
    if (!empty($items)) {
        echo "  " . ucfirst($category) . ": " . implode(', ', $items) . "\n";
    }
}

echo "\n";

// ============================================================================
// DEMO 2.4: Trivia Filtering
// ============================================================================
echo "═══ DEMO 2.4: Trivia Filtering (Whitespace/Comments) ═══\n\n";

$codeWithComments = '<?php
// This is a comment
$x = 10; /* inline comment */
# Another comment style
$y = 20;
';

echo "Code with Comments:\n";
echo $codeWithComments . "\n";

// With trivia preserved
$lexerWithTrivia = new StreamingLexer();
$lexerWithTrivia->configure(['preserveComments' => true, 'preserveWhitespace' => true]);
$tokensWithTrivia = $lexerWithTrivia->tokenize($codeWithComments);

echo "Tokens WITH Trivia: " . count($tokensWithTrivia) . " tokens\n";

// Without trivia
$lexerNoTrivia = new StreamingLexer();
$lexerNoTrivia->configure(['preserveComments' => false, 'preserveWhitespace' => false]);
$tokensNoTrivia = $lexerNoTrivia->tokenize($codeWithComments);

echo "Tokens WITHOUT Trivia: " . count($tokensNoTrivia) . " tokens\n\n";

echo "Tokens (no trivia):\n";
foreach ($tokensNoTrivia as $token) {
    if (!$token->isEof()) {
        echo "  - {$token->type()->value}: '{$token->value()}'\n";
    }
}

echo "\n";

// ============================================================================
// DEMO 2.5: Streaming para Arquivos Grandes
// ============================================================================
echo "═══ DEMO 2.5: Streaming (Generator) ═══\n\n";

$largeCode = '<?php ' . str_repeat('$var' . random_int(0, 100) . ' = ' . random_int(0, 1000) . '; ', 50);

echo "Simulating large file: " . strlen($largeCode) . " bytes\n\n";

$lexer = new StreamingLexer();

$memBefore = memory_get_usage();
$count = 0;

// Streaming mode - constant memory
foreach ($lexer->tokenizeStream($largeCode) as $token) {
    $count++;
    // Process token one at a time
    // Memory stays constant
}

$memAfter = memory_get_usage();
$memUsed = $memAfter - $memBefore;

echo "Streaming Results:\n";
echo "  Tokens processed: $count\n";
echo "  Generator overhead: " . number_format($memUsed) . " bytes\n";
echo "  Overhead per token: ~" . round($memUsed / $count) . " bytes\n";
echo "  ✓ Constant memory regardless of file size\n";
echo "  ✓ Tokens garbage collected immediately (not stored)\n\n";

// ============================================================================
// DEMO 2.6: UTF-8 Handling
// ============================================================================
echo "═══ DEMO 2.6: UTF-8 Character Handling ═══\n\n";

$utf8Code = '<?php $emoji = "👨‍💻"; $chinese = "你好";';

$lexer = new StreamingLexer();
$tokens = $lexer->tokenize($utf8Code);

echo "UTF-8 Code: $utf8Code\n\n";

echo "Tokens:\n";
foreach ($tokens as $token) {
    if ($token->type() === TokenType::T_CONSTANT_ENCAPSED_STRING) {
        $fullValue = $token->value();
        $contentOnly = trim($fullValue, '"\''); // Remove quotes

        echo "  String token (with quotes): '{$fullValue}'\n";
        echo "    Full byte length: " . strlen($fullValue) . "\n";
        echo "    Full char length: " . mb_strlen($fullValue, 'UTF-8') . "\n";
        echo "  String content (without quotes): '{$contentOnly}'\n";
        echo "    Content byte length: " . strlen($contentOnly) . "\n";
        echo "    Content char length: " . mb_strlen($contentOnly, 'UTF-8') . "\n";

        // Grapheme clusters (para emoji com ZWJ)
        if (function_exists('grapheme_strlen')) {
            echo "    Grapheme length: " . grapheme_strlen($contentOnly) . "\n";
        }

        echo "    Position: {$token->position()->toString()}\n\n";
    }
}

echo "✓ mb_strlen() handles multi-byte characters\n";
echo "✓ grapheme_strlen() handles emoji with ZWJ correctly\n\n";

// ============================================================================
// DEMO 2.7: Performance Benchmarking
// ============================================================================
echo "═══ DEMO 2.7: Performance Benchmarking ═══\n\n";

$testCases = [
    'Small' => '<?php $x = 10;',
    'Medium' => '<?php ' . str_repeat('$var = "value"; ', 100),
    'Large' => '<?php ' . str_repeat('$var = "value"; ', 1000),
];

$lexer = new StreamingLexer();

echo "Benchmarking Different Code Sizes:\n\n";

foreach ($testCases as $name => $code) {
    $start = hrtime(true);
    $tokens = $lexer->tokenize($code);
    $end = hrtime(true);

    $timeMs = ($end - $start) / 1e6;
    $stats = $lexer->stats();

    printf(
        "  %s: %d tokens in %.2f ms (%.0f tokens/sec)%s\n",
        str_pad($name, 8),
        $stats['tokenCount'],
        $timeMs,
        $stats['tokensPerSecond'] ?? 0,
        $timeMs < 0.1 ? ' (⚠️  too fast for accurate timing)' : ''
    );
}

echo "\n";

// ============================================================================
// DEMO 2.8: Error Recovery
// ============================================================================
echo "═══ DEMO 2.8: Error Recovery ═══\n\n";

$brokenCode = '<?php $x = "unclosed string';

echo "Broken Code: {$brokenCode}\n\n";

$lexerWithRecovery = new StreamingLexer();
$lexerWithRecovery->configure(['errorRecovery' => true]);

try {
    $tokens = $lexerWithRecovery->tokenize($brokenCode);
    echo "✓ Error recovery enabled: Got " . count($tokens) . " tokens\n";
    echo "  (Parser would handle the incomplete syntax)\n\n";
} catch (\Exception $e) {
    echo "✗ Exception: {$e->getMessage()}\n\n";
}

$lexerNoRecovery = new StreamingLexer();
$lexerNoRecovery->configure(['errorRecovery' => false]);

try {
    $tokens = $lexerNoRecovery->tokenize($brokenCode);
    echo "This shouldn't print\n";
} catch (\Exception $e) {
    echo "✓ Error recovery disabled: Exception thrown\n";
    echo "  {$e->getMessage()}\n\n";
}

// ============================================================================
// DEMO 2.9: Token Helpers
// ============================================================================
echo "═══ DEMO 2.9: Token Helper Methods ═══\n\n";

$code = '<?php class X { public function test() {} }';

$lexer = new StreamingLexer();
$tokens = $lexer->tokenize($code);

echo "Testing Token Helper Methods:\n\n";

foreach ($tokens as $token) {
    $type = $token->type();

    if ($token->is(TokenType::T_PUBLIC)) {
        echo "  Found PUBLIC keyword using is() method\n";
    }

    if ($token->isOneOf(TokenType::T_PUBLIC, TokenType::T_PROTECTED, TokenType::T_PRIVATE)) {
        echo "  Found visibility modifier using isOneOf() method\n";
    }

    if ($type->isKeyword()) {
        echo "  Keyword: {$token->value()}\n";
    }
}

echo "\n";

// ============================================================================
// DEMO 2.10: Stats Collection
// ============================================================================
echo "═══ DEMO 2.10: Statistics Collection ═══\n\n";

$code = '<?php $a = 1; $b = 2; $c = $a + $b;';

$lexer = new StreamingLexer();
$tokens = $lexer->tokenize($code);
$stats = $lexer->stats();

echo "Lexer Statistics:\n";
echo "  Token count: " . ($stats['tokenCount'] ?? 0) . "\n";
echo "  Execution time: " . number_format($stats['executionTime'] ?? 0, 6) . "s\n";
echo "  Bytes processed: " . ($stats['bytesProcessed'] ?? 0) . "\n";
echo "  Tokens per second: " . number_format($stats['tokensPerSecond'] ?? 0, 0) . "\n";
echo "  Errors encountered: " . ($stats['errors'] ?? 0) . "\n\n";

// ============================================================================
// SUMMARY
// ============================================================================
echo "═══════════════════════════════════════════════════════════\n";
echo "SUMMARY - Article 2: Lexer\n";
echo "═══════════════════════════════════════════════════════════\n\n";

echo "Features Demonstrated:\n";
echo "  ✓ Complete tokenization\n";
echo "  ✓ Precise position tracking\n";
echo "  ✓ TokenType categorization\n";
echo "  ✓ Configurable trivia filtering\n";
echo "  ✓ Streaming mode (constant memory)\n";
echo "  ✓ UTF-8 handling\n";
echo "  ✓ Performance benchmarking\n";
echo "  ✓ Error recovery\n";
echo "  ✓ Helper methods\n";
echo "  ✓ Stats collection\n\n";

echo "Next: Article 3 - Recursive Descent Parser\n";
echo "Run: php tests/Article_3_Recursive_Descent_Parser.php\n\n";
