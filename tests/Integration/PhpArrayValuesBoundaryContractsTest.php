<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\ArrayAccessNode;
use KaririCode\Parser\Core\AST\Expr\ArrayItemNode;
use KaririCode\Parser\Core\AST\Expr\ArrayLiteralNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\HeapFlowState;
use KaririCode\Parser\Core\Semantic\PhpArrayValues;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PhpArrayValuesBoundaryContractsTest extends TestCase
{
    #[Test]
    public function literalKeyCanonicalizationPreservesNativeIdentity(): void
    {
        $values = new PhpArrayValues();
        foreach (['0', '12', '-12', '012', '-0', '', 'a:b', 'a_b'] as $key) {
            $literal = new LiteralNode(TokenKind::LiteralString, "'" . $key . "'", Span::zero());
            self::assertSame(array_key_first([$key => true]), $values->key($literal));
        }
        foreach (['0', '999999999'] as $key) {
            self::assertSame((int) $key, $values->key(new LiteralNode(TokenKind::LiteralInteger, $key, Span::zero())));
        }
        foreach (['01', '1000000000', '0x10', '1_000'] as $key) {
            self::assertNull($values->key(new LiteralNode(TokenKind::LiteralInteger, $key, Span::zero())));
        }
        self::assertNull($values->key(new LiteralNode(TokenKind::LiteralFloat, '1.5', Span::zero())));
        self::assertNull($values->key(null));
    }

    #[Test]
    public function implicitIndexesAreOnlyInferredBeforeExplicitKeys(): void
    {
        $values = new PhpArrayValues();
        $span = Span::zero();
        $scalar = new LiteralNode(TokenKind::LiteralInteger, '1', $span);
        $implicit = new ArrayItemNode(null, $scalar, false, $span);
        $explicit = new ArrayItemNode(new LiteralNode(TokenKind::LiteralString, "'id'", $span), $scalar, false, $span);
        self::assertSame(3, $values->literalKey($implicit, 3, false));
        self::assertNull($values->literalKey($implicit, 3, true));
        self::assertSame('id', $values->literalKey($explicit, 3, true));
        self::assertNull($values->literal(new ArrayLiteralNode([$explicit, $implicit], $span), HeapFlowState::empty()));
        self::assertNull($values->literal(new ArrayLiteralNode([null], $span), HeapFlowState::empty()));
        self::assertNull($values->literal(new ArrayLiteralNode([new ArrayItemNode(null, $scalar, true, $span)], $span), HeapFlowState::empty()));
    }

    #[Test]
    public function literalDepthAndLocalUnknownValuesFailClosed(): void
    {
        $values = new PhpArrayValues();
        $span = Span::zero();
        $input = HeapFlowState::empty();
        $empty = new ArrayLiteralNode([], $span);
        self::assertNotNull($values->literal($empty, $input, ArraySnapshot::MAX_DEPTH));
        self::assertNull($values->literal($empty, $input, ArraySnapshot::MAX_DEPTH + 1));
        self::assertNull($values->cell(new VariableNode('$unknown', $span), $input));
        $cell = $values->cell(new LiteralNode(TokenKind::LiteralString, "'value'", $span), $input);
        self::assertNotNull($cell);
        self::assertTrue($cell->type->equivalent(AbstractType::of(Kind::String_)));
        self::assertTrue($cell->points->equivalent(PointsToSet::nonHeap()));
    }

    #[Test]
    public function exactAndFiniteOffsetPathsRemainDistinct(): void
    {
        $values = new PhpArrayValues();
        $span = Span::zero();
        $input = HeapFlowState::empty();
        $type = AbstractType::of(Kind::String_);
        $types = $input->types->assign('$key', $type, ['a']);
        $single = $input->withTypes($types);
        $multiple = $input->withTypes($types->assign('$key', $type, ['a', 'b']));
        $key = new VariableNode('$key', $span);
        $array = new VariableNode('$array', $span);
        $access = new ArrayAccessNode($array, $key, $span);
        self::assertSame('a', $values->key($key, $single));
        self::assertNull($values->key($key, $multiple));
        self::assertSame(['$array', ['a']], $values->accessPath($access, $single));
        self::assertNull($values->accessPath($access, $multiple));
        self::assertSame(['$array', ['a', 'b']], $values->finiteAccess($access, $multiple));
        $nested = new ArrayAccessNode($access, new LiteralNode(TokenKind::LiteralInteger, '0', $span), $span);
        self::assertSame(['$array', ['a', 0]], $values->accessPath($nested, $single));
        self::assertNull($values->finiteAccess($nested, $single));
        self::assertNull($values->accessPath(new ArrayAccessNode($array, null, $span), $single));
    }

    #[Test]
    public function referenceBearingArrayCannotBeCopiedAsOrdinaryCell(): void
    {
        $values = new PhpArrayValues();
        $span = Span::zero();
        $scalar = new HeapCell(AbstractType::of(Kind::String_), PointsToSet::nonHeap());
        $snapshot = ArraySnapshot::empty()->write('key', $scalar);
        self::assertNotNull($snapshot);
        $type = AbstractType::of(Kind::Array_);
        $plain = HeapFlowState::empty()->assign('$array', $type, PointsToSet::unknown(), $snapshot);
        $variable = new VariableNode('$array', $span);
        self::assertNotNull($values->cell($variable, $plain));
        self::assertNull($values->referenceArraySource($variable, $plain));
        $tracked = $plain->registerReferenceElement('$array', 'key');
        self::assertNull($values->cell($variable, $tracked));
        self::assertSame(['$array', null], $values->referenceArraySource($variable, $tracked));
        self::assertNotNull($values->cell($variable, $plain));
    }
}
