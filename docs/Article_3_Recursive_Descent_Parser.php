<?php

// demo-article-3.php
// Demonstration: Recursive Descent Parser and AST Construction
// KaririCode\Parser - Article 3 of 5

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

echo "╔════════════════════════════════════════════════════════════╗\n";
echo "║  KaririCode\\Parser - Article 3: Recursive Descent Parser   ║\n";
echo "╚════════════════════════════════════════════════════════════╝\n\n";

use KaririCode\Parser\Parser\RecursiveDescentParser;
use KaririCode\Parser\Parser\TokenStream;
use KaririCode\Parser\Lexer\StreamingLexer;

// ============================================================================
// DEMO 3.1: TokenStream Operations
// ============================================================================
echo "═══ DEMO 3.1: TokenStream Operations ═══\n\n";

$code = '<?php $user = "Alice";';

$lexer = new StreamingLexer();
$tokens = $lexer->tokenize($code);

$stream = new TokenStream($tokens);

echo "TokenStream Methods:\n\n";

echo "1. current(): {$stream->current()->type()->value}\n";
echo "2. peek(1): {$stream->peek(1)->type()->value}\n";
echo "3. peek(2): {$stream->peek(2)->type()->value}\n\n";

echo "4. Advancing stream:\n";
$stream->next();
echo "   After next(): {$stream->current()->type()->value}\n\n";

echo "5. Remaining tokens: {$stream->remaining()}\n";
echo "6. Is EOF? " . ($stream->isEof() ? 'Yes' : 'No') . "\n\n";

// Reset for next demo
$stream = new TokenStream($tokens);
$stream->skipTrivia();
echo "7. After skipTrivia(): {$stream->current()->type()->value}\n\n";

// ============================================================================
// DEMO 3.2: Simple Expression Parsing
// ============================================================================
echo "═══ DEMO 3.2: Parsing Simple Expression ═══\n\n";

$code = '<?php $x = 10;';

$parser = new RecursiveDescentParser();
$ast = $parser->parse($code);

echo "Input: $code\n\n";

echo "AST Structure:\n";
echo "  Type: {$ast->getType()}\n";
echo "  Position: {$ast->position()->toString()}\n";
echo "  Statements: {$ast->statementCount()}\n\n";

if ($ast->statementCount() > 0) {
    $stmt = $ast->statements()[0];
    $pos = $stmt->position();

    echo "First Statement:\n";
    echo "  Type: {$stmt->getType()}\n";
    // ✅ IMPROVEMENT: Always show full range for educational clarity
    echo "  Position: {$pos->startLine()}:{$pos->startColumn()}-{$pos->endLine()}:{$pos->endColumn()}\n";

    if ($stmt instanceof \KaririCode\Parser\Ast\Node\Expr\BinaryOp) {
        echo "  Operator: {$stmt->operator()}\n";
        echo "  Left: {$stmt->left()->getType()} = '{$stmt->left()->name()}'\n";
        echo "  Right: {$stmt->right()->getType()} = {$stmt->right()->value()}\n";
    }
}

echo "\n";

// ============================================================================
// DEMO 3.3: Assignment Expression Parsing
// ============================================================================
echo "═══ DEMO 3.3: Assignment Expression Details ═══\n\n";

$code = '<?php $user = "Alice";';

$parser = new RecursiveDescentParser();
$ast = $parser->parse($code);

echo "Parsing Steps for: $code\n\n";

echo "1. parseProgram() called\n";
echo "   └─ Consumes T_OPEN_TAG\n";
echo "   └─ Calls parseStatement()\n\n";

echo "2. parseStatement() detects T_VARIABLE\n";
echo "   └─ Calls parseExpressionStatement()\n\n";

echo "3. parseExpression() → parseAssignmentExpression()\n";
echo "   └─ Calls parsePrimaryExpression() → Variable\n";
echo "   └─ Detects T_EQUAL\n";
echo "   └─ Recursive call parseAssignmentExpression()\n";
echo "       └─ Calls parsePrimaryExpression() → String\n\n";

