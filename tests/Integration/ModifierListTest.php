<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\MethodNode;
use KaririCode\Parser\Core\AST\Decl\PropertyNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\Visibility;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Modifier lists Zend refuses as it parses ─────────────────────────
//
// Zend's grammar refuses a modifier list as it reduces it, before its
// compiler runs (zend_modifier_list_to_flags() and the add-modifier
// functions): a parse alone reports it, at the modifier Zend fails on,
// whether its tokens come from the indexed columns, a stream under a
// budget or a stream of a source too long to index. `var` stands alone
// before a property: anything else around it is a syntax error at the
// token Zend stops at.

final class ModifierListTest extends TestCase
{
    /**
     * Tokens before a snippet: past the indexed cursor's 16384 tokens,
     * the parse streams them.
     */
    private const string LONG_PREFIX_UNIT = ";\n";

    /**
     * @return array<string, array{string, list<array{int, string, string}>}>
     *         source; each error: its code, its message, the text its span starts at (first occurrence after the needle's own prefix)
     */
    public static function lists(): array
    {
        return [
            'two visibilities' => ['class C { public private $p; }', [[9634, 'Multiple access type modifiers are not allowed', 'private $p']]],
            'two set visibilities' => ['class C { public private(set) protected(set) int $p; }', [[9634, 'Multiple access type modifiers are not allowed', 'protected(set)']]],
            'static twice' => ['class C { public static static function f() {} }', [[9634, 'Multiple static modifiers are not allowed', 'static function']]],
            'final twice' => ['class C { final final function f() {} }', [[9634, 'Multiple final modifiers are not allowed', 'final function']]],
            'readonly twice' => ['class C { readonly readonly int $p; }', [[9634, 'Multiple readonly modifiers are not allowed', 'readonly int']]],
            'readonly on a method' => ['class C { public readonly function f() {} }', [[9634, 'Cannot use the readonly modifier on a method', 'readonly function']]],
            'static on a class constant' => ['class C { static const X = 1; }', [[9634, 'Cannot use the static modifier on a class constant', 'static const']]],
            'abstract on a parameter' => ['class C { function __construct(abstract $p) {} }', [[9634, 'Cannot use the abstract modifier on a parameter', 'abstract $p']]],
            'final after abstract' => ['abstract class C { abstract final function f(); }', [[9634, 'Cannot use the final modifier on an abstract method', 'final function']]],
            'a modifier after var' => ['class C { var static $p; }', [[9601, "Expected variable, got 'static'", 'static $p']]],
            'var after a modifier' => ['class C { public var $p; }', [[9601, "Expected variable, got 'var'", 'var $p']]],
            'var before a method' => ['class C { var function f() {} }', [[9601, "Expected variable, got 'function'", 'function f']]],
            'var before a parameter' => ['class C { function __construct(var $p) {} }', [[9601, "Expected variable, got 'var'", 'var $p']]],
            'final twice before a class' => ['final final class C {}', [[9634, 'Multiple final modifiers are not allowed', 'final class']]],
            'final after abstract before a class' => ['abstract final class C {}', [[9634, 'Cannot use the final modifier on an abstract class', 'final class']]],
            'readonly twice before a class' => ['readonly readonly class C {}', [[9634, 'Multiple readonly modifiers are not allowed', 'readonly class']]],
            'final before an anonymous class' => ['$o = new final class {};', [[9634, 'Cannot use the final modifier on an anonymous class', 'final class']]],
            'abstract after readonly before an anonymous class' => ['$o = new readonly abstract class {};', [[9634, 'Cannot use the abstract modifier on an anonymous class', 'abstract class']]],
            'readonly twice before an anonymous class' => ['$o = new readonly readonly class {};', [[9634, 'Multiple readonly modifiers are not allowed', 'readonly class']]],
            'one error a list' => ['class C { public public static static $p; private private const X = 1; }', [[9634, 'Multiple access type modifiers are not allowed', 'public static'], [9634, 'Multiple access type modifiers are not allowed', 'private const']]],
            'lists Zend takes' => ['abstract class C { final public private(set) static int $p; abstract protected static function f(); final public const X = 1; var $q; function __construct(final public private(set) readonly int $r) {} }', []],
            'a readonly anonymous class' => ['$o = new readonly class {};', []],
        ];
    }

    /** @param list<array{int, string, string}> $expected */
    #[DataProvider('lists')]
    #[Test]
    public function aParseAloneReportsAListWhereZendRefusesIt(string $code, array $expected): void
    {
        $parser = new PhpParser();
        $long   = \str_repeat(self::LONG_PREFIX_UNIT, 17000);
        $routes = [
            'indexed'           => ['', new ParseConfig(bind: false, typeCheck: false)],
            'streamed, budgeted' => ['', new ParseConfig(limits: new ResourceLimits(), bind: false, typeCheck: false)],
            'streamed, long'    => [$long, new ParseConfig(bind: false, typeCheck: false)],
        ];

        foreach ($routes as $route => [$prefix, $config]) {
            $source = "<?php {$prefix}{$code}";
            $want   = \array_map(
                static fn(array $error): string => "E{$error[0]} {$error[1]} @" . \strpos($source, $error[2], \strlen("<?php {$prefix}")),
                $expected,
            );
            $found  = \array_map(
                static fn($d): string => "E{$d->code} {$d->message} @{$d->span->start->offset}",
                $parser->parse($source, $config)->diagnostics->errors(),
            );

            self::assertSame($want, $found, $route);
        }
    }

    #[Test]
    public function aListZendRefusesIsKeptAsItIsRead(): void
    {
        $members = $this->members('<?php class C { public private $p; protected static static function f() {} }');

        self::assertInstanceOf(PropertyNode::class, $members[0]);
        self::assertSame(Visibility::Private, $members[0]->visibility());
        self::assertInstanceOf(MethodNode::class, $members[1]);
        self::assertSame([Visibility::Protected, true], [$members[1]->visibility(), $members[1]->isStatic()]);
    }

    #[Test]
    public function anIndexedParseReadsItsOwnTokensAfterAStreamedOne(): void
    {
        $parser = new PhpParser();
        $config = new ParseConfig(bind: false, typeCheck: false);

        // The streamed parse keeps the tokens of its list; the indexed one, at the same positions, reads its own.
        $parser->parse('<?php class C { public private $p; }', new ParseConfig(limits: new ResourceLimits(), bind: false, typeCheck: false));
        $errors = $parser->parse('<?php class D { static static $q; }', $config)->diagnostics->errors();

        self::assertSame(['Multiple static modifiers are not allowed @23'], \array_map(static fn($d): string => "{$d->message} @{$d->span->start->offset}", $errors));
    }

    /** @return list<Node> */
    private function members(string $source): array
    {
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
        $class  = $result->ast?->children()[0] ?? null;

        self::assertInstanceOf(ClassNode::class, $class);

        return $class->members();
    }
}
