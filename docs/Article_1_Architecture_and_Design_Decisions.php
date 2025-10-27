<?php

// demo-article-1.php
// Demonstration: Architecture and Design Decisions
// KaririCode\Parser - Article 1 of 5

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

echo "╔════════════════════════════════════════════════════════════╗\n";
echo "║  KaririCode\\Parser - Article 1: Architecture and Design      ║\n";
echo "╚════════════════════════════════════════════════════════════╝\n\n";

// ============================================================================
// DEMO 1.1: Type Safety - Enum vs Constants
// ============================================================================
echo "═══ DEMO 1.1: Type Safety with Enums ═══\n\n";

use KaririCode\Parser\Lexer\TokenType;

// ✅ Type-safe: Enum prevents invalid values
$validType = TokenType::T_VARIABLE;
echo "Type-safe enum: {$validType->value}\n";
echo "Is keyword? " . ($validType->isKeyword() ? 'Yes' : 'No') . "\n";
echo "Is operator? " . ($validType->isOperator() ? 'Yes' : 'No') . "\n\n";

// PHPStan ensures that only valid values can exist
$tokenTypes = [
    TokenType::T_VARIABLE,
    TokenType::T_STRING,
    TokenType::T_FUNCTION,
];

foreach ($tokenTypes as $type) {
    echo "  - {$type->value}: ";
    if ($type->isKeyword()) {
        echo "[KEYWORD] ";
    }
    if ($type->isOperator()) {
        echo "[OPERATOR] ";
    }
    if ($type->isLiteral()) {
        echo "[LITERAL] ";
    }
    echo "\n";
}

echo "\n";

// ============================================================================
// DEMO 1.2: Position Tracking - 1-indexed vs 0-indexed
// ============================================================================
echo "═══ DEMO 1.2: Detailed Position Tracking ═══\n\n";

use KaririCode\Parser\Position;

// Position of a token: $user (5 characters on line 10, column 7)
$position = new Position(
    startLine: 10,
    startColumn: 7,
    endLine: 10,
    endColumn: 11,
    file: 'User.php'
);

echo "Position Details:\n";
echo "  Start: Line {$position->startLine()}, Column {$position->startColumn()}\n";
echo "  End: Line {$position->endLine()}, Column {$position->endColumn()}\n";
echo "  File: {$position->file()}\n";
echo "  ToString: {$position->toString()}\n";
echo "  Multi-line: " . ($position->isMultiLine() ? 'Yes' : 'No') . "\n";
echo "  Length: {$position->length()} characters\n\n";

// Demonstrate position merging
$pos1 = new Position(10, 5, 10, 10);   // $user
$pos2 = new Position(10, 15, 10, 21);  // "Alice"
$merged = $pos1->merge($pos2);

echo "Position Merging:\n";
echo "  Position 1: {$pos1->toString()}\n";
echo "  Position 2: {$pos2->toString()}\n";
echo "  Merged: {$merged->toString()}\n";
echo "  (Represents: \$user = \"Alice\")\n\n";

// ============================================================================
// DEMO 1.3: Imutabilidade - Readonly Properties
// ============================================================================
echo "═══ DEMO 1.3: Immutability with Readonly ═══\n\n";

use KaririCode\Parser\Lexer\Token;

$token = new Token(
    TokenType::T_VARIABLE,
    '$user',
    new Position(1, 7, 1, 11)
);

echo "Original Token:\n";
echo "  Type: {$token->type()->value}\n";
echo "  Value: {$token->value()}\n";
echo "  Position: {$token->position()->toString()}\n\n";

// ❌ Impossible to modify - properties are readonly
// $token->value = 'modified'; // Fatal error!

echo "✓ Token is completely immutable\n";
echo "✓ No property can be modified after construction\n";
echo "✓ Thread-safe by design\n\n";

// ============================================================================
// DEMO 1.4: Comparação - Arrays vs Classes
// ============================================================================
echo "═══ DEMO 1.4: Arrays vs Type-Safe Classes ═══\n\n";

// ❌ Array-based approach (like nikic/php-parser)
$arrayToken = [
    'type' => 'T_VARIABLE',
    'value' => '$user',
    'line' => 10,
    'column' => 7,
];

echo "Array Token:\n";
echo "  No autocomplete\n";
echo "  Typos not detected: \$arrayToken['vlue'] returns null\n";
echo "  PHPStan does not validate structure\n";
echo "  Memory: ~150 bytes\n\n";

