# How to rewrite code

Find the code you want to change with a visitor, then either edit the source
text at the positions the tree gives (the layout and the comments stay as they
are) or replace nodes and print the whole tree back as PHP. The examples
replace `new DateTime(...)` with `new \DateTimeImmutable(...)`, a change that
needs the names resolved: `DateTime` may be imported under another name, and
inside a namespace it may not be PHP's class at all.

## Resolve the names first

A `NameNode` keeps the name as the source spells it. `NameResolver`, run as a
visitor, records the fully qualified name in the node's `resolvedName`
attribute, following the namespace and the `use` imports, when it differs from
the spelling:

```php
use KaririCode\Parser\Contract\NodeVisitor;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\NewNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Visitor\NameResolver;
use KaririCode\Parser\Core\Visitor\NodeTraverser;

final class NewFinder implements NodeVisitor
{
    /** @var list<array{written: string, resolved: string}> */
    public array $found = [];

    public function enterNode(Node $node): ?Node
    {
        return null;
    }

    public function leaveNode(Node $node): ?Node
    {
        if ($node instanceof NewNode && $node->class_() instanceof NameNode) {
            $name = $node->class_();
            $this->found[] = ['written' => $name->name(), 'resolved' => ltrim($name->attribute('resolvedName') ?? $name->name(), '\\')];
        }

        return null;
    }
}

$source = <<<'PHP'
<?php
namespace App\Billing;

use DateTime as Clock;

$issued = new Clock('2026-12-01');
$due = new \DateTime('2026-12-31');
$other = new DateTime();
PHP;

$ast = (new PhpParser())->parse($source)->ast;
assert($ast !== null);

$finder = new NewFinder();
(new NodeTraverser())->addVisitor(new NameResolver())->addVisitor($finder)->traverse($ast);

assert($finder->found === [
    ['written' => 'Clock', 'resolved' => 'DateTime'],
    ['written' => '\DateTime', 'resolved' => 'DateTime'],
    ['written' => 'DateTime', 'resolved' => 'App\Billing\DateTime'],   // not PHP's class
]);
```

Visitors added to one traverser run in the order they were added, on each
node. A node is entered before its children and left after them, so when
`NewFinder` enters a `new` expression, `NameResolver` has not reached the name
inside it yet; when it leaves the expression, the name is resolved. That is
why the finder works in `leaveNode()`. Names of functions and constants
resolve the same way as class names: PHP's fallback from `App\Billing\strlen`
to the global `strlen` happens at run time, and the resolver does not guess
it.

## Edit the text and keep the layout

Every node has a span with the byte offsets of its first byte and of the byte
after its last one. To change a few places of a file and leave everything else
as it was written, collect the spans to replace, then replace them in the
source from the last to the first, so the offsets of the earlier ones still
hold:

```php
use KaririCode\Parser\Contract\NodeVisitor;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\NewNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Visitor\NameResolver;
use KaririCode\Parser\Core\Visitor\NodeTraverser;

final class DateTimeEdits implements NodeVisitor
{
    /** @var list<array{start: int, end: int, text: string}> */
    public array $edits = [];

    public function enterNode(Node $node): ?Node
    {
        return null;
    }

    public function leaveNode(Node $node): ?Node
    {
        $class = $node instanceof NewNode ? $node->class_() : null;

        if ($class instanceof NameNode && strcasecmp(ltrim($class->attribute('resolvedName') ?? $class->name(), '\\'), 'DateTime') === 0) {
            $this->edits[] = ['start' => $class->span()->startOffset, 'end' => $class->span()->endOffset, 'text' => '\DateTimeImmutable'];
        }

        return null;
    }
}

$source = <<<'PHP'
<?php
namespace App\Billing;

use DateTime as Clock;

$issued = new Clock('2026-12-01');      // the issue date
$due    = new \DateTime('2026-12-31');
$other  = new DateTime();               // App\Billing\DateTime
PHP;

$ast = (new PhpParser())->parse($source)->ast;
assert($ast !== null);

$collector = new DateTimeEdits();
(new NodeTraverser())->addVisitor(new NameResolver())->addVisitor($collector)->traverse($ast);

$rewritten = $source;
foreach (array_reverse($collector->edits) as $edit) {
    $rewritten = substr_replace($rewritten, $edit['text'], $edit['start'], $edit['end'] - $edit['start']);
}

assert($rewritten === <<<'PHP'
<?php
namespace App\Billing;

use DateTime as Clock;

$issued = new \DateTimeImmutable('2026-12-01');      // the issue date
$due    = new \DateTimeImmutable('2026-12-31');
$other  = new DateTime();               // App\Billing\DateTime
PHP);
```

