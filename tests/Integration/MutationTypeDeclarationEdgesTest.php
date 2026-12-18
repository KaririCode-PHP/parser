<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Parser\ResourceBudget;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\Core\Semantic\TypeDeclarationRules;
use KaririCode\Parser\Core\Semantic\TypeDeclarationScope;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\ValueObject\SemanticContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Edges of TypeDeclarationRules that escaped mutants of the full gate
 * showed untested: closure and arrow-function return types, names in
 * other cases or forms than the plain one, and where the budget is polled
 * while unions, intersections and DNF types are checked.
 */
final class MutationTypeDeclarationEdgesTest extends TestCase
{
    /**
     * Each verdict is that of `php -l` on Zend 8.4.28.
     *
     * @return array<string, array{string, list<string>}>
     */
    public static function declarations(): array
    {
        return [
            'a closure return type' => ['$f = function (): void|int {};', ['Void can only be used as a standalone type']],
            'an arrow function return type' => ['$f = fn(): void|int => 1;', ['Void can only be used as a standalone type']],
            'void in capitals in a union' => ['function f(): VOID|int {}', ['Void can only be used as a standalone type']],
            'qualified classes in an intersection' => ['function f(\A&\B $x) {}', []],
            'a namespace-relative name in the global namespace' => ['function f(namespace\A|A $x) {}', ['Duplicate type a is redundant']],
        ];
    }

    /** @param list<string> $messages */
    #[DataProvider('declarations')]
    #[Test]
    public function declaredTypesAreCheckedAsZendChecksThem(string $source, array $messages): void
    {
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse('<?php ' . $source, new ParseConfig(targetVersion: PhpVersion::Php84));

        self::assertSame($messages, array_column($result->diagnostics->errors(), 'message'));
    }

    /**
     * Polls of the rules alone for one parameter type: per part of a union
     * and of each intersection, per member read while comparing members
     * with `object` and the DNF intersections with each other, and per
     * candidate superset tried. The DNF pair check runs only with two
     * intersections or more, and searches the rarest member's postings.
     *
     * @return array<string, array{string, int}>
     */
    public static function polledTypes(): array
    {
        return [
            'a union with object' => ['int|string|object', 6],
            'an intersection' => ['A&B&C', 3],
            'one DNF intersection' => ['(A&B)|C', 9],
            'DNF intersections sharing members' => ['(A&B)|(A&C&D)|(B&E&F)', 54],
        ];
    }

    #[DataProvider('polledTypes')]
    #[Test]
    public function theBudgetIsPolledAtEveryStepOfTheTypeCheck(string $type, int $polls): void
    {
        $root = (new PhpParser())->parse("<?php function f({$type} \$x) {}", new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertNotNull($root);
        $param = self::firstParam($root);
        self::assertNotNull($param);
        $count = 0;
        $bag = new DiagnosticBag();
        $budget = new ResourceBudget(new ResourceLimits(cancellationProbe: static function () use (&$count): bool {
            ++$count;

            return false;
        }), $bag);
        $scope = new TypeDeclarationScope(TypeDeclarationRules::SCOPE_NONE, new SemanticContext(budget: $budget), null, [null, null, '']);

        TypeDeclarationRules::checkOwner($param, $bag, $scope);

        self::assertSame([], $bag->errors());
        self::assertSame($polls, $count);
    }

    private static function firstParam(Node $node): ?ParamNode
    {
        if ($node instanceof ParamNode) {
            return $node;
        }
        foreach ($node->children() as $child) {
            $param = self::firstParam($child);
            if ($param !== null) {
                return $param;
            }
        }

        return null;
    }
}
