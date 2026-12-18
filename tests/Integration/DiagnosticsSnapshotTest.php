<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DefaultDiagnosticFormatter;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Every diagnostic, word for word ──────────────────────────────────
//
// The invalid snippets of InvalidSyntaxTest, RecoveryRegressionTest and
// PropertyHookRulesTest, with the lexical errors and recovery cases
// below, parsed through every pass. tests/Fixture/diagnostics.txt records
// each formatted diagnostic: code, severity, message, position and pass.

final class DiagnosticsSnapshotTest extends TestCase
{
    private const string SNAPSHOT = __DIR__ . '/../Fixture/diagnostics.txt';

    /** @var array<string, string> */
    private const array MORE = [
        'unterminated string'      => "<?php \$a = 'open",
        'unterminated comment'     => '<?php /* open',
        'unterminated heredoc'     => "<?php \$a = <<<EOT\nopen",
        'invalid character'        => "<?php \$a = 1 \x01;",
        'invalid heredoc label'    => "<?php \$a = <<<1\nx\n1;",
        'empty interpolation'      => '<?php $a = "x {$} y";',
        'garbage in interpolation' => '<?php $a = "{$b c}";',
        'repair by deletion'       => '<?php $a = 1;; ) $b = 2;',
        'repair by insertion'      => "<?php \$a = 1\n\$b = 2;",
        'unexpected closer'        => '<?php ) ] }',
        'trait rule without as'    => '<?php class C { use A { B::c d; } }',
        'unclosed parentheses'     => '<?php $a = ((((1;',
    ];

    #[Test]
    public function everyDiagnosticIsTheRecordedOne(): void
    {
        self::assertStringEqualsFile(self::SNAPSHOT, self::snapshot());
    }

    private static function snapshot(): string
    {
        $parser    = new PhpParser(new NameBinder(), new PhpTypeChecker());
        $formatter = new DefaultDiagnosticFormatter();
        $out       = '';

        foreach (self::sources() as $name => $source) {
            $out .= "== {$name}\n";

            foreach ($parser->parse($source)->diagnostics->all() as $diagnostic) {
                $out .= $formatter->format($diagnostic, $source) . "\n";
            }
        }

        return $out;
    }

    /** @return array<string, string> */
    private static function sources(): array
    {
        $sources = [];

        foreach ([...InvalidSyntaxTest::invalidSnippets(), ...RecoveryRegressionTest::previouslyAccepted(), ...PropertyHookRulesTest::cases()] as $name => $case) {
            $sources[$name] = '<?php ' . $case[0];
        }

        return [...$sources, ...self::MORE];
    }
}