// ✅ Class-based approach (KaririCode\Parser)
$classToken = new Token(
    TokenType::T_VARIABLE,
    '$user',
    new Position(10, 7, 10, 11)
);

echo "Class Token:\n";
echo "  ✓ Autocomplete completo\n";
echo "  ✓ Typos cause a compilation error\n";
echo "  ✓ PHPStan validates all types\n";
echo "  ✓ Memory: ~250 bytes\n";
echo "  Trade-off: +100 bytes por type safety\n\n";

// ============================================================================
// DEMO 1.5: Demonstrate token_get_all() as a Foundation
// ============================================================================
echo "═══ DEMO 1.5: token_get_all() as a Foundation ═══\n\n";

$code = '<?php $x = 10 + 20;';

// PHP nativo
$phpTokens = token_get_all($code, TOKEN_PARSE);

echo "PHP Native token_get_all() output:\n";
echo "  Total tokens: " . count($phpTokens) . "\n";
echo "  First 3 tokens (raw):\n";
for ($i = 0; $i < min(3, count($phpTokens)); $i++) {
    if (is_array($phpTokens[$i])) {
        $tokenName = token_name($phpTokens[$i][0]);
        echo "    [$i] {$tokenName}: '{$phpTokens[$i][1]}'\n";
    } else {
        echo "    [$i] String: '{$phpTokens[$i]}'\n";
    }
}

echo "\n  ✓ Implemented in C (fast)\n";
echo "  ✓ Maintained by the PHP core team\n";
echo "  ✓ Handles all edge cases\n";
echo "  ✓ Our strategy: wrap in type-safe classes\n\n";

// ============================================================================
// DEMO 1.6: Trade-off Analysis
// ============================================================================
echo "═══ DEMO 1.6: Trade-off Analysis ═══\n\n";

echo "Build vs Buy Decision:\n\n";

echo "nikic/php-parser (Buy):\n";
echo "  ✓ Maduro e testado\n";
echo "  ✓ Large community\n";
echo "  ✓ Features completas\n";
echo "  ✗ Arrays (no type safety)\n";
echo "  ✗ PHP 5.x architecture\n";
echo "  ✗ Difficult to customize deeply\n\n";

echo "KaririCode\\Parser (Build):\n";
echo "  ✓ Complete type safety\n";
echo "  ✓ PHP 8.4+ architecture\n";
echo "  ✓ Full control\n";
echo "  ✗ High initial investment\n";
echo "  ✗ Continuous maintenance\n";
echo "  ✗ Smaller ecosystem\n\n";

echo "Decisão: Build\n";
echo "Reason: Type safety is a non-negotiable requirement for KaririCode Framework\n";
echo "Expected ROI: 2-3 years through lower maintenance cost\n\n";

// ============================================================================
// DEMO 1.7: Memory Profiling (FIXED)
// ============================================================================
echo "═══ DEMO 1.7: Memory Profiling ═══\n\n";

$memBefore = memory_get_usage();

// Create 1000 tokens - FIX: ensure columns >= 1
$tokens = [];
for ($i = 0; $i < 1000; $i++) {
    $startCol = ($i * 10) + 1; // Ensure >= 1
    $endCol = $startCol + 5;

    $tokens[] = new Token(
        TokenType::T_VARIABLE,
        '$var' . $i,
        new Position(1, $startCol, 1, $endCol)
    );
}

$memAfter = memory_get_usage();
$memUsed = $memAfter - $memBefore;
$bytesPerToken = $memUsed / 1000;

echo "Memory Usage for 1000 Tokens:\n";
echo "  Total: " . number_format($memUsed) . " bytes\n";
echo "  Per token: ~" . round($bytesPerToken) . " bytes\n";
echo "  Overhead vs array: ~" . round($bytesPerToken - 150) . " bytes\n";
echo "  Trade-off: Acceptable for type safety\n\n";

// ============================================================================
// SUMMARY
// ============================================================================
echo "═══════════════════════════════════════════════════════════\n";
echo "SUMMARY - Article 1: Architecture\n";
echo "═══════════════════════════════════════════════════════════\n\n";

echo "Architectural Decisions Demonstrated:\n";
echo "  ✓ Type safety via enums and classes\n";
echo "  ✓ Detailed position tracking (1-indexed)\n";
echo "  ✓ Immutability with readonly\n";
echo "  ✓ Wrapping de token_get_all()\n";
echo "  ✓ Conscious and documented trade-offs\n\n";

echo "Next: Article 2 - Implementing the Lexer\n";
echo "Run: php tests/Article_2_Implementing_the_Lexer.php\n\n";
