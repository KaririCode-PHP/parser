<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\MethodNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Recovery regressions ─────────────────────────────────────────────
//
// Measured by tools/quality/recovery.php (ADR-002, Consequences).
// Each invalid snippet reproduces a mutant that 4.0.1 accepted silently;
// each valid one guards against the stricter rules over-reporting.

final class RecoveryRegressionTest extends TestCase
{
    /** @return array<string, array{string, int}> */
    public static function previouslyAccepted(): array
    {
        return [
            'symbol as method name'     => ['class A { public function + () {} }', 9601],
            'reserved word as type'     => ['function f(): if {}', 9601],
            'declare key not a name'    => ['declare(if=1);', 9601],
            'missing class keyword'     => ['final ( Foo {}', 9601],
            'reserved word class name'  => ['interface I extends function {}', 9601],
            'semicolon in class body'   => ['class A { ; }', 9601],
            'property without modifier' => ['class A { int $x; }', 9601],
            'assign to a constant'      => ['(strict_types = 1);', 9624],
            'assign to a literal'       => ["sprintf('%s' = \$n);", 9624],
            'empty array element'       => ["\$a = ['x', , 'y'];", 9623],
            'namespace without name'    => ['namespace ;', 9601],
            'alias without name'        => ['use A\B as ;', 9601],
            'symbol as constant name'   => ['class A { const ] = 1; }', 9601],
            'variable as constant name' => ['class A { const X $x = 1; }', 9601],
            'trailing comma in declare' => ['declare(strict_types=1, );', 9601],
        ];
    }

    #[DataProvider('previouslyAccepted')]
    #[Test]
    public function invalidCodeIsReported(string $code, int $expectedCode): void
    {
        $errors = (new PhpParser())->parse("<?php {$code}", new ParseConfig(bind: false, typeCheck: false))->diagnostics->errors();

        self::assertNotSame([], $errors, "Accepted invalid code: {$code}");
        self::assertSame($expectedCode, $errors[0]->code);
    }

    /** @return array<string, array{string}> */
    public static function validDestructuring(): array
    {
        return [
            'skipped slot'       => ['[, $b] = $a;'],
            'nested skipped'     => ['[[, $a], $b] = $c;'],
            'foreach target'     => ['foreach ($x as [, $b]) {}'],
            'keyed foreach'      => ['foreach ($x as $k => [$a, , $c]) {}'],
            'list with skip'     => ['list(, $b) = $a;'],
            'contextual names'   => ['enum Status { case A; } class Enum {} function string() {}'],
            'typed constants'    => ['class A { const int X = 1; final public const string LIST = "l", NEW = "n"; }'],
        ];
    }

    #[DataProvider('validDestructuring')]
    #[Test]
    public function validCodeStaysClean(string $code): void
    {
        self::assertSame([], (new PhpParser())->parse("<?php {$code}", new ParseConfig(bind: false, typeCheck: false))->diagnostics->errors());
    }

    #[Test]
    public function recursiveTypeAndVariablePathsAreBounded(): void
    {
        $parser = new PhpParser();
        $sources = [
            '<?php function f(' . str_repeat('(', 1100) . 'A' . str_repeat(')', 1100) . ' $x) {}',
            '<?php echo ' . str_repeat('$', 1100) . 'x;',
        ];

        foreach ($sources as $source) {
            $result = $parser->parse($source);
            self::assertContains(9625, array_map(static fn(\KaririCode\Parser\ValueObject\Diagnostic $d): int => $d->code, $result->diagnostics->errors()));
            self::assertFalse($parser->parse('<?php echo 1;')->hasErrors());
        }
    }

    #[Test]
    public function membersAfterABrokenMethodSurvive(): void
    {
        $result = (new PhpParser())->parse('<?php class A { function a() { $x = ; } function b() {} function c() {} }', new ParseConfig(bind: false, typeCheck: false));
        $names  = [];
        $walk   = static function (Node $n) use (&$walk, &$names): void {
            if ($n instanceof MethodNode) {
                $names[] = $n->name();
            }
            foreach ($n->children() as $c) {
                $walk($c);
            }
        };
        $walk($result->ast ?? throw new \LogicException('no AST'));

        self::assertNotSame([], $result->diagnostics->errors());
        self::assertSame(['a', 'b', 'c'], $names);
    }

    #[Test]
    public function rejectedLexicalProbeReplaysDiagnosticsAndCommentsInStreamOrder(): void
    {
        $source = "<?php \x01; /* retained */ echo 1;\necho +;\n\x02; echo 2;";
        $parser = new PhpParser();
        $indexed = $parser->parse($source, new ParseConfig(bind: false, typeCheck: false));
        $streamed = $parser->parse($source, new ParseConfig(bind: false, typeCheck: false, limits: new ResourceLimits()));

        self::assertSame([9503, 9601, 9603, 9603, 9603], array_column($indexed->diagnostics->all(), 'code'));
        self::assertSame(
            serialize([$streamed->ast, $streamed->diagnostics->all()]),
            serialize([$indexed->ast, $indexed->diagnostics->all()]),
        );
        self::assertFalse($parser->parse('<?php echo 1;')->hasErrors());
    }
}
