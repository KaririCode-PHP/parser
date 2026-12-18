# Tutorial: build a checker for debugging leftovers

In this tutorial you build a small program that reads PHP source, reports its
syntax errors with their line and column, and lists the calls to debugging
functions such as `var_dump()` and `print_r()` that should not reach
production. On the way you use the four parts of the parser that most tools
need: `PhpParser`, the diagnostics, the syntax tree and a visitor.

You need PHP 8.4 or later, Composer and a terminal. You do not need to know how
a parser works; [How the parser works](../explanation/how-the-parser-works.md)
explains it when you want to know.

## 1. Install the parser

Create a directory for the checker and add the package:

```bash
mkdir checker && cd checker
composer require kariricode/parser
```

The examples of steps 2 to 5 leave out the two lines every script starts
with. To run one, save it in that directory as `step.php` with these two
lines on top, then run `php step.php`:

```php
<?php
require 'vendor/autoload.php';
```

An `assert()` in an example states what the parser returns. With
`zend.assertions=1`, the setting of PHP's development configuration, a script
stops at an assertion that does not hold.

## 2. Parse a string

`PhpParser::parse()` takes PHP source and returns a `ParseResult`:

```php
use KaririCode\Parser\Core\Parser\PhpParser;

$result = (new PhpParser())->parse('<?php echo "Hello";');

assert($result->ast !== null);           // the syntax tree
assert($result->hasErrors() === false);  // no syntax error
```

`parse()` does not throw on invalid code: what is wrong comes back as
diagnostics, next to the tree. The source is a string, so the parser reads no
file and runs none of the code.

## 3. Read the errors

Here is a function with a semicolon missing at the end of line 3:

```php
use KaririCode\Parser\Core\Diagnostic\DefaultDiagnosticFormatter;
use KaririCode\Parser\Core\Parser\PhpParser;

$source = <<<'PHP'
<?php
function total(array $items) {
    $sum = 0
    foreach ($items as $item) {
        $sum += $item;
    }
    return $sum;
}
PHP;

$result = (new PhpParser())->parse($source);
$errors = $result->diagnostics->errors();

assert(count($errors) === 1);
assert($errors[0]->code === 9610);
assert($errors[0]->span->start->line === 4);
assert($errors[0]->span->start->column === 4);   // columns count from 0

$formatter = new DefaultDiagnosticFormatter();

assert($formatter->format($errors[0], $source) === "Error[9610] Expected Semicolon, got 'foreach' at 4:5 (Parse)");
assert($result->ast !== null);                   // the tree is still there
```

Three things to notice:

- The error is on line 4, not line 3. The parser reports a problem where it
  finds it: `$sum = 0` followed by a line break could still continue, and
  only `foreach` shows that the statement has ended without its semicolon.
- A position has a line counted from 1 and a column counted from 0, as byte
  offsets are. The formatter adds 1 to the column, as editors show it.
- The tree is not null. The parser repaired the statement by inserting the
  semicolon, and it records the repair as a hint (code 9600, in
  `$result->diagnostics->all()`). A tool for an editor can keep working on
  a file while it is being typed;
  [Why a broken file still has a tree](../explanation/error-recovery.md)
  explains how.

Every diagnostic has a code. The codes are stable, and the
[error-code ranges](../SPEC/SPEC-001-error-code-ranges.md) say which pass
reports which range; the message text follows PHP's own compiler and may
change between releases.

## 4. Look at the tree

`NodeDumper` prints a tree one node per line, which is the quickest way to see
what the parser built:

```php
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Visitor\NodeDumper;

$ast = (new PhpParser())->parse('<?php echo strlen($name);')->ast;

assert($ast !== null);
assert(rtrim((new NodeDumper())->dump($ast)) === <<<'TREE'
Block @ 1:6–1:25
  Echo_ @ 1:6–1:25
    FunctionCall @ 1:11–1:24
      Name @ 1:11–1:17
      Variable @ 1:18–1:23
TREE);
```

Each line is a node: its kind, then where it starts and ends, as
`line:column` with the column counted from 0. The file is a `Block` of
statements; the `echo` statement holds the call; the call holds the name of
the function and its argument. Kinds named after a PHP keyword end with an
underscore: `Echo_`, `Function_`, `Return_`.

Each node is an object of a class of `KaririCode\Parser\Core\AST`: the call is a
`FunctionCallNode`, whose `callee()` is the `NameNode` of `strlen` and whose
`arguments()` hold the `VariableNode` of `$name`. Nodes are immutable, so a
tree can be shared and read by several tools at once.

## 5. Find the calls with a visitor

A visitor is an object that `NodeTraverser` calls for every node of a tree:
`enterNode()` on the way down, `leaveNode()` on the way up. This one collects
the calls of debugging functions:

