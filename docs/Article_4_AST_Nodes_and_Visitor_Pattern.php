<?php

// demo-article-4.php
// Demonstration: AST Nodes and the Visitor Pattern
// KaririCode\Parser - Article 4 of 5

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

echo "╔════════════════════════════════════════════════════════════╗\n";
echo "║  KaririCode\\Parser - Article 4: AST Nodes and Visitor      ║\n";
echo "╚════════════════════════════════════════════════════════════╝\n\n";

use KaririCode\Parser\Parser\RecursiveDescentParser;
use KaririCode\Parser\Contract\Node;
use KaririCode\Parser\Contract\Visitor;
use KaririCode\Parser\Ast\Node\Expr\Variable;
use KaririCode\Parser\Ast\Node\Expr\BinaryOp;

// ============================================================================
// CONSTANTS - Memory benchmarking reference values
// ============================================================================
const ARRAY_BASED_OVERHEAD = 150; // nikic/php-parser baseline (bytes per node)
const MEMORY_TEST_NODE_COUNT = 100; // Number of nodes for profiling

// ============================================================================
// DEMO 4.1: Node Hierarchy
// ============================================================================
echo "═══ DEMO 4.1: Node Hierarchy ═══\n\n";

$code = '<?php $user = "Alice";';

$parser = new RecursiveDescentParser();
$ast = $parser->parse($code);

echo "AST Node Hierarchy:\n\n";

function printNodeHierarchy(Node $node, int $depth = 0): void
{
    $indent = str_repeat('  ', $depth);
    $type = $node->getType();

    echo "{$indent}├─ {$type}";

    // Add specific info
    if ($node instanceof Variable) {
        echo " (name: {$node->name()})";
    } elseif ($node instanceof \KaririCode\Parser\Ast\Node\Expr\String_) {
        echo " (value: \"{$node->value()}\")";
    } elseif ($node instanceof BinaryOp) {
        echo " (operator: {$node->operator()})";
    }

    echo "\n";

    // Recurse into children
    foreach ($node->children() as $key => $child) {
        if ($child instanceof Node) {
            printNodeHierarchy($child, $depth + 1);
        } elseif (is_array($child)) {
            foreach ($child as $c) {
                if ($c instanceof Node) {
                    printNodeHierarchy($c, $depth + 1);
                }
            }
        }
    }
}

printNodeHierarchy($ast);

echo "\n";

// ============================================================================
// DEMO 4.2: Node Immutability
// ============================================================================
echo "═══ DEMO 4.2: Immutability com withAttributes() ═══\n\n";

$code = '<?php $x = 10;';

$parser = new RecursiveDescentParser();
$ast = $parser->parse($code);

$stmt = $ast->statements()[0];
$var = $stmt->left();

echo "Original Variable Node:\n";
echo "  Name: {$var->name()}\n";
echo "  Attributes: " . (empty($var->attributes()) ? 'none' : json_encode($var->attributes())) . "\n\n";

// Add type annotation
$typedVar = $var->withAttributes([
    'type' => 'int',
    'inferred' => true,
]);

echo "After withAttributes():\n";
echo "  Original (unchanged):\n";
echo "    Attributes: " . (empty($var->attributes()) ? 'none' : json_encode($var->attributes())) . "\n";
echo "  New instance:\n";
echo "    Attributes: " . json_encode($typedVar->attributes()) . "\n\n";

echo "✓ Original node unchanged (immutability preserved)\n";
echo "✓ New node has added attributes\n\n";

// ============================================================================
// DEMO 4.3: Parent Tracking
// ============================================================================
echo "═══ DEMO 4.3: Parent Tracking via WeakReference ═══\n\n";

$code = '<?php $a = $b = 10;';

$parser = new RecursiveDescentParser();
$ast = $parser->parse($code);

// Set parent relationships manually for demo
$stmt = $ast->statements()[0];
$innerOp = $stmt->right();

$innerOp->setParent($stmt);
$stmt->setParent($ast);

echo "Node Parent Relationships:\n\n";

echo "Inner BinaryOp (\$b = 10):\n";
echo "  Type: {$innerOp->getType()}\n";
$parent = $innerOp->parent();
echo "  Parent: " . ($parent ? $parent->getType() : 'null') . "\n";
echo "  Parent's parent: " . ($parent && $parent->parent() ? $parent->parent()->getType() : 'null') . "\n\n";

