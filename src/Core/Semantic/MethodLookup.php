<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\MethodNode;
use KaririCode\Parser\Core\AST\Decl\TraitUseNode;
use KaririCode\Parser\Enum\Visibility;

/**
 * Bounded method lookup and conservative visibility checks.
 *
 * Preconditions: compiler-valid classes from the nominal index.
 * Thread-safety: immutable configuration.
 * Side effects: none; magic fallback and traits are not executed.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\AST\Stmt\BlockNode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Core\Semantic\MethodLookup;
 * use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
 *
 * $source = '<?php class Base { public function total() {} } class Invoice extends Base {}';
 * $ast = (new PhpParser())->parse($source)->ast;
 * assert($ast instanceof BlockNode);
 * $index = NominalTypeIndex::fromBlock($ast);
 * assert($index !== null);
 *
 * $lookup = new MethodLookup($index);
 * $lineage = $lookup->lineage('invoice');
 * assert($lineage !== null);
 * $method = $lookup->select($lineage, 'total');
 *
 * assert($method?->owner === 'base' && $method->calledClass === 'invoice');
 * assert($lookup->accessible($method, scope: null));
 * ```
 *
 * References: PHP method inheritance and visibility.
 *
 * @experimental
 */
final readonly class MethodLookup
{
    private const int MAX_MEMBERS = 256;

    public function __construct(private NominalTypeIndex $index) {}

    /** @return array<string, ClassNode>|null */
    public function lineage(string $class): ?array
    {
        $lineage = $this->index->classLineage($class);

        if ($lineage === null) {
            return null;
        }

        foreach ($lineage as $declaration) {
            if (!self::supported($declaration)) {
                return null;
            }
        }

        return $lineage;
    }

    private static function supported(ClassNode $node): bool
    {
        if (count($node->members()) > self::MAX_MEMBERS) {
            return false;
        }

        foreach ($node->members() as $member) {
            if ($member instanceof TraitUseNode) {
                return false;
            }
        }

        return true;
    }

    /**
     * The first declaration of $method up $lineage. An instance call from a
     * class scope takes a private method that scope declares first, which
     * no subclass overrides; a static call or one from no scope passes none.
     *
     * @param array<string, ClassNode> $lineage
     */
    public function select(array $lineage, string $method, ?string $privateScope = null): ?ResolvedMethod
    {
        if ($privateScope !== null && isset($lineage[$privateScope])) {
            $lexical = self::declared($lineage[$privateScope], $method);

            if ($lexical !== null && $lexical->visibility() === Visibility::Private) {
                return new ResolvedMethod(owner: $privateScope, declaration: $lexical, calledClass: array_key_first($lineage));
            }
        }

        foreach ($lineage as $owner => $class) {
            $candidate = self::declared($class, $method);

            if ($candidate !== null) {
                return new ResolvedMethod(owner: $owner, declaration: $candidate, calledClass: array_key_first($lineage));
            }
        }

        return null;
    }

    private static function declared(ClassNode $class, string $method): ?MethodNode
    {
        foreach ($class->members() as $member) {
            if ($member instanceof MethodNode && strtolower($member->name()) === $method) {
                return $member;
            }
        }

        return null;
    }

    public function accessible(ResolvedMethod $method, ?string $scope): bool
    {
        if ($method->declaration->visibility() === Visibility::Public) {
            return true;
        }

        if ($scope === null || $this->index->declaration($scope) === null) {
            return false;
        }

        if ($method->declaration->visibility() === Visibility::Private) {
            return $scope === $method->owner;
        }

        return $this->index->isSubtype($scope, $method->owner) === true
            || $this->index->isSubtype($method->owner, $scope) === true;
    }
}