// FIX: Correct access to node properties
$stmt = $ast->statements()[0];
if ($stmt instanceof \KaririCode\Parser\Ast\Node\Expr\BinaryOp) {
    $leftNode = $stmt->left();
    $rightNode = $stmt->right();

    echo "4. Creates BinaryOp node\n";
    echo "   └─ Left: Variable('{$leftNode->name()}')\n";
    echo "   └─ Operator: '{$stmt->operator()}'\n";
    echo "   └─ Right: String_('{$rightNode->value()}')\n\n";
}

echo "5. Consumes T_SEMICOLON\n";
echo "6. Returns complete AST\n\n";

// ============================================================================
// DEMO 3.4: Multiple Statements
// ============================================================================
echo "═══ DEMO 3.4: Multiple Statements ═══\n\n";

$code = '<?php 
$x = 10;
$y = 20;
$sum = 30;
';

$parser = new RecursiveDescentParser();
$ast = $parser->parse($code);

echo "Parsing multiple statements:\n\n";
echo "Input:\n";
echo trim($code) . "\n\n";

echo "AST: {$ast->statementCount()} statements\n\n";

foreach ($ast->statements() as $i => $stmt) {
    echo "Statement " . ($i + 1) . ":\n";
    echo "  Type: {$stmt->getType()}\n";
    echo "  Position: {$stmt->position()->toString()}\n";

    if ($stmt instanceof \KaririCode\Parser\Ast\Node\Expr\BinaryOp) {
        $left = $stmt->left();
        $right = $stmt->right();
        echo "  Expression: {$left->name()} = {$right->value()}\n";
    }
    echo "\n";
}

// ============================================================================
// DEMO 3.5: Position Merging in Action
// ============================================================================
echo "═══ DEMO 3.5: Position Merging ═══\n\n";

$code = '<?php $variable = "value";';

$parser = new RecursiveDescentParser();
$ast = $parser->parse($code);

$stmt = $ast->statements()[0];

echo "Demonstrating position merging:\n\n";
echo "Code: $code\n\n";

if ($stmt instanceof \KaririCode\Parser\Ast\Node\Expr\BinaryOp) {
    $left = $stmt->left();
    $right = $stmt->right();

    echo "Left operand position:\n";
    echo "  Start: {$left->position()->startLine()}:{$left->position()->startColumn()}\n";
    echo "  End: {$left->position()->endLine()}:{$left->position()->endColumn()}\n";
    echo "  Text: '{$left->name()}'\n\n";

    echo "Right operand position:\n";
    echo "  Start: {$right->position()->startLine()}:{$right->position()->startColumn()}\n";
    echo "  End: {$right->position()->endLine()}:{$right->position()->endColumn()}\n";
    echo "  Text: '{$right->value()}'\n\n";

    echo "Merged BinaryOp position:\n";
    echo "  Start: {$stmt->position()->startLine()}:{$stmt->position()->startColumn()}\n";
    echo "  End: {$stmt->position()->endLine()}:{$stmt->position()->endColumn()}\n";
    echo "  Spans entire expression\n\n";
}

// ============================================================================
// DEMO 3.6: Right-Associativity of Assignment
// ============================================================================
echo "═══ DEMO 3.6: Right-Associative Assignment ═══\n\n";

$code = '<?php $a = $b = $c = 10;';

$parser = new RecursiveDescentParser();
$ast = $parser->parse($code);

echo "Code: $code\n\n";
echo "Assignment is right-associative: \$a = (\$b = (\$c = 10))\n\n";

echo "AST Structure (right-associative tree):\n";

function printTree($node, $indent = 0)
{
    $spaces = str_repeat('  ', $indent);
    echo $spaces . "- {$node->getType()}";

    if ($node instanceof \KaririCode\Parser\Ast\Node\Expr\Variable) {
        echo " ('{$node->name()}')";
    } elseif ($node instanceof \KaririCode\Parser\Ast\Node\Expr\IntLiteral) {
        echo " ({$node->value()})";
    } elseif ($node instanceof \KaririCode\Parser\Ast\Node\Expr\BinaryOp) {
        echo " ('{$node->operator()}')";
    }

    echo "\n";

    foreach ($node->children() as $key => $child) {
        if ($child instanceof \KaririCode\Parser\Contract\Node) {
            printTree($child, $indent + 1);
        } elseif (is_array($child)) {
            foreach ($child as $c) {
                if ($c instanceof \KaririCode\Parser\Contract\Node) {
                    printTree($c, $indent + 1);
                }
            }
        }
    }
}