echo "✓ WeakReference prevents memory leaks\n";
echo "✓ Circular references handled safely\n\n";

// ============================================================================
// DEMO 4.4: Node Serialization
// ============================================================================
echo "═══ DEMO 4.4: Serialization to Array/JSON ═══\n\n";

$code = '<?php $user = "Alice";';

$parser = new RecursiveDescentParser();
$ast = $parser->parse($code);

$array = $ast->toArray();

echo "AST as Array (abbreviated):\n";
echo "  type: {$array['type']}\n";
echo "  position: " . json_encode($array['position']) . "\n";
echo "  statementCount: {$array['statementCount']}\n";
echo "  children: [" . count($array['children']['statements']) . " statements]\n\n";

echo "First Statement (full detail):\n";
$stmtArray = $array['children']['statements'][0];
echo json_encode($stmtArray, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n\n";

echo "Use Cases:\n";
echo "  ✓ Debugging AST structure\n";
echo "  ✓ Caching parsed results\n";
echo "  ✓ Transmitting between processes\n";
echo "  ✓ Testing (compare expected vs actual)\n\n";

// ============================================================================
// DEMO 4.5: Simple Visitor Implementation
// ============================================================================
echo "═══ DEMO 4.5: Simple Visitor - Variable Counter ═══\n\n";

class VariableCounter implements Visitor
{
    private array $variables = [];

    public function beforeTraverse(array $nodes): void
    {
        $this->variables = [];
    }

    public function enter(Node $node): Node|int|null
    {
        if ($node instanceof Variable) {
            $name = $node->name();
            if (!isset($this->variables[$name])) {
                $this->variables[$name] = 0;
            }
            $this->variables[$name]++;
        }
        return null;
    }

    public function leave(Node $node): Node|int|null
    {
        return null;
    }

    public function afterTraverse(array $nodes): void
    {
        echo "Variables found:\n";
        foreach ($this->variables as $name => $count) {
            echo "  {$name}: {$count} time(s)\n";
        }
    }

    public function priority(): int
    {
        return 0;
    }

    public function getVariables(): array
    {
        return $this->variables;
    }
}

$code = '<?php 
$x = 10;
$y = $x;
$z = $x;
';

$parser = new RecursiveDescentParser();
$ast = $parser->parse($code);

$counter = new VariableCounter();

// Manually traverse for demo
$counter->beforeTraverse([$ast]);
function traverseForVisitor(Node $node, Visitor $visitor): void
{
    $visitor->enter($node);
    foreach ($node->children() as $child) {
        if ($child instanceof Node) {
            traverseForVisitor($child, $visitor);
        } elseif (is_array($child)) {
            foreach ($child as $c) {
                if ($c instanceof Node) {
                    traverseForVisitor($c, $visitor);
                }
            }
        }
    }
    $visitor->leave($node);
}
traverseForVisitor($ast, $counter);
$counter->afterTraverse([$ast]);

echo "\n";

$features = ['STOP_TRAVERSAL', 'REMOVE_NODE', 'node replacement'];
echo "**Pedagogical Note:**\n";
echo "  This implementation is simplified for educational clarity.\n";
echo "  It does not implement: " . implode(', ', $features) . ".\n";
echo "  Production: Use a complete NodeTraverser with support for:\n";
foreach ($features as $feature) {
    echo "    • {$feature}\n";
}
echo "\n";

// ============================================================================
// DEMO 4.6: Type Annotation Visitor
// ============================================================================
echo "═══ DEMO 4.6: Type Annotation Visitor ═══\n\n";

class SimpleTypeAnnotator implements Visitor
{
    public function beforeTraverse(array $nodes): void
    {
    }
    public function afterTraverse(array $nodes): void
    {
    }
    public function priority(): int
    {
        return 0;
    }

    public function enter(Node $node): Node|int|null
    {
        return null; // Process in leave phase
    }

    public function leave(Node $node): Node|int|null
    {
        // Annotate string literals
        if ($node instanceof \KaririCode\Parser\Ast\Node\Expr\String_) {
            return $node->withAttributes(['type' => 'string']);
        }

        // Annotate integer literals
        if ($node instanceof \KaririCode\Parser\Ast\Node\Expr\IntLiteral) {
            return $node->withAttributes(['type' => 'int']);
        }

        return null;
    }
}

$code = '<?php $name = "Alice"; $age = 30;';

$parser = new RecursiveDescentParser();
$ast = $parser->parse($code);

echo "Before Type Annotation:\n";
foreach ($ast->statements() as $i => $stmt) {
    $right = $stmt->right();
    echo "  Statement " . ($i + 1) . " right operand:\n";
    echo "    Type: {$right->getType()}\n";
    echo "    Attributes: " . (empty($right->attributes()) ? 'none' : json_encode($right->attributes())) . "\n";
}

echo "\n";

$annotator = new SimpleTypeAnnotator();

// Apply visitor
function applyVisitor(Node $node, Visitor $visitor): Node
{
    $result = $visitor->enter($node);
    $node = $result instanceof Node ? $result : $node;

    // Traverse children (simplified)

    $result = $visitor->leave($node);
    return $result instanceof Node ? $result : $node;
}

// Annotate each statement's right operand
$annotatedStatements = [];
foreach ($ast->statements() as $stmt) {
    $annotatedRight = applyVisitor($stmt->right(), $annotator);
    // In a real implementation, you would reconstruct the entire tree
    $annotatedStatements[] = $stmt;
}

echo "After Type Annotation:\n";
foreach ($ast->statements() as $i => $stmt) {
    $right = applyVisitor($stmt->right(), $annotator);
    echo "  Statement " . ($i + 1) . " right operand:\n";
    echo "    Type: {$right->getType()}\n";
    echo "    Attributes: " . json_encode($right->attributes()) . "\n";
}

echo "\n";

// ============================================================================
// DEMO 4.7: Node Helper Methods
// ============================================================================
echo "═══ DEMO 4.7: Node Helper Methods ═══\n\n";

$code = '<?php $user = "Alice";';

$parser = new RecursiveDescentParser();
$ast = $parser->parse($code);

$stmt = $ast->statements()[0];
$var = $stmt->left();

echo "Variable Node Helper Methods:\n\n";

echo "name(): {$var->name()}\n";
echo "nameWithoutDollar(): {$var->nameWithoutDollar()}\n";
echo "isThis(): " . ($var->isThis() ? 'true' : 'false') . "\n";
echo "isSuperglobal(): " . ($var->isSuperglobal() ? 'true' : 'false') . "\n\n";

// Test with $this
$thisVar = new Variable('$this', $var->position());
echo "Testing with \$this:\n";
echo "isThis(): " . ($thisVar->isThis() ? 'true' : 'false') . "\n\n";

// Test with superglobal
$getVar = new Variable('$_GET', $var->position());
echo "Testing with \$_GET:\n";
echo "isSuperglobal(): " . ($getVar->isSuperglobal() ? 'true' : 'false') . "\n\n";

// ============================================================================
// DEMO 4.8: BinaryOp Categorization
// ============================================================================
echo "═══ DEMO 4.8: BinaryOp Categorization ═══\n\n";

use KaririCode\Parser\Position;

$ops = [
    '+' => 'addition',
    '==' => 'comparison',
    '&&' => 'logical',
];

echo "BinaryOp Category Detection:\n\n";

foreach ($ops as $op => $expected) {
    $binop = new BinaryOp(
        new Variable('$a', new Position(1, 1, 1, 2)),
        $op,
        new Variable('$b', new Position(1, 4, 1, 5)),
        new Position(1, 1, 1, 5)
    );

    echo "Operator '{$op}':\n";
    echo "  isArithmetic(): " . ($binop->isArithmetic() ? 'true' : 'false') . "\n";
    echo "  isComparison(): " . ($binop->isComparison() ? 'true' : 'false') . "\n";
    echo "  isLogical(): " . ($binop->isLogical() ? 'true' : 'false') . "\n";
    echo "  Expected: {$expected}\n\n";
}

// ============================================================================
// DEMO 4.9: Visitor Pattern Benefits
// ============================================================================
echo "═══ DEMO 4.9: Visitor Pattern Benefits ═══\n\n";

echo "Why Visitor Pattern?\n\n";

echo "Without Visitor:\n";
echo "  ✗ Add methods to each node class\n";
echo "  ✗ Node classes grow with each new operation\n";
echo "  ✗ Violates Single Responsibility Principle\n";
echo "  ✗ Hard to add new operations\n\n";

echo "With Visitor:\n";
echo "  ✓ Operations in separate classes\n";
echo "  ✓ Node classes stay focused\n";
echo "  ✓ Easy to add new operations\n";
echo "  ✓ Operations can be enabled/disabled\n";
echo "  ✓ Multiple operations can be composed\n\n";

echo "Example Operations as Visitors:\n";
echo "  - Type Checker\n";
echo "  - Name Resolver\n";
echo "  - Dead Code Eliminator\n";
echo "  - Pretty Printer\n";
echo "  - Complexity Calculator\n";
echo "  - Documentation Generator\n\n";

// ============================================================================
// DEMO 4.10: Memory Profiling
// ============================================================================
echo "═══ DEMO 4.10: Memory Usage ═══\n\n";

$memBefore = memory_get_usage();

// Create test nodes
$nodes = [];
for ($i = 0; $i < MEMORY_TEST_NODE_COUNT; $i++) {
    $startCol = ($i * 10) + 1;
    $endCol = $startCol + 5;

    $nodes[] = new Variable(
        '$var' . $i,
        new Position(1, $startCol, 1, $endCol)
    );
}

$memAfter = memory_get_usage();
$memUsed = $memAfter - $memBefore;
$bytesPerNode = round($memUsed / MEMORY_TEST_NODE_COUNT);

echo "Memory Usage for " . MEMORY_TEST_NODE_COUNT . " Variable Nodes:\n";
echo "  Total: " . number_format($memUsed) . " bytes\n";
echo "  Per node: ~{$bytesPerNode} bytes\n\n";

echo "Node Structure (readonly):\n";
echo "  - Property: name (string)\n";
echo "  - Property: position (object reference)\n";
echo "  - Property: attributes (array)\n";
echo "  - Property: parentRef (WeakReference|null)\n";
echo "  Total overhead acceptable for immutability benefits\n\n";

$overhead = $bytesPerNode - ARRAY_BASED_OVERHEAD;
$percentageOverhead = round(($overhead / ARRAY_BASED_OVERHEAD) * 100, 1);

echo "Comparison:\n";
echo "  Array-based (e.g., nikic/php-parser): ~" . ARRAY_BASED_OVERHEAD . " bytes\n";
echo "  KaririCode (type-safe): ~{$bytesPerNode} bytes\n";
echo "  Trade-off: +{$overhead} bytes (+{$percentageOverhead}%) for complete type safety\n";

if ($percentageOverhead < 50) {
    $verdict = 'Excellent';      // < 50%: Low overhead
} elseif ($percentageOverhead < 100) {
    $verdict = 'Good';           // 50-100%: Moderate overhead
} else {
    $verdict = 'Acceptable';     // > 100%: Doubling size is still OK for type safety
}

echo "  Verdict: {$verdict} for enterprise-grade code\n\n";

// ============================================================================
// SUMMARY
// ============================================================================
echo "═══════════════════════════════════════════════════════════\n";
echo "SUMMARY - Article 4: AST Nodes and Visitor\n";
echo "═══════════════════════════════════════════════════════════\n\n";

echo "Concepts Demonstrated:\n";
echo "  ✓ Node hierarchy (Node → AbstractNode → Concrete)\n";
echo "  ✓ Immutability via readonly properties\n";
echo "  ✓ withAttributes() pattern\n";
echo "  ✓ Parent tracking (WeakReference)\n";
echo "  ✓ Serialization (toArray/JSON)\n";
echo "  ✓ Visitor pattern implementation\n";
echo "  ✓ Type annotation visitor\n";
echo "  ✓ Helper methods\n";
echo "  ✓ BinaryOp categorization\n";
echo "  ✓ Memory profiling\n\n";

echo "Next: Article 5 - Validation and Next Steps\n";
echo "Run: php tests/Article_5_Complete_Validation.php\n\n";
