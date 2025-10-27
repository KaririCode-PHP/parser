<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use KaririCode\Parser\Lexer\StreamingLexer;
use KaririCode\Parser\Parser\RecursiveDescentParser;

// ==========================================
// DEMO 1: Basic Tokenization
// ==========================================
echo "=== DEMO 1: Tokenization ===\n\n";

$code = '<?php $user = "Alice";';

$lexer = new StreamingLexer();
$tokens = $lexer->tokenize($code);

echo "Code: {$code}\n\n";
echo "Tokens:\n";
foreach ($tokens as $token) {
    printf(
        "  %s: '%s' at %s\n",
        $token->type()->value,
        $token->value(),
        $token->position()->toString()
    );
}

$stats = $lexer->stats();
printf(
    "\nPerformance: %d tokens in %.4fs (%.0f tokens/sec)\n\n",
    $stats['tokenCount'],
    $stats['executionTime'],
    $stats['tokensPerSecond']
);

// ==========================================
// DEMO 2: Basic Parsing
// ==========================================
echo "=== DEMO 2: Parsing ===\n\n";

$parser = new RecursiveDescentParser();
$ast = $parser->parse($code);

echo "AST Type: {$ast->getType()}\n";
// echo "Statements: {$ast->statementCount()}\n";
echo "Position: {$ast->position()}\n\n";

// if ($ast->statementCount() > 0) {
//     echo "First statement:\n";
//     $stmt = $ast->statements()[0];
//     printf("  Type: %s\n", $stmt->getType());
//     printf("  Position: %s\n", $stmt->position());

//     if ($stmt instanceof \KaririCode\Parser\Ast\Node\Expr\Variable) {
//         printf("  Variable: %s\n", $stmt->name());
//     }
// }

$stats = $parser->stats();
printf(
    "\nPerformance: Parsed in %.4fs\n",
    $stats['executionTime']
);

// ==========================================
// DEMO 3: Serialization
// ==========================================
echo "\n=== DEMO 3: Serialization ===\n\n";

$json = json_encode($ast->toArray(), JSON_PRETTY_PRINT);
echo "AST as JSON:\n";
echo $json;
echo "\n\n";

// ==========================================
// DEMO 4: Token Stream Operations
// ==========================================
echo "=== DEMO 4: Token Stream ===\n\n";

use KaririCode\Parser\Parser\TokenStream;

$stream = new TokenStream($tokens);

echo "Stream operations:\n";
printf("  Total tokens: %d\n", count($tokens));
printf("  Current: %s\n", $stream->current()->type()->value);
printf("  Peek(1): %s\n", $stream->peek(1)->type()->value);
printf("  Peek(2): %s\n", $stream->peek(2)->type()->value);

$stream->skipTrivia();
printf("  After skipTrivia: %s\n", $stream->current()->type()->value);
printf("  Is EOF: %s\n", $stream->isEof() ? 'Yes' : 'No');
printf("  Remaining: %d\n\n", $stream->remaining());

// ==========================================
// DEMO 5: Error Recovery
// ==========================================
echo "=== DEMO 5: Error Recovery ===\n\n";

$brokenCode = '<?php $user = '; // Missing value and semicolon

$parser = new RecursiveDescentParser();
$ast = $parser->parse($brokenCode, ['errorRecovery' => true]);

$errors = $parser->errors();
printf("Errors found: %d\n", count($errors));

foreach ($errors as $error) {
    printf(
        "  [%s] %s at %s\n",
        $error->severity()->value,
        $error->getMessage(),
        $error->position()->toString()
    );
}

echo "\n=== All Demos Complete ===\n";