$stmt = $ast->statements()[0];
printTree($stmt);

echo "\n";

// ============================================================================
// DEMO 3.7: Parser Statistics
// ============================================================================
echo "═══ DEMO 3.7: Parser Statistics ═══\n\n";

$code = '<?php 
$name = "Alice";
$age = 30;
$active = "yes";
';

$parser = new RecursiveDescentParser();
$ast = $parser->parse($code);

$stats = $parser->stats();

echo "Parser Performance:\n";
echo "  Files processed: {$stats['filesProcessed']}\n";
echo "  Nodes created: {$stats['nodesCreated']}\n";
echo "  Execution time: " . number_format($stats['executionTime'], 6) . "s\n";
echo "  Files per second: " . number_format($stats['filesPerSecond'], 2) . "\n";
echo "  Errors: {$stats['errors']}\n\n";

// ============================================================================
// DEMO 3.8: Error Detection
// ============================================================================
echo "═══ DEMO 3.8: Error Detection ═══\n\n";

$invalidCode = '<?php $x = '; // Missing right operand

$parser = new RecursiveDescentParser();

echo "Parsing invalid code: $invalidCode\n\n";

try {
    $ast = $parser->parse($invalidCode, ['errorRecovery' => false]);
    echo "Parsed successfully (unexpected)\n";
} catch (\Exception $e) {
    echo "✓ Exception caught:\n";
    echo "  Message: {$e->getMessage()}\n";
    echo "  This is expected behavior for invalid syntax\n";
}

echo "\n";

// ============================================================================
// DEMO 3.9: Complex Expression
// ============================================================================
echo "═══ DEMO 3.9: Parsing Complex Expression ═══\n\n";

$code = '<?php $result = 100;';

$parser = new RecursiveDescentParser();
$ast = $parser->parse($code);

echo "Code: $code\n\n";

$stmt = $ast->statements()[0];

echo "Recursive Descent in Action:\n";
echo "  parseProgram()\n";
echo "    └─ parseStatement()\n";
echo "        └─ parseExpressionStatement()\n";
echo "            └─ parseExpression()\n";
echo "                └─ parseAssignmentExpression()\n";
echo "                    ├─ parsePrimaryExpression() → Variable\n";
echo "                    └─ parseAssignmentExpression()\n";
echo "                        └─ parsePrimaryExpression() → IntLiteral\n\n";

echo "Result: BinaryOp connecting Variable and IntLiteral\n\n";

// ============================================================================
// DEMO 3.10: Synchronization Points
// ============================================================================
echo "═══ DEMO 3.10: Synchronization Strategy ═══\n\n";

echo "When parser encounters error, it synchronizes by:\n\n";

echo "1. Skipping tokens until semicolon (;)\n";
echo "   - Marks end of statement\n";
echo "   - Safe recovery point\n\n";

echo "2. Or until declaration keyword:\n";
echo "   - function\n";
echo "   - class\n";
echo "   - interface\n";
echo "   - trait\n\n";

echo "3. Then continues parsing next statement\n";
echo "   - Prevents error cascades\n";
echo "   - Allows multiple errors in one pass\n\n";

// ============================================================================
// SUMMARY
// ============================================================================
echo "═══════════════════════════════════════════════════════════\n";
echo "SUMMARY - Article 3: Parser\n";
echo "═══════════════════════════════════════════════════════════\n\n";

echo "Concepts Demonstrated:\n";
echo "  ✓ TokenStream abstraction\n";
echo "  ✓ Recursive descent parsing\n";
echo "  ✓ Expression parsing (assignments)\n";
echo "  ✓ Primary expressions (variables, literals)\n";
echo "  ✓ Position merging\n";
echo "  ✓ Right-associativity\n";
echo "  ✓ Error detection\n";
echo "  ✓ Statistics collection\n";
echo "  ✓ Synchronization strategy\n\n";

echo "Next: Article 4 - AST Nodes and Visitor Pattern\n";
echo "Run: php tests/Article_4_AST_Nodes_and_Visitor_Pattern.php\n\n";
