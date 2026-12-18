<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Diagnostic\DefaultDiagnosticFormatter;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\Diagnostic;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DefaultDiagnosticFormatterTest extends TestCase
{
    #[Test]
    public function theLineShowsThePositionOnceWithTheColumnCountedFromOne(): void
    {
        $source = '<?php $x = ;';
        $first  = (new PhpParser())->parse($source)->diagnostics->errors()[0];

        self::assertSame(
            "Error[9601] Expected expression, got ';' (Semicolon) at 1:12 (Parse)",
            (new DefaultDiagnosticFormatter())->format($first, $source),
        );
    }

    /**
     * Every pass states what failed and leaves where to the span, so no
     * formatted line carries a second position.
     */
    #[Test]
    public function noPassWritesAPositionIntoItsMessages(): void
    {
        $sources = [
            "<?php \$a = 'open",
            '<?php /* open',
            "<?php \$a = <<<EOT\nopen",
            "<?php \$a = 1 \x01;",
            '<?php if ($a { }',
            '<?php function f( { }',
            '<?php $a = 1 < 2 > 3;',
            '<?php class A { public readonly int $p { get => 1; } }',
            '<?php echo __PROPERTY__;',
        ];
        $parser    = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $formatter = new DefaultDiagnosticFormatter();
        $seen      = 0;

        foreach ($sources as $source) {
            foreach ($parser->parse($source)->diagnostics->all() as $diagnostic) {
                ++$seen;
                self::assertDoesNotMatchRegularExpression('/\d+:\d+|\bline \d/', $diagnostic->message, $source);
                self::assertSame(1, preg_match_all('/ at \d+:\d+ /', $formatter->format($diagnostic, $source)), $source);
            }
        }

        self::assertGreaterThan(\count($sources), $seen);
    }

    #[Test]
    public function theSeverityAndPassAreNamed(): void
    {
        $source  = '<?php echo __PROPERTY__;';
        $warning = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source)->diagnostics->all()[0];

        self::assertInstanceOf(Diagnostic::class, $warning);
        self::assertSame(
            'Warning[9813] __PROPERTY__ outside a property hook evaluates to an empty string at 1:12 (TypeCheck)',
            (new DefaultDiagnosticFormatter())->format($warning, $source),
        );
    }
}
