<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PrinterSyntaxCertificationTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function syntaxCases(): iterable
    {
        yield 'backed enum' => ['enum Status: int implements Marker { case Ready = 1; }', "enum Status: int implements Marker\n{\n    case Ready = 1;\n}\n"];
        yield 'plain enum' => ['enum Status { case Ready; }', "enum Status\n{\n    case Ready;\n}\n"];
        yield 'mixed group import' => ['use Vendor\\Package\\{Thing as Alias, function f, const LIMIT};', "use Vendor\\Package\\{Thing as Alias, function f, const LIMIT};\n"];
        yield 'typed import list' => ['use function Vendor\\f as alias, Vendor\\g;', "use function Vendor\\f as alias, Vendor\\g;\n"];
        yield 'class modifiers' => ['#[Attr] final class C extends Base implements I, J {}', "#[Attr]\nfinal class C extends Base implements I, J\n{\n}\n"];
        yield 'empty class' => ['class C {}', "class C\n{\n}\n"];
        yield 'method modifiers' => ['abstract class C { abstract protected function f(int $x): int; final public static function &g(): int { return $x; } }', "abstract class C\n{\n    abstract protected function f(int \$x): int;\n    final public static function &g(): int {\n        return \$x;\n    }\n}\n"];
        yield 'property modifiers' => ['class C { public private(set) int $x = 1; private static string $name = "x"; public readonly int $id; }', "class C\n{\n    public private(set) int \$x = 1;\n    private static string \$name = \"x\";\n    public readonly int \$id;\n}\n"];
        yield 'arrays' => ['$x = array(1 => 2, ...$items); $y = [1, 2 => 3];', "\$x = array(1 => 2, ...\$items);\n\$y = [1, 2 => 3];\n"];
        yield 'arrow' => ['$f = static fn&(int $x): int => $x; $g = fn() => 1;', "\$f = static fn&(int \$x): int => \$x;\n\$g = fn() => 1;\n"];
        yield 'yield' => ['function f() { yield 1 => 2; yield from $items; yield; }', "function f() {\n    (yield 1 => 2);\n    (yield from \$items);\n    (yield);\n}\n"];
        yield 'closures' => ['$f = static function &(int &$x, string ...$rest) use ($y): int { return $x; }; $g = function () {};', "\$f = static function &(int &\$x, string ...\$rest) use (\$y): int {\n    return \$x;\n};\n\$g = function () {\n};\n"];
        yield 'promoted params' => ['class C { public function __construct(public readonly int $id, private string $name = "x") {} }', "class C\n{\n    public function __construct(public readonly int \$id, private string \$name = \"x\") {\n    }\n}\n"];
        yield 'dnf signature' => ['function f((A&B)|C $x): (A&B)|C { return $x; }', "function f((A&B)|C \$x): (A&B)|C {\n    return \$x;\n}\n"];
    }

    #[DataProvider('syntaxCases')]
    #[Test]
    public function exactSyntaxRemainsStableAcrossThreePrintCycles(string $source, string $expected): void
    {
        $parser = new PhpParser();
        $config = new ParseConfig(bind: false, typeCheck: false);
        $printer = new PrettyPrinter(strict: true);
        $input = '<?php ' . $source;
        for ($cycle = 0; $cycle < 3; ++$cycle) {
            $result = $parser->parse($input, $config);
            self::assertFalse($result->hasErrors(), $input);
            self::assertInstanceOf(BlockNode::class, $result->ast);
            $output = $printer->printFile($result->ast);
            self::assertSame("<?php\n\n" . $expected, $output);
            try {
                self::assertNotEmpty(token_get_all($output, TOKEN_PARSE));
            } catch (\ParseError $error) {
                self::fail('PrettyPrinter produced invalid PHP: ' . $error->getMessage());
            }
            $input = $output;
        }
    }
}
