<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\FunctionNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\FunctionPredicateContracts;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\Tests\CanonicalTree;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PerformanceMutationContractsTest extends TestCase
{
    #[Test]
    public function predicateRequiresExactSingleArgumentAndMixedParameter(): void
    {
        $parser = new PhpParser();
        foreach ([
            'function f($x): bool { return \is_int($x); }' => true,
            'function f(mixed $x): bool { return \is_int($x); }' => true,
            'function f(int $x): bool { return \is_int($x); }' => false,
            'function f($x, $y): bool { return \is_int($x); }' => false,
            'function f($x): bool { $x = 1; return \is_int($x); }' => false,
            'function f($x): bool { return \is_int($x, $x); }' => false,
            'function f($x): bool { return \is_int(1); }' => false,
            'function f($x): bool { return is_int($x); }' => false,
            'function f($x): bool { return true; }' => false,
        ] as $source => $eligible) {
            $root = $parser->parse('<?php ' . $source)->ast;
            self::assertInstanceOf(BlockNode::class, $root);
            $function = $root->statements()[0];
            self::assertInstanceOf(FunctionNode::class, $function);
            $constraint = FunctionPredicateContracts::infer($function);
            if ($eligible) {
                self::assertNotNull($constraint);
                self::assertTrue($constraint->contains(AbstractTypeKind::Integer));
                self::assertFalse($constraint->contains(AbstractTypeKind::String_));
            } else {
                self::assertNull($constraint, $source);
            }
        }
    }

    #[Test]
    public function compatibilityMessageNamesTheExactFeatureAndVersion(): void
    {
        $parser = new PhpParser();
        $result = $parser->parse('<?php f(?);', new ParseConfig(targetVersion: PhpVersion::Php85));
        self::assertContains('Partial function application requires PHP 8.6', array_column($result->diagnostics->errors(), 'message'));
    }

    #[Test]
    public function overrideCacheAndBudgetedPathAgreeOnOrderedDiagnostics(): void
    {
        $parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
        foreach ([
            'trait T { #[\Override] const X = 1; } class C { use T; const X = 2; }',
            'trait T { #[\Override] const X = 1; } class C { use T; const Y = 2; }',
            'trait T { const X = 1; } class P { use T; } class C extends P { #[\Override] const X = 2; }',
            'trait T { private const X = 1; } class P { use T; } class C extends P { #[\Override] const X = 2; }',
            'trait T { #[\Override] const X = 1; } trait U { const X = 2; } class C { use T,U; }',
            'trait T { use Missing; #[\Override] const X = 1; } class C { use T; }',
            'trait T { use U; #[\Override] const X = 1; } trait U { use T; } class C { use T; }',
            'namespace A { trait T { #[\Override] const X = 1; } } namespace B { use A\T as Alias; class C { use Alias; } }',
            'namespace A; class P { const X = 1; } namespace B; class C extends \A\P { #[\Override] const X = 2; }',
            'if (true) { class P { const X = 1; } } class C extends P { #[\Override] const Y = 2; }',
            'class P { const X = 1; } class P {} class C extends P { #[\Override] const Y = 2; }',
            'class P extends C {} class C extends P { #[\Override] const X = 2; }',
            'class P { const x = 1; } class C extends P { #[\Override] const X = 2; }',
            'interface I { const X = 1; } enum E implements I { #[\Override] case X; }',
        ] as $source) {
            $source = '<?php ' . $source;
            $cached = $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php86));
            $reference = $parser->parse($source, new ParseConfig(limits: new ResourceLimits(), targetVersion: PhpVersion::Php86));
            self::assertSame(CanonicalTree::of([$reference->ast, $reference->diagnostics->all(), $reference->diagnostics->isTruncated()]), CanonicalTree::of([$cached->ast, $cached->diagnostics->all(), $cached->diagnostics->isTruncated()]), $source);
        }
    }
}
