<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Lexer\PhpLexer;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\ValueObject\ResourceLimits;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LexerNameFastPathTest extends TestCase
{
    #[Test]
    public function everyByteMatchesBudgetedScanner(): void
    {
        for ($byte = 0; $byte <= 255; ++$byte) {
            $char = chr($byte);
            foreach (['$prefix' . $char . 'tail;', 'prefix' . $char . 'tail;', '\prefix' . $char . 'tail;'] as $body) {
                $source = '<?php ' . $body;
                self::assertSame(self::snapshot($source, true), self::snapshot($source, false), 'Byte ' . $byte);
            }
        }
    }

    #[Test]
    public function longAndSpecialNamesMatchBudgetedScanner(): void
    {
        foreach ([
            '<?php $' . str_repeat('a', 8192) . ';',
            '<?php ' . str_repeat('A\\', 4096) . 'Z;',
            "<?php\n\t\$é; namespace\\Foo; private(set) int \$x; yield /* x */ from \$y;",
            '<?php $; $$x; $0; Foo\Bar; \Foo\Bar; ',
        ] as $source) {
            self::assertSame(self::snapshot($source, true), self::snapshot($source, false));
        }
    }

    private static function snapshot(string $source, bool $bounded): string
    {
        $bag = new DiagnosticBag();
        $budget = $bounded ? new ResourceBudget(new ResourceLimits(), $bag) : null;
        $tokens = iterator_to_array((new PhpLexer())->tokens(source: $source, bag: $bag, budget: $budget), false);

        return serialize([$tokens, $bag->all()]);
    }
}
