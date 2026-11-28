<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Conformance;

use KaririCode\Parser\AST\Decl\MethodNode;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// ── Recovery regressions — tools/quality/recovery.php (ADR-002 §7) ───
//
// Each invalid snippet reproduces a mutant that 4.0.1 accepted silently;
// each valid one guards against the stricter rules over-reporting.

final class RecoveryRegressionTest extends TestCase
{
    /** @return array<string, array{string, int}> */
    public static function previouslyAccepted(): array
    {
        return [
            'symbol as method name'     => ['class A { public function + () {} }', 9101],
            'reserved word as type'     => ['function f(): if {}', 9101],
            'declare key not a name'    => ['declare(if=1);', 9101],
            'missing class keyword'     => ['final ( Foo {}', 9101],
            'reserved word class name'  => ['interface I extends function {}', 9101],
            'semicolon in class body'   => ['class A { ; }', 9101],
            'property without modifier' => ['class A { int $x; }', 9101],
            'assign to a constant'      => ['(strict_types = 1);', 9124],
            'assign to a literal'       => ["sprintf('%s' = \$n);", 9124],
            'empty array element'       => ["\$a = ['x', , 'y'];", 9123],
            'namespace without name'    => ['namespace ;', 9101],
            'alias without name'        => ['use A\B as ;', 9101],
            'symbol as constant name'   => ['class A { const ] = 1; }', 9101],
            'variable as constant name' => ['class A { const X $x = 1; }', 9101],
            'trailing comma in declare' => ['declare(strict_types=1, );', 9101],
        ];
    }

    #[DataProvider('previouslyAccepted')]
    public function testInvalidCodeIsReported(string $code, int $expectedCode): void
    {
        $errors = (new PhpParser())->parse("<?php {$code}", new ParseConfig(bind: false, typeCheck: false))->diagnostics->errors();

        $this->assertNotSame([], $errors, "Accepted invalid code: {$code}");
        $this->assertSame($expectedCode, $errors[0]->code);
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
    public function testValidCodeStaysClean(string $code): void
    {
        $this->assertSame([], (new PhpParser())->parse("<?php {$code}", new ParseConfig(bind: false, typeCheck: false))->diagnostics->errors());
    }

    public function testMembersAfterABrokenMethodSurvive(): void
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

        $this->assertNotSame([], $result->diagnostics->errors());
        $this->assertSame(['a', 'b', 'c'], $names);
    }
}
