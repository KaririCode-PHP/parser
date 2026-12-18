<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Stmt\ConstNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Core\Semantic\ConstantExpressionRules;
use KaririCode\Parser\Core\Semantic\TypeDeclarationRules;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ConstantExpressionBoundaryContractsTest extends TestCase
{
    /** @return iterable<string, array{PassKind, int, int, bool}> */
    public static function priorDiagnostics(): iterable
    {
        foreach ([PassKind::Lex, PassKind::Parse] as $pass) {
            yield $pass->name . ' before' => [$pass, 2, 9, false];
            yield $pass->name . ' touches start' => [$pass, 2, 10, true];
            yield $pass->name . ' left overlap' => [$pass, 2, 11, true];
            yield $pass->name . ' contained' => [$pass, 12, 18, true];
            yield $pass->name . ' contains' => [$pass, 2, 28, true];
            yield $pass->name . ' identical' => [$pass, 10, 20, true];
            yield $pass->name . ' right overlap' => [$pass, 19, 28, true];
            yield $pass->name . ' touches end' => [$pass, 20, 28, true];
            yield $pass->name . ' after' => [$pass, 21, 28, false];
            yield $pass->name . ' point inside' => [$pass, 15, 15, true];
        }

        foreach ([PassKind::Bind, PassKind::TypeCheck, PassKind::Optimize] as $pass) {
            yield $pass->name . ' overlap' => [$pass, 12, 18, false];
        }
    }

    #[DataProvider('priorDiagnostics')]
    #[Test]
    public function onlyOverlappingSyntaxErrorsSuppressConstantDiagnostic(
        PassKind $pass,
        int $start,
        int $end,
        bool $suppressed,
    ): void {
        $bag = new DiagnosticBag();
        $bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: $pass, message: 'Prior error', span: self::span($start, $end));
        self::checkInvalidInitializer($bag);

        $errors = $bag->errors();
        self::assertCount($suppressed ? 1 : 2, $errors);
        self::assertSame($pass, $errors[0]->pass);

        if (!$suppressed) {
            self::assertSame(DiagnosticCode::INVALID_CONSTANT_EXPRESSION, $errors[1]->code);
            self::assertSame(PassKind::TypeCheck, $errors[1]->pass);
            self::assertSame('Constant expression contains invalid operations', $errors[1]->message);
            self::assertEquals(self::span(10, 20), $errors[1]->span);
        }
    }

    #[Test]
    public function unrelatedErrorsDoNotHideLaterOverlappingSyntaxError(): void
    {
        $bag = new DiagnosticBag();
        $bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'Before', span: self::span(2, 9));
        $bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Bind, message: 'Inside', span: self::span(12, 18));
        $bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Lex, message: 'Overlap', span: self::span(19, 28));
        self::checkInvalidInitializer($bag);

        self::assertCount(3, $bag->errors());
        self::assertSame([], $bag->forPass(PassKind::TypeCheck));
    }

    #[Test]
    public function syntaxWarningDoesNotSuppressIndependentConstantError(): void
    {
        $bag = new DiagnosticBag();
        $bag->warning(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'Warning', span: self::span(10, 20));
        self::checkInvalidInitializer($bag);

        self::assertCount(2, $bag->all());
        $errors = $bag->errors();
        self::assertCount(1, $errors);
        self::assertSame(DiagnosticCode::INVALID_CONSTANT_EXPRESSION, $errors[0]->code);
    }

    #[Test]
    public function separateInitializersAreCheckedIndependently(): void
    {
        $bag = new DiagnosticBag();
        $bag->error(code: DiagnosticCode::UNEXPECTED_TOKEN, pass: PassKind::Parse, message: 'First initializer', span: self::span(12, 13));
        $owner = new ConstNode(
            constants: [
                'FIRST' => new VariableNode('$first', self::span(10, 20)),
                'SECOND' => new VariableNode('$second', self::span(30, 40)),
            ],
            nodeSpan: self::span(0, 41),
        );

        ConstantExpressionRules::checkOwner(node: $owner, classScope: TypeDeclarationRules::SCOPE_CLASS_WITH_PARENT, bag: $bag, budget: null);
        $errors = $bag->forPass(PassKind::TypeCheck);

        self::assertCount(1, $errors);
        self::assertSame(DiagnosticCode::INVALID_CONSTANT_EXPRESSION, $errors[0]->code);
        self::assertEquals(self::span(30, 40), $errors[0]->span);
    }

    private static function checkInvalidInitializer(DiagnosticBag $bag): void
    {
        $owner = new ConstNode(
            constants: ['VALUE' => new VariableNode('$value', self::span(10, 20))],
            nodeSpan: self::span(0, 21),
        );

        ConstantExpressionRules::checkOwner(node: $owner, classScope: TypeDeclarationRules::SCOPE_CLASS_WITH_PARENT, bag: $bag, budget: null);
    }

    private static function span(int $start, int $end): Span
    {
        return new Span(
            new Position(line: 1, column: $start, offset: $start),
            new Position(line: 1, column: $end, offset: $end),
        );
    }
}
