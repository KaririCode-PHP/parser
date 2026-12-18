<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\AttributeGroupNode;
use KaririCode\Parser\Core\AST\Stmt\ConstNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── PHP 8.5: attributes on global constants ──────────────────────────
//
// `#[A] const X = 1;` declares a constant with attributes, one constant per
// statement (wiki.php.net/rfc/attributes-on-constants). Zend 8.4 rejects
// the syntax; Zend 8.5 rejects a group on a statement of several constants.
final class Php85ConstantAttributesTest extends TestCase
{
    #[Test]
    public function anAttributedConstantKeepsItsGroupsBeforeItsValue(): void
    {
        $result = (new PhpParser())->parse('<?php #[A(1), B] #[C] const X = 2;', new ParseConfig(bind: false, typeCheck: false));
        self::assertSame([], $result->diagnostics->errors());
        self::assertNotNull($result->ast);

        $const = $result->ast->children()[0];
        self::assertInstanceOf(ConstNode::class, $const);
        self::assertCount(2, $const->attributeGroups());
        self::assertContainsOnlyInstancesOf(AttributeGroupNode::class, \array_slice($const->children(), 0, 2));
        self::assertSame($const->constants()['X'], $const->children()[2]);
        self::assertSame("<?php\n\n#[A(1), B]\n#[C]\nconst X = 2;\n", (new PrettyPrinter())->printFile($result->ast));
    }

    #[Test]
    public function php84ReportsTheAttributes(): void
    {
        $result = (new PhpParser())->parse('<?php #[A] const X = 1;', new ParseConfig(bind: false, typeCheck: false, targetVersion: PhpVersion::Php84));
        $error  = $result->diagnostics->errors()[0] ?? null;

        self::assertSame([DiagnosticCode::UNSUPPORTED_LANGUAGE_FEATURE, 'Attributes on constants requires PHP 8.5'], [$error?->code, $error?->message]);
    }

    #[Test]
    public function aGroupOnSeveralConstantsIsRejected(): void
    {
        $result = (new PhpParser())->parse('<?php #[A] const X = 1, Y = 2;', new ParseConfig(bind: false, typeCheck: false));
        $error  = $result->diagnostics->errors()[0] ?? null;

        self::assertSame([DiagnosticCode::INVALID_ATTRIBUTE_PLACEMENT, 'Cannot apply attributes to multiple constants at once'], [$error?->code, $error?->message]);
    }
}