```php
use KaririCode\Parser\Contract\NodeVisitor;
use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Visitor\NodeTraverser;

final class DebugCallFinder implements NodeVisitor
{
    private const array FUNCTIONS = ['var_dump', 'print_r', 'var_export', 'dd', 'dump'];

    /** @var list<array{function: string, line: int}> */
    public array $calls = [];

    public function enterNode(Node $node): ?Node
    {
        if ($node instanceof FunctionCallNode && $node->callee() instanceof NameNode) {
            $function = strtolower(ltrim($node->callee()->name(), '\\'));

            if (in_array($function, self::FUNCTIONS, true)) {
                $this->calls[] = ['function' => $function, 'line' => $node->span()->start->line];
            }
        }

        return null;
    }

    public function leaveNode(Node $node): ?Node
    {
        return null;
    }
}

$source = <<<'PHP'
<?php
print_r($order);
\VAR_DUMP($total);
echo strlen('ok');
$log('done');
PHP;

$ast = (new PhpParser())->parse($source)->ast;
assert($ast !== null);

$finder = new DebugCallFinder();
(new NodeTraverser())->addVisitor($finder)->traverse($ast);

assert($finder->calls === [
    ['function' => 'print_r', 'line' => 2],
    ['function' => 'var_dump', 'line' => 3],
]);
```

What the visitor relies on:

- A call by name has a `NameNode` as its callee; `$log('done')` has a
  `VariableNode` and is skipped.
- A name keeps its spelling in the source. PHP function names are
  case-insensitive and a leading backslash only marks a name as fully
  qualified, so the visitor lowercases the name and trims the backslash
  before it compares. `App\dd()` stays `app\dd` and is not reported: it is
  another function.
- Returning `null` keeps the node as it is. Returning a node replaces it, and
  the traverser rebuilds the parents around the replacement without changing
  the original tree: [Rewrite code](../how-to/rewrite-code.md) does that.

## 6. Put it together

Save this as `check.php`:

```php
<?php

declare(strict_types=1);

require 'vendor/autoload.php';

use KaririCode\Parser\Contract\NodeVisitor;
use KaririCode\Parser\Core\AST\Expr\FunctionCallNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Visitor\NodeTraverser;

/** Collects the calls of debugging functions, with the line each one is on. */
final class DebugCallFinder implements NodeVisitor
{
    private const array FUNCTIONS = ['var_dump', 'print_r', 'var_export', 'dd', 'dump'];

    /** @var list<array{function: string, line: int}> */
    public array $calls = [];

    public function enterNode(Node $node): ?Node
    {
        if ($node instanceof FunctionCallNode && $node->callee() instanceof NameNode) {
            $function = strtolower(ltrim($node->callee()->name(), '\\'));

            if (in_array($function, self::FUNCTIONS, true)) {
                $this->calls[] = ['function' => $function, 'line' => $node->span()->start->line];
            }
        }

        return null;
    }

    public function leaveNode(Node $node): ?Node
    {
        return null;
    }
}

/** @return list<string> One line per problem: where it is, then what is wrong. */
function check(string $source): array
{
    $result = (new PhpParser())->parse($source);
    $problems = [];

    foreach ($result->diagnostics->errors() as $error) {
        $start = $error->span->start;
        $problems[] = sprintf('%d:%d error %d: %s', $start->line, $start->column + 1, $error->code, $error->message);
    }

    if ($result->ast !== null) {
        $finder = new DebugCallFinder();
        (new NodeTraverser())->addVisitor($finder)->traverse($result->ast);

        foreach ($finder->calls as $call) {
            $problems[] = sprintf('%d: debugging call %s()', $call['line'], $call['function']);
        }
    }

    return $problems;
}

const SAMPLE = <<<'PHP'
<?php
function total(array $items) {
    $sum = 0
    foreach ($items as $item) {
        $sum += $item;
    }
    var_dump($sum);
    return $sum;
}
PHP;

$path = $argv[1] ?? null;
$source = $path === null ? SAMPLE : file_get_contents($path);

if ($source === false) {
    fwrite(STDERR, "Cannot read {$path}\n");
    exit(2);
}

$problems = check($source);

foreach ($problems as $problem) {
    echo $problem, PHP_EOL;
}

echo count($problems) === 0 ? 'No problems found.' : count($problems) . ' problems found.', PHP_EOL;
```

Without an argument it checks the sample at the end of the script:

```bash
php check.php
```

```text
4:5 error 9610: Expected Semicolon, got 'foreach'
7: debugging call var_dump()
2 problems found.
```

Give it a file to check one of yours: `php check.php src/Order.php`.

## What you built

A program that parses without running anything, reports each syntax error
with its code and position, and walks the tree to find what you are looking
for. Most tools built on the parser have that shape; they differ in what
their visitors look for and in what they do with the tree.

## Next steps

- [Report errors to an editor](../how-to/report-errors-to-an-editor.md):
  the same diagnostics as LSP diagnostics, with the positions an editor
  expects.
- [Rewrite code](../how-to/rewrite-code.md): replace nodes and print the
  tree back as PHP.
- [Check code against a PHP version](../how-to/check-for-a-php-version.md):
  the syntax of PHP 8.4, 8.5 or 8.6, and the compile-time checks of PHP's
  compiler.
- [Parse untrusted code](../how-to/parse-untrusted-code.md): limits on what
  one parse may use.
- [How the parser works](../explanation/how-the-parser-works.md): the
  passes, the tree and the diagnostics, and why they are built that way.
