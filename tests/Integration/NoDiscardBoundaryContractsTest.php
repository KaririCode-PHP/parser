<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\Severity;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NoDiscardRules;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NoDiscardBoundaryContractsTest extends TestCase
{
    #[Test]
    public function functionImportsAndNamespaceRelativeCallsAreResolvedSeparately(): void
    {
        $source = '<?php namespace Vendor { #[\NoDiscard] function task(): int { return 1; } }'
            . ' namespace App { use function Vendor\task as run; function task(): int { return 2; }'
            . ' run(); \Vendor\task(); namespace\task(); task(); }';
        self::assertSame(['run()', '\Vendor\task()'], self::discardedCalls($source));
    }

    #[Test]
    public function attributeAliasesAreScopedAndClassImportsAreNotFunctionImports(): void
    {
        $source = '<?php namespace App { use \NoDiscard as MustUse;'
            . ' #[MustUse] function a(): int { return 1; }'
            . ' #[NoDiscard] function b(): int { return 2; } a(); b(); }'
            . ' namespace Other { #[MustUse] function c(): int { return 3; } c(); }';
        self::assertSame(['a()'], self::discardedCalls($source));
    }

    #[Test]
    public function callableCreationAndConsumedResultsDoNotProduceDiscardWarnings(): void
    {
        $source = '<?php #[\NoDiscard] function compute(): int { return 1; }'
            . ' compute(...); $value = compute(); echo compute(); compute();';
        self::assertSame(['compute()'], self::discardedCalls($source));
    }

    #[Test]
    public function invalidReturnTypesAndMagicMethodsProduceErrors(): void
    {
        $source = '<?php #[\NoDiscard] function a(): void {}'
            . ' #[\NoDiscard] function b(): never { throw new \Exception(); }'
            . ' class C { #[\NoDiscard] public function __construct() {}'
            . ' #[\NoDiscard] public function __destruct() {}'
            . ' #[\NoDiscard] public function __clone() {}'
            . ' #[\NoDiscard] public function valid(): int { return 1; } }';
        $bag = self::check($source);
        self::assertCount(5, $bag->errors());
        foreach ($bag->errors() as $error) {
            self::assertSame(DiagnosticCode::INVALID_NO_DISCARD, $error->code);
            self::assertSame(PassKind::TypeCheck, $error->pass);
        }
        self::assertSame([
            'A void function does not return a value, but #[\NoDiscard] requires a return value',
            'A never returning function does not return a value, but #[\NoDiscard] requires a return value',
            'Method C::__construct cannot be #[\NoDiscard]',
            'Method C::__destruct cannot be #[\NoDiscard]',
            'Method C::__clone cannot be #[\NoDiscard]',
        ], array_column($bag->errors(), 'message'));
    }

    #[Test]
    public function staticDispatchRequiresKnownLiteralMethodAndClass(): void
    {
        $source = '<?php class C { #[\NoDiscard] public static function task(): int { return 1; } }'
            . ' C::task(...); $method = "task"; C::$method(); $class = C::class; $class::task(); C::task();';
        self::assertSame(['C::task()'], self::discardedCalls($source));
    }

    #[Test]
    public function duplicateFunctionDeclarationsDoNotCertifyDiscardedResults(): void
    {
        $source = '<?php #[\NoDiscard] function compute(): int { return 1; }'
            . ' function COMPUTE(): int { return 2; } compute();';
        self::assertSame([], self::discardedCalls($source));
    }

    #[Test]
    public function traitOverrideDoesNotCertifyInheritedMethod(): void
    {
        $source = '<?php class Base { #[\NoDiscard] public static function task(): int { return 1; } }'
            . ' trait Override { public static function task(): int { return 2; } }'
            . ' class Child extends Base { use Override; } Child::task(); Base::task();';
        self::assertSame(['Base::task()'], self::discardedCalls($source));
    }

    /** @return list<string> */
    private static function discardedCalls(string $source): array
    {
        $calls = [];
        foreach (self::check($source)->all() as $diagnostic) {
            self::assertSame(DiagnosticCode::DISCARDED_RETURN_VALUE, $diagnostic->code);
            self::assertSame(Severity::Warning, $diagnostic->severity);
            self::assertSame(PassKind::TypeCheck, $diagnostic->pass);
            $start = $diagnostic->span->start->offset;
            $calls[] = substr($source, $start, $diagnostic->span->end->offset - $start);
        }

        return $calls;
    }

    private static function check(string $source): DiagnosticBag
    {
        $result = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false));
        self::assertFalse($result->hasErrors(), $source);
        self::assertNotNull($result->ast);
        $bag = new DiagnosticBag();
        NoDiscardRules::check(ast: $result->ast, bag: $bag, budget: null);

        return $bag;
    }
}
