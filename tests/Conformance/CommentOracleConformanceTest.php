<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Conformance;

use KaririCode\Parser\Core\AST\Decl;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\Comment as OurComment;
use KaririCode\Parser\ValueObject\ParseConfig;
use PhpParser\Comment;
use PhpParser\Node as Oracle;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── Comments against nikic/php-parser (ADR-015) ──────────────────────
//
// On the package's own sources, every declaration holds the comments
// nikic/php-parser gives it, and the comments the parser attaches are the
// ones nikic attaches to statements, parameters, property hooks and switch
// cases. nikic also attaches comments to expressions, `else`/`catch`
// clauses and empty statements it makes for trailing comments; ADR-015
// leaves those for later, so they are outside both sides here. A parameter
// also holds the comments between its parts and after it, which PHP 8.6
// reads its doc comment from (ParameterDocCommentConformanceTest); nikic
// gives those to inner nodes or to none, so only the comments before a
// parameter are compared.

final class CommentOracleConformanceTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../src';

    #[Test]
    public function declarationsHoldTheCommentsNikicGivesThem(): void
    {
        $declarations = 0;
        $commented    = 0;

        foreach (self::sources() as $relative => $source) {
            $expected = self::oracleDeclarations($source);
            self::assertSame($expected, self::declarations($source), $relative);

            $declarations += \count($expected);
            $commented    += \count(\array_filter($expected));
        }

        self::assertGreaterThan(5000, $declarations);
        self::assertGreaterThan(1000, $commented);
    }

    #[Test]
    public function theAttachedCommentsAreTheOnesNikicAttachesToStatements(): void
    {
        $comments = 0;

        foreach (self::sources() as $relative => $source) {
            $expected = self::oracleStatementComments($source);
            self::assertSame($expected, self::attachedOffsets($source), $relative);

            $comments += \count($expected);
        }

        self::assertGreaterThan(1000, $comments);
    }

    // ── This parser ──────────────────────────────────────────────────────

    /** @return array<string, list<string>> comment texts by declaration */
    private static function declarations(string $source): array
    {
        $out = [];
        self::collect(self::parse($source), '', $out);

        return $out;
    }

    /** @param array<string, list<string>> $out */
    private static function collect(Node $node, string $scope, array &$out): void
    {
        $key = match (true) {
            $node instanceof Decl\ClassNode, $node instanceof Decl\InterfaceNode, $node instanceof Decl\TraitNode, $node instanceof Decl\EnumNode => 'class ' . ($scope = $node->name()),
            $node instanceof Decl\FunctionNode => 'function ' . ($scope = $node->name()),
            $node instanceof Decl\MethodNode   => 'method ' . ($scope = $scope . '::' . $node->name()),
            $node instanceof Decl\PropertyNode => "property {$scope}::\${$node->name()}",
            $node instanceof Decl\ClassConstantNode => "const {$scope}::{$node->name()}",
            $node instanceof Decl\EnumCaseNode => "case {$scope}::{$node->name()}",
            $node instanceof Decl\ParamNode    => "param {$scope}(\${$node->name()})",
            default                            => null,
        };

        if ($key !== null) {
            $out[$key] = \array_map(static fn(OurComment $comment): string => $comment->text, self::before($node));
        }

        foreach ($node->children() as $child) {
            self::collect($child, $scope, $out);
        }
    }

    /** @return list<int> start offsets of every attached comment, sorted */
    private static function attachedOffsets(string $source): array
    {
        $offsets = [];
        $walk    = static function (Node $node) use (&$walk, &$offsets): void {
            foreach (self::before($node) as $comment) {
                $offsets[] = $comment->offset;
            }

            foreach ($node->children() as $child) {
                $walk($child);
            }
        };
        $walk(self::parse($source));
        \sort($offsets);

        return $offsets;
    }

    /**
     * The comments of $node; of a parameter, those before its first token,
     * its attribute groups included.
     *
     * @return list<OurComment>
     */
    private static function before(Node $node): array
    {
        if (!$node instanceof Decl\ParamNode) {
            return $node->comments();
        }

        $start = ($node->attributeGroups()[0] ?? $node)->span()->start->offset;

        return \array_values(\array_filter($node->comments(), static fn(OurComment $comment): bool => $comment->offset < $start));
    }

    private static function parse(string $source): Node
    {
        $ast = (new PhpParser())->parse($source, new ParseConfig(bind: false, typeCheck: false))->ast;
        self::assertNotNull($ast);

        return $ast;
    }

    // ── nikic/php-parser ─────────────────────────────────────────────────

    /** @return array<string, list<string>> comment texts by declaration, keyed as declarations() keys them */
    private static function oracleDeclarations(string $source): array
    {
        $visitor = new class extends NodeVisitorAbstract {
            /** @var array<string, list<string>> */
            public array $out = [];

            /** @var list<string> */
            private array $scopes = [''];

            #[\Override]
            public function enterNode(Oracle $node): null
            {
                $scope = $this->scopes[\count($this->scopes) - 1];
                $inner = $scope;
                $key   = match (true) {
                    $node instanceof Oracle\Stmt\ClassLike   => 'class ' . ($inner = $node->name?->toString() ?? ''),
                    $node instanceof Oracle\Stmt\Function_   => 'function ' . ($inner = $node->name->toString()),
                    $node instanceof Oracle\Stmt\ClassMethod => 'method ' . ($inner = $scope . '::' . $node->name->toString()),
                    $node instanceof Oracle\Stmt\Property    => "property {$scope}::\${$node->props[0]->name->toString()}",
                    $node instanceof Oracle\Stmt\ClassConst  => "const {$scope}::{$node->consts[0]->name->toString()}",
                    $node instanceof Oracle\Stmt\EnumCase    => "case {$scope}::{$node->name->toString()}",
                    $node instanceof Oracle\Param && $node->var instanceof Oracle\Expr\Variable && \is_string($node->var->name) => "param {$scope}(\${$node->var->name})",
                    default                                  => null,
                };

                if ($key !== null) {
                    $this->out[$key] = \array_values(\array_map(static fn(Comment $comment): string => $comment->getText(), $node->getComments()));
                }

                $this->scopes[] = $inner;

                return null;
            }

            #[\Override]
            public function leaveNode(Oracle $node): null
            {
                \array_pop($this->scopes);

                return null;
            }
        };

        (new NodeTraverser($visitor))->traverse(self::oracle($source));

        return $visitor->out;
    }

    /** @return list<int> start offsets of the comments nikic attaches to statement-like nodes, sorted */
    private static function oracleStatementComments(string $source): array
    {
        $offsets = [];

        foreach ((new NodeFinder())->find(self::oracle($source), self::statementLike(...)) as $node) {
            foreach ($node->getComments() as $comment) {
                $offsets[] = $comment->getStartFilePos();
            }
        }

        \sort($offsets);

        return $offsets;
    }

    /** A statement, parameter or property hook; not a clause, nor the empty statement nikic makes for trailing comments. */
    private static function statementLike(Oracle $node): bool
    {
        if ($node instanceof Oracle\Param || $node instanceof Oracle\PropertyHook) {
            return true;
        }

        $trailing = $node instanceof Oracle\Stmt\Nop && $node->getStartFilePos() > $node->getEndFilePos();
        $clause   = $node instanceof Oracle\Stmt\Else_ || $node instanceof Oracle\Stmt\ElseIf_ || $node instanceof Oracle\Stmt\Catch_ || $node instanceof Oracle\Stmt\Finally_;

        return $node instanceof Oracle\Stmt && !$trailing && !$clause;
    }

    /** @return array<Oracle> */
    private static function oracle(string $source): array
    {
        return (new ParserFactory())->createForNewestSupportedVersion()->parse($source) ?? [];
    }

    // ── Corpus ───────────────────────────────────────────────────────────

    /** @return array<string, string> the package's sources by path */
    private static function sources(): array
    {
        $sources = [];
        $root    = (string) \realpath(self::ROOT);

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $sources[\substr($file->getPathname(), \strlen($root) + 1)] = (string) \file_get_contents($file->getPathname());
            }
        }

        \ksort($sources);

        return $sources;
    }
}
