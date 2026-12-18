<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\Tests\CaseBatches;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Default values in inheritance messages (ADR-018) ─────────────────
//
// Zend prints the default of a user parameter as it compiled it: the
// value of a constant expression it folds, the resolved name of a lone
// constant or class constant, `<expression>` for the rest. Each pair
// was recorded from Zend 8.6.0 (8.4.28 and 8.5.13 print the same) in
// the message of a class whose method drops the parameter.

final class DefaultValueTest extends TestCase
{
    /** @return array<int|string, array{string, string}> the default as written (PHP turns integer-like keys into integers); as Zend prints it */
    public static function defaults(): array
    {
        return [
            '1' => ['1', '1'],
            '-1' => ['-1', '-1'],
            '+1' => ['+1', '1'],
            '0x1F' => ['0x1F', '31'],
            '0b101' => ['0b101', '5'],
            '0o17' => ['0o17', '15'],
            '017' => ['017', '15'],
            '1_000' => ['1_000', '1000'],
            '9223372036854775807' => ['9223372036854775807', '9223372036854775807'],
            '9223372036854775808' => ['9223372036854775808', '9.2233720368548E+18'],
            '1.5' => ['1.5', '1.5'],
            '1.0' => ['1.0', '1'],
            '-0.0' => ['-0.0', '-0'],
            '1e100' => ['1e100', '1.0E+100'],
            '0.1 + 0.2' => ['0.1 + 0.2', '0.3'],
            '.5' => ['.5', '0.5'],
            '1E-10' => ['1E-10', '1.0E-10'],
            '"short"' => ['"short"', '\'short\''],
            '"exactly10!"' => ['"exactly10!"', '\'exactly10!\''],
            '"eleven char"' => ['"eleven char"', '\'eleven cha...\''],
            '\'single\'' => ['\'single\'', '\'single\''],
            '"a\\tb"' => ['"a\\tb"', "'a\tb'"],
            'b\'bin\'' => ['b\'bin\'', '\'bin\''],
            '\'it\\\'s\'' => ['\'it\\\'s\'', '\'it\'s\''],
            '""' => ['""', '\'\''],
            'null' => ['null', 'null'],
            'NULL' => ['NULL', 'null'],
            'true' => ['true', 'true'],
            'FALSE' => ['FALSE', 'false'],
            '\\true' => ['\\true', 'true'],
            '\\null' => ['\\null', 'null'],
            '[]' => ['[]', '[]'],
            '[1]' => ['[1]', '[...]'],
            '[1, 2]' => ['[1, 2]', '[...]'],
            'array()' => ['array()', '[]'],
            '[1 => 2]' => ['[1 => 2]', '[...]'],
            '["a" => [1]]' => ['["a" => [1]]', '[...]'],
            '[C]' => ['[C]', '<expression>'],
            '[...[1]]' => ['[...[1]]', '[...]'],
            'C' => ['C', 'N\\C'],
            '\\C' => ['\\C', 'C'],
            'namespace\\C' => ['namespace\\C', 'N\\C'],
            'X\\C' => ['X\\C', 'N\\X\\C'],
            'PHP_INT_MAX' => ['PHP_INT_MAX', 'N\\PHP_INT_MAX'],
            '\\PHP_INT_MAX' => ['\\PHP_INT_MAX', 'PHP_INT_MAX'],
            'Q' => ['Q', 'P\\Q'],
            'Z\\R' => ['Z\\R', 'X\\Y\\R'],
            'self::K' => ['self::K', 'self::K'],
            'parent::K' => ['parent::K', 'parent::K'],
            'A::K' => ['A::K', 'N\\A::K'],
            '\\A::K' => ['\\A::K', 'A::K'],
            'Z::K' => ['Z::K', 'X\\Y::K'],
            'Z\\W::K' => ['Z\\W::K', 'X\\Y\\W::K'],
            'SELF::K' => ['SELF::K', 'SELF::K'],
            'A::class' => ['A::class', '\'N\\A\''],
            'self::class' => ['self::class', '\'N\\A\''],
            'parent::class' => ['parent::class', '\'N\\P0\''],
            'Z::class' => ['Z::class', '\'X\\Y\''],
            '\\DateTime::class' => ['\\DateTime::class', '\'DateTime\''],
            '__LINE__' => ['__LINE__', '9'],
            '__CLASS__' => ['__CLASS__', '\'N\\A\''],
            '__FUNCTION__' => ['__FUNCTION__', '\'f\''],
            '__METHOD__' => ['__METHOD__', '\'N\\A::f\''],
            '__NAMESPACE__' => ['__NAMESPACE__', '\'N\''],
            '__TRAIT__' => ['__TRAIT__', '\'\''],
            '1 + 2' => ['1 + 2', '3'],
            '5 - 7' => ['5 - 7', '-2'],
            '2 * 3' => ['2 * 3', '6'],
            '7 / 2' => ['7 / 2', '3.5'],
            '6 / 3' => ['6 / 3', '2'],
            '7 % 3' => ['7 % 3', '1'],
            '2 ** 3' => ['2 ** 3', '8'],
            '2 ** -1' => ['2 ** -1', '0.5'],
            '1.5 + 1' => ['1.5 + 1', '2.5'],
            '7.5 % 2' => ['7.5 % 2', '<expression>'],
            '"a" . "b"' => ['"a" . "b"', '\'ab\''],
            '"a" . 1' => ['"a" . 1', '\'a1\''],
            '"a" . 1.5' => ['"a" . 1.5', '\'a1.5\''],
            '"a" . true' => ['"a" . true', '\'a1\''],
            '"a" . null' => ['"a" . null', '\'a\''],
            '"a" . false' => ['"a" . false', '\'a\''],
            '1 . 2' => ['1 . 2', '\'12\''],
            '1 << 3' => ['1 << 3', '8'],
            '-8 >> 1' => ['-8 >> 1', '-4'],
            '1 << 64' => ['1 << 64', '0'],
            '-1 >> 70' => ['-1 >> 70', '-1'],
            '6 & 3' => ['6 & 3', '2'],
            '6 | 3' => ['6 | 3', '7'],
            '6 ^ 3' => ['6 ^ 3', '5'],
            '~5' => ['~5', '-6'],
            '~1.5' => ['~1.5', '<expression>'],
            '!true' => ['!true', 'false'],
            '!0' => ['!0', 'true'],
            '!"x"' => ['!"x"', 'false'],
            'true && false' => ['true && false', 'false'],
            'true || false' => ['true || false', 'true'],
            'true and 0' => ['true and 0', 'false'],
            'false or 1' => ['false or 1', 'true'],
            'true xor true' => ['true xor true', 'false'],
            '1 == 1.0' => ['1 == 1.0', 'true'],
            '1 != 2' => ['1 != 2', 'true'],
            '1 === 1' => ['1 === 1', 'true'],
            '1 !== "1"' => ['1 !== "1"', 'true'],
            '1 < 2' => ['1 < 2', 'true'],
            '2 <= 1' => ['2 <= 1', 'false'],
            '3 > 2' => ['3 > 2', 'true'],
            '3 >= 4' => ['3 >= 4', 'false'],
            '1 <=> 2' => ['1 <=> 2', '-1'],
            '"a" == 0' => ['"a" == 0', 'false'],
            '-PHP_INT_MAX' => ['-PHP_INT_MAX', '<expression>'],
            'PHP_INT_MAX + 1' => ['PHP_INT_MAX + 1', '<expression>'],
            'C . "x"' => ['C . "x"', '<expression>'],
            '(1 + 2) * 3' => ['(1 + 2) * 3', '9'],
            '1 ? 2 : 3' => ['1 ? 2 : 3', '2'],
            'null ?? 1' => ['null ?? 1', '1'],
            'new \\stdClass' => ['new \\stdClass', '<expression>'],
            '-"1"' => ['-"1"', '-1'],
            '- -1' => ['- -1', '1'],
            '"1" + 2' => ['"1" + 2', '3'],
            '"1.5" + 1' => ['"1.5" + 1', '2.5'],
            '" 2" * 3' => ['" 2" * 3', '6'],
            'true + 1' => ['true + 1', '2'],
            'null + 1' => ['null + 1', '1'],
            '"abc" . 1' => ['"abc" . 1', '\'abc1\''],
            '1 ?: 2' => ['1 ?: 2', '1'],
            '0 ?: 2' => ['0 ?: 2', '2'],
            'null ?? null' => ['null ?? null', 'null'],
            '[...[]]' => ['[...[]]', '[]'],
            '[...[1], 2]' => ['[...[1], 2]', '[...]'],
            'PHP_EOL ?? 1' => ['PHP_EOL ?? 1', '<expression>'],
            '!null' => ['!null', 'true'],
            '-true' => ['-true', '-1'],
            '-null' => ['-null', '0'],
            '-" 1"' => ['-" 1"', '-1'],
            '"1e3" + 0' => ['"1e3" + 0', '1000'],
            '"9223372036854775808" + 0' => ['"9223372036854775808" + 0', '9.2233720368548E+18'],
            '1 + -1' => ['1 + -1', '0'],
            '1.0 * 3' => ['1.0 * 3', '3'],
            '\\NULL' => ['\\NULL', 'null'],
            '\\TRUE' => ['\\TRUE', 'true'],
            '\\False' => ['\\False', 'false'],
            '-"1.5"' => ['-"1.5"', '-1.5'],
            '+"1.5"' => ['+"1.5"', '1.5'],
            '+"1"' => ['+"1"', '1'],
            '+"abc"' => ['+"abc"', '<expression>'],
            '"abc" + 1' => ['"abc" + 1', '<expression>'],
            'null + "x"' => ['null + "x"', '<expression>'],
            '1 / 0' => ['1 / 0', '<expression>'],
            '1 % 0' => ['1 % 0', '<expression>'],
            '7 - 2.5' => ['7 - 2.5', '4.5'],
            '2 ** 0.5' => ['2 ** 0.5', '1.4142135623731'],
            '2 ** 63' => ['2 ** 63', '9.2233720368548E+18'],
            '-2 ** 2' => ['-2 ** 2', '-4'],
            '7.0 / 2' => ['7.0 / 2', '3.5'],
            '1 << -1' => ['1 << -1', '<expression>'],
            '8 >> 64' => ['8 >> 64', '0'],
            '-8 >> 64' => ['-8 >> 64', '-1'],
            '1 << 63' => ['1 << 63', '-9223372036854775808'],
            '8 >> 1' => ['8 >> 1', '4'],
            '1 << 0' => ['1 << 0', '1'],
            '1.5 | 1' => ['1.5 | 1', '<expression>'],
            '2.0 | 1' => ['2.0 | 1', '3'],
            '"6" & "3"' => ['"6" & "3"', '\'2\''],
            '1 && 2' => ['1 && 2', 'true'],
            '0 || ""' => ['0 || ""', 'false'],
            '"a" xor 0' => ['"a" xor 0', 'true'],
            '[] && 1' => ['[] && 1', 'false'],
            '[1] || 0' => ['[1] || 0', 'true'],
            '1 and 0' => ['1 and 0', 'false'],
            '0 or 0' => ['0 or 0', 'false'],
            '1 < 1' => ['1 < 1', 'false'],
            '1 <= 1' => ['1 <= 1', 'true'],
            '2 > 2' => ['2 > 2', 'false'],
            '2 >= 2' => ['2 >= 2', 'true'],
            '1 != 1' => ['1 != 1', 'false'],
            '"1" == "01"' => ['"1" == "01"', 'true'],
            '1 <=> 1' => ['1 <=> 1', '0'],
            '2 <=> 1' => ['2 <=> 1', '1'],
            '[...[1, 2], ...[3]]' => ['[...[1, 2], ...[3]]', '[...]'],
            '[1, ...[2, 3]]' => ['[1, ...[2, 3]]', '[...]'],
            '[...[1], ...[]]' => ['[...[1], ...[]]', '[...]'],
            'A::CLASS' => ['A::CLASS', '\'N\\A\''],
            'SELF::class' => ['SELF::class', '\'N\\A\''],
            'Parent::class' => ['Parent::class', '\'N\\P0\''],
            '0X1F' => ['0X1F', '31'],
            '0B11' => ['0B11', '3'],
            '0O17' => ['0O17', '15'],
            '1_000.5' => ['1_000.5', '1000.5'],
            '0x7FFFFFFFFFFFFFFF' => ['0x7FFFFFFFFFFFFFFF', '9223372036854775807'],
            '0xFFFFFFFFFFFFFFFF' => ['0xFFFFFFFFFFFFFFFF', '1.844674407371E+19'],
            '0x8000000000000000' => ['0x8000000000000000', '9.2233720368548E+18'],
            '0b1000000000000000000000000000000000000000000000000000000000000000' => ['0b1000000000000000000000000000000000000000000000000000000000000000', '9.2233720368548E+18'],
            '0o1000000000000000000000' => ['0o1000000000000000000000', '9.2233720368548E+18'],
            '07_7' => ['07_7', '63'],
            '-0' => ['-0', '0'],
            '+0.0' => ['+0.0', '0'],
            '\'a\\\\b\'' => ['\'a\\\\b\'', '\'a\\b\''],
            '\'\\\\\'' => ['\'\\\\\'', '\'\\\''],
            '"\\\\"' => ['"\\\\"', '\'\\\''],
            'null ?: 2' => ['null ?: 2', '2'],
            '[] ? 1 : 2' => ['[] ? 1 : 2', '2'],
            '"0" ? 1 : 2' => ['"0" ? 1 : 2', '2'],
            '![]' => ['![]', 'true'],
            '![1]' => ['![1]', 'false'],
            'PHP_INT_MAX * 2' => ['PHP_INT_MAX * 2', '<expression>'],
            '-PHP_INT_MAX - 2' => ['-PHP_INT_MAX - 2', '<expression>'],
            '10 % 3' => ['10 % 3', '1'],
            '-7 % 3' => ['-7 % 3', '-1'],
            '7.9 % 2' => ['7.9 % 2', '<expression>'],
            '7.0 % 2' => ['7.0 % 2', '1'],
            '"7" % 2.0' => ['"7" % 2.0', '1'],
            '5 % 0.5' => ['5 % 0.5', '<expression>'],
            '"6" | 1' => ['"6" | 1', '7'],
            'true | 2' => ['true | 2', '3'],
            '1e30 | 1' => ['1e30 | 1', '<expression>'],
            '"1.5" << 1' => ['"1.5" << 1', '<expression>'],
            '8 >> "1"' => ['8 >> "1"', '4'],
            '"10" % "3"' => ['"10" % "3"', '1'],
            '1 . 2.5' => ['1 . 2.5', '\'12.5\''],
            '1e3 . ""' => ['1e3 . ""', '\'1000\''],
            '0.1 + 0.7' => ['0.1 + 0.7', '0.8'],
            '1/3' => ['1/3', '0.33333333333333'],
        ];
    }

    /** @return array<string, array{array<int|string, array{string, string}>}> eight defaults a data set (CaseBatches) */
    public static function batches(): array
    {
        return CaseBatches::of(self::defaults(), 8);
    }

    /** @param array<int|string, array{string, string}> $defaults */
    #[DataProvider('batches')]
    #[Test]
    public function theDefaultPrintsAsZendPrintsIt(array $defaults): void
    {
        $wrong = [];

        foreach ($defaults as $id => [$default, $printed]) {
            $source = "<?php\nnamespace N;\nuse X\\Y as Z;\nuse const P\\Q;\nconst C = 1;\nclass P0 { const K = 0; }\nclass A extends P0 {\n    const K = 2;\n    function f(\$p = {$default}) {}\n}\nclass B extends A { function f() {} }\n";
            $errors = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse($source, new ParseConfig())->diagnostics->errors();

            $wrong += CaseBatches::mismatches($id, $default, [
                'errors' => [["Declaration of N\\B::f() must be compatible with N\\A::f(\$p = {$printed})"], \array_map(static fn($error): string => $error->message, $errors)],
            ]);
        }

        self::assertSame([], $wrong);
    }
}
