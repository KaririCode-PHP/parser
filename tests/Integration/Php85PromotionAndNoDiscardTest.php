<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\MethodNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PhpParser\NodeDumper;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class Php85PromotionAndNoDiscardTest extends TestCase
{
    #[Test]
    public function finalPromotionSurvivesRoundTrip(): void
    {
        $source = '<?php class C { public function __construct(final int $a, final protected string $b, public int $c, final private int $d) {} }';
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source);
        self::assertFalse($result->hasErrors());
        self::assertNotNull($result->ast);
        $class = $result->ast->children()[0];
        self::assertInstanceOf(ClassNode::class, $class);
        $method = $class->members()[0];
        self::assertInstanceOf(MethodNode::class, $method);
        self::assertTrue($method->params()[0]->isFinal());
        self::assertTrue($method->params()[0]->isPromoted());
        self::assertTrue($method->params()[1]->isFinal());
        self::assertFalse($method->params()[2]->isFinal());
        self::assertTrue($method->params()[3]->isFinal());
        self::assertSame('Private', $method->params()[3]->visibility()?->name);
        $oracle = (new ParserFactory())->createForNewestSupportedVersion();
        $dumper = new NodeDumper(['dumpComments' => false, 'dumpPositions' => false]);
        self::assertSame(
            $dumper->dump($oracle->parse($source) ?? []),
            $dumper->dump($oracle->parse((new PrettyPrinter(strict: true))->printFile($result->ast)) ?? []),
        );
    }

    /** @return list<array{string, int}> */
    public static function invalidDeclarations(): array
    {
        return [
            ['function f(final int $x) {}', DiagnosticCode::INVALID_FINAL_PROMOTION],
            ['class C { function f(final int $x) {} }', DiagnosticCode::INVALID_FINAL_PROMOTION],
            ['class C { function __construct(final int ...$x) {} }', DiagnosticCode::INVALID_FINAL_PROMOTION],
            ['interface C { function __construct(final int $x); }', DiagnosticCode::INVALID_FINAL_PROMOTION],
            ['#[\\NoDiscard] function f(): void {}', DiagnosticCode::INVALID_NO_DISCARD],
            ['#[NoDiscard] function f(): never { throw new \\Exception(); }', DiagnosticCode::INVALID_NO_DISCARD],
            ['class C { #[\\NoDiscard] function __construct() {} }', DiagnosticCode::INVALID_NO_DISCARD],
            ['class C { public int $x { #[\\NoDiscard] get => 1; } }', DiagnosticCode::INVALID_NO_DISCARD],
        ];
    }

    #[DataProvider('invalidDeclarations')]
    #[Test]
    public function invalidDeclarationHasStableDiagnostic(string $body, int $code): void
    {
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse('<?php ' . $body);
        self::assertContains($code, array_map(static fn($d): int => $d->code, $result->diagnostics->errors()));
    }

    #[Test]
    public function directDiscardWarningAndExplicitConsumption(): void
    {
        $source = '<?php #[\\NoDiscard] function f(): int { return 1; } f(); $x = f(); (void) f(); (int) f(); f(...);';
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source);
        self::assertFalse($result->hasErrors());
        $warnings = array_filter($result->diagnostics->all(), static fn($d): bool => $d->code === DiagnosticCode::DISCARDED_RETURN_VALUE);
        self::assertCount(1, $warnings);
    }

    #[Test]
    public function namespacedAttributeIsNotAssumedToBeBuiltin(): void
    {
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse('<?php namespace App; #[NoDiscard] function f(): void {}');
        self::assertFalse($result->hasErrors());
    }

    #[Test]
    public function voidCannotBeTheFinalCondition(): void
    {
        $result = (new PhpParser())->parse('<?php for (; (void) f(); ) {}');
        self::assertTrue($result->hasErrors());
    }
}
