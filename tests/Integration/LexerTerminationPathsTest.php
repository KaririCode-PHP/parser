<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every scanner ends within a budget proportional to its input: attributes,
 * radix and float numbers, asymmetric visibility, `yield from` across
 * comments, casts, compound operators, escapes, binary strings, backticks,
 * interpolation, heredoc and nowdoc, `__halt_compiler()`, and each kind of
 * unterminated literal. One assertion for all of them keeps the class fast
 * enough for Infection to run it before the slower tests that cover the
 * same scanners without a budget (LexerTerminationSentinelTest explains why).
 */
final class LexerTerminationPathsTest extends TestCase
{
    private const array SOURCES = [
        "<?php //x\n1;",
        '<?php /*x*/1;',
        '<?php $x++; $x->p; $y?->q; X::$z; $a[0];',
        "h <?= 1 ?>\nm <?php #[A] \$x = 0x1F + 0o17 + 0b11 + .5 + 1.2e+3 + 1_0;\n/** d */ public(set) \$p; private(set) \$q;\n"
            . "yield from \$x; yield /* c */ from \$x; yield // c\nfrom \$x; yield # c\nfrom \$x; yield; (int) \$x; (string)\$x;\n"
            . "\$a ??= 1; \$a <<= 1; \$a **= 2; \$a <=> \$b; \$a !== \$b; \$f(...); \$a |> \$b; ?>\nend",
        "<?php 's\\'q' . \"d\\\"q\\n\\u{1F600}\" . b'x' . b\"y\" . `ls {\$c}`;",
        "<?php \"a \$x b {\$y->z[1]} \${w} \$v[0] \$u->t {\$m['k']}\";",
        "<?php \$a = <<<EOT\n    one {\$x} \$y[2]\n    two \${z}\n    EOT;\n\$b = <<<'N'\nraw \$no\nN;\n\$c = b<<<B\nbin\nB;",
        '<?php __halt_compiler(); raw <?php data',
        "<?php 'open",
        "<?php \"open {\$x",
        "<?php <<<A\nopen",
        '<?php /* open',
        '<?php `open',
        "<?php \"{\$a[\"k\"]} {\$b->c(\"}\")} {\$d /* } */}\"; <<<X\n  {\$e[<<<Y\n  y\n  Y]}\n  X;\n",
        // A hash comment, qualified names without a budget, an escape in a
        // string nested in interpolated code, a byte PHP does not know.
        '<?php # c' . "\n" . '$n = A\B\c(); "{$a["\\\\k"]}"; ' . "\x01",
    ];

    #[Test]
    public function everyScannerEndsWithinItsBudget(): void
    {
        $problems = [];
        foreach (self::SOURCES as $index => $source) {
            $problems = LexerTerminationSentinelTest::problems("#{$index}", $source);
            if ($problems !== []) {
                break;
            }
        }

        self::assertSame([], $problems);
    }
}