The edits keep the alignment and the comments, and the diff shows only what
changed. Parse the result again to check that it is still valid PHP. Offsets
count bytes, so `substr_replace()`, not `mb_substr()`, is the function to edit
with.

## Replace nodes and print the tree

A visitor that returns a node from `leaveNode()` replaces the visited node;
the traverser rebuilds each parent above the replacement and returns the new
tree. `PrettyPrinter` prints a tree back as PHP:

```php
use KaririCode\Parser\Contract\NodeVisitor;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\NewNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Visitor\NodeTraverser;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;

final class ImmutableDates implements NodeVisitor
{
    public function enterNode(Node $node): ?Node
    {
        return null;
    }

    public function leaveNode(Node $node): ?Node
    {
        $class = $node instanceof NewNode ? $node->class_() : null;

        if ($class instanceof NameNode && strcasecmp(ltrim($class->name(), '\\'), 'DateTime') === 0) {
            return new NewNode(new NameNode('\DateTimeImmutable', $class->span()), $node->arguments(), $node->span());
        }

        return null;
    }
}

$source = "<?php\n// The due date.\n\$due = new DateTime('2026-12-31');\n\$late = \$today > \$due && \$open;\n";

$ast = (new PhpParser())->parse($source)->ast;
assert($ast !== null);

$rewritten = (new NodeTraverser())->addVisitor(new ImmutableDates())->traverse($ast);

assert((new PrettyPrinter())->printFile($rewritten) === <<<'PHP'
<?php

// The due date.
$due = new \DateTimeImmutable('2026-12-31');
$late = (($today > $due) && $open);

PHP);

// The input tree is unchanged.
assert(str_contains((new PrettyPrinter())->printFile($ast), 'new DateTime('));
```

What the printer does with a tree:

- It keeps the comments the parser attached to statements, class members,
  parameters and hooks (ADR-015), each on its own line before its node: a
  comment at the end of a line moves to the line of the next statement.
- It does not keep the layout. It prints its own indentation and spacing, and
  it puts every binary, ternary and coalesce expression in parentheses, so the
  output never depends on operator precedence. Reformatting a whole file is
  the price; when that is not wanted, edit the text as the previous section
  does.
- Its output parses back to the same structure, which the round-trip tests
  of the package check.

A replacement node takes the span of the node it replaces, so its positions
still point into the source the tree came from. To pass information to a later
visitor without changing the code, annotate instead: `withAttribute()` returns
a copy of a node with one more attribute and leaves the original as it was.

## Refuse to print a broken tree

A tree with syntax errors has `ErrorNode`s where recovery gave up. The default
printer prints them as `/* error */`; a strict printer refuses them, so a
rewrite tool cannot write a file it does not understand:

```php
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use KaririCode\Parser\Exception\ConfigurationException;
use KaririCode\Parser\Exception\PsCode;

$ast = (new PhpParser())->parse('<?php echo ;')->ast;
assert($ast !== null);

assert((new PrettyPrinter())->printFile($ast) === "<?php\n\necho /* error */;\n");

try {
    (new PrettyPrinter(strict: true))->printFile($ast);
    assert(false, 'the strict printer must refuse an error node');
} catch (ConfigurationException $exception) {
    assert($exception->errorCode === PsCode::UnprintableNode);   // 9991
}
```

Better still, check `$result->hasErrors()` before you rewrite, and leave a file
that does not parse as it is.

## Related

- [The tutorial](../tutorials/first-checker.md) introduces visitors.
- [`NodeTraverser`](../../src/Core/Visitor/NodeTraverser.php),
  [`NameResolver`](../../src/Core/Visitor/NameResolver.php),
  [`PrettyPrinter`](../../src/Core/Visitor/PrettyPrinter.php) and
  [`Span`](../../src/ValueObject/Span.php) in the API reference.
- [ADR-015](../ADR/ADR-015-comments-in-the-ast.md): which comments the tree
  keeps, and where.
