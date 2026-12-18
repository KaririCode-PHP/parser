<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\BinaryNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\CompiledChildren;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Operands Zend does not compile (ADR-016 amendment) ───────────────
//
// Zend compiles neither the right side of `&&`, `||`, `and` nor `or` that a
// constant left side decides, nor what is in it; the semantic passes skip
// it too. Zend 8.6 compiles each `$y` case below with the error and each
// decided case without it (`php -l`).

final class UncompiledOperandTest extends TestCase
{
    /**
     * Declarations before the operand, the operand, and the diagnostic code
     * a pass reports when PHP compiles it.
     *
     * @return array<string, array{string, string, int}>
     */
    public static function checks(): array
    {
        return [
            'a hook with no body (PhpTypeChecker)'          => ['', 'new class { public $p { get; set; } }', DiagnosticCode::ABSTRACT_HOOK_IN_CONCRETE],
            'NoDiscard on a constructor (NoDiscardRules)'    => ['', 'new class { #[\NoDiscard] public function __construct() {} }', DiagnosticCode::INVALID_NO_DISCARD],
            'Override with no parent (OverrideConstantRules)' => ['', 'new class { #[\Override] const X = 1; }', DiagnosticCode::TYPE_MISMATCH],
            'too many placeholders (PartialSignatureRules)'   => ['function f($a) {} ', 'f(?, ?)', DiagnosticCode::TYPE_MISMATCH],
        ];
    }

    #[DataProvider('checks')]
    #[Test]
    public function onlyAnOperandZendCompilesIsChecked(string $declarations, string $operand, int $code): void
    {
        self::assertContains($code, self::codes($declarations . '$x = $y && ' . $operand . ';'));

        foreach (['false &&', 'true ||', '0 and', '1 or'] as $decided) {
            self::assertNotContains($code, self::codes($declarations . '$x = (' . $decided . ' ' . $operand . ');'), $decided);
        }
    }

    #[Test]
    public function theParserMarksTheOperandItDoesNotCompile(): void
    {
        self::assertTrue(self::binary('$x = false && $y;')->attribute('uncompiledRight'));
        self::assertNull(self::binary('$x = $a && $y;')->attribute('uncompiledRight'));
        self::assertNull(self::binary('$x = true && $y;')->attribute('uncompiledRight'), 'true decides nothing for &&');
    }

    #[Test]
    public function compiledChildrenLeaveTheUncompiledOperandOut(): void
    {
        $decided   = self::binary('$x = false && $y;');
        $undecided = self::binary('$x = $a && $y;');

        self::assertSame([$decided->left()], CompiledChildren::of($decided));
        self::assertSame($undecided->children(), CompiledChildren::of($undecided));
        self::assertSame($decided->left()->children(), CompiledChildren::of($decided->left()));
    }

    /** @return list<int> the codes of what the parser and the semantic passes report for PHP 8.6 */
    private static function codes(string $body): array
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $codes  = [];

        foreach ($parser->parse('<?php ' . $body, new ParseConfig(targetVersion: PhpVersion::Php86))->diagnostics->all() as $diagnostic) {
            $codes[] = $diagnostic->code;
        }

        return $codes;
    }

    /** The `&&` of `$x = ... && ...;`. */
    private static function binary(string $body): BinaryNode
    {
        $ast = (new PhpParser())->parse('<?php ' . $body, new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertNotNull($ast);
        $node = self::find($ast);
        self::assertInstanceOf(BinaryNode::class, $node);

        return $node;
    }

    private static function find(Node $node): ?Node
    {
        if ($node instanceof BinaryNode) {
            return $node;
        }

        foreach ($node->children() as $child) {
            $found = self::find($child);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
