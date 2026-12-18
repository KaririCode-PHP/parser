<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Contract\Exception\Configuration;
use KaririCode\Exception\ErrorCodeTable;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Exception\ConfigurationException;
use KaririCode\Parser\Exception\DuplicateGrammarException;
use KaririCode\Parser\Exception\MissingStatementContextException;
use KaririCode\Parser\Exception\UnprintableNodeException;
use KaririCode\Parser\Exception\ParserException;
use KaririCode\Parser\Exception\PsCode;
use KaririCode\Parser\Core\Grammar\GrammarRegistry;
use KaririCode\Parser\Core\Grammar\PhpGrammar;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ExceptionTest extends TestCase
{
    #[Test]
    public function aDuplicateGrammarIsAConfigurationFailureWithTheDiagnosticCode(): void
    {
        $exception = DuplicateGrammarException::alreadyRegistered('php');

        self::assertContains(ParserException::class, class_implements($exception));
        self::assertContains(Configuration::class, class_implements($exception));
        self::assertSame(PsCode::GrammarDuplicateId, $exception->errorCode);
        self::assertSame(DiagnosticCode::GRAMMAR_DUPLICATE_ID, $exception->getCode());
        self::assertSame('[PS_9900] Grammar "php" is already registered in GrammarRegistry', $exception->getMessage());
        self::assertSame('php', $exception->grammarId);
        self::assertContains(ConfigurationException::class, class_implements($exception));
    }

    #[Test]
    public function anUnprintableNodeIsAConfigurationFailureThatNamesItsKind(): void
    {
        $exception = UnprintableNodeException::ofKind('Error');

        self::assertContains(Configuration::class, class_implements($exception));
        self::assertContains(ConfigurationException::class, class_implements($exception));
        self::assertSame(PsCode::UnprintableNode, $exception->errorCode);
        self::assertSame('Error', $exception->kind);
        self::assertSame('[PS_9991] PrettyPrinter cannot safely print node "Error"', $exception->getMessage());
    }

    #[Test]
    public function aMissingStatementContextIsAConfigurationFailure(): void
    {
        $exception = MissingStatementContextException::inExpressionParser();

        self::assertContains(Configuration::class, class_implements($exception));
        self::assertSame(PsCode::MissingStatementContext, $exception->errorCode);
        self::assertSame(
            '[PS_9990] ExpressionParser requires a StatementContext for closures, attributes and anonymous classes',
            $exception->getMessage(),
        );
    }

    #[Test]
    public function grammarIdentifiersAreQuotedWithControlCharactersEscaped(): void
    {
        $message = DuplicateGrammarException::alreadyRegistered("php\r\nX-Injected: 1")->getMessage();

        self::assertStringContainsString('"php\r\nX-Injected: 1"', $message);
        self::assertStringNotContainsString("\n", $message);
    }

    #[Test]
    public function registeringAGrammarTwiceThrows(): void
    {
        $registry = new GrammarRegistry();
        $registry->register(new PhpGrammar());

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(9900);

        $registry->register(new PhpGrammar());
    }

    #[Test]
    public function psCodeIsAValidCodeTableOfItsBlock(): void
    {
        $table = new ErrorCodeTable(PsCode::class);

        self::assertSame('PS', $table->prefix);
        self::assertSame([9500, 9999], [$table->block->first, $table->block->last]);
    }
}
