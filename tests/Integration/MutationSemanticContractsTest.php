<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\TypeNode;
use KaririCode\Parser\Core\AST\Expr\NameNode;
use KaririCode\Parser\Core\AST\Expr\UnaryNode;
use KaririCode\Parser\Core\AST\Expr\VariableNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\AllocationMultiplicity as Multiplicity;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\ArraySnapshot;
use KaririCode\Parser\Core\Semantic\ArrayValueState;
use KaririCode\Parser\Core\Semantic\EscapeState;
use KaririCode\Parser\Core\Semantic\FunctionParameterEffect;
use KaririCode\Parser\Core\Semantic\FunctionSignatureTypes;
use KaririCode\Parser\Core\Semantic\HeapCell;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\MemoryLocation;
use KaririCode\Parser\Core\Semantic\PointsToSet;
use KaririCode\Parser\Core\Semantic\PointsToState;
use KaririCode\Parser\Core\Semantic\PredicateConstraints;
use KaririCode\Parser\Core\Semantic\PredicateRefiner;
use KaririCode\Parser\Core\Semantic\TypeEnvironment;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MutationSemanticContractsTest extends TestCase
{
    #[Test]
    public function allocationMultiplicityJoinIsTheMaximumInAllNineCases(): void
    {
        $cases = [Multiplicity::None, Multiplicity::AtMostOne, Multiplicity::Many];

        foreach ($cases as $i => $left) {
            foreach ($cases as $j => $right) {
                self::assertSame($cases[max($i, $j)], $left->join($right));
            }
        }
    }

    /** @return iterable<string, array{list<Kind>}> */
    public static function nativePredicates(): iterable
    {
        yield '\IS_INT' => [[Kind::Integer]];
        yield '\is_integer' => [[Kind::Integer]];
        yield '\is_long' => [[Kind::Integer]];
        yield '\is_string' => [[Kind::String_]];
        yield '\is_float' => [[Kind::Float_]];
        yield '\is_double' => [[Kind::Float_]];
        yield '\is_bool' => [[Kind::True_, Kind::False_]];
        yield '\is_null' => [[Kind::Null_]];
        yield '\is_array' => [[Kind::Array_]];
        yield '\is_object' => [[Kind::Object_]];
        yield '\is_scalar' => [[Kind::Integer, Kind::Float_, Kind::String_, Kind::True_, Kind::False_]];
    }

    #[DataProvider('predicateCases')]
    #[Test]
    public function nativePredicateCategoriesAndComplements(string $name, AbstractType $expected): void
    {
        $actual = PredicateConstraints::native($name);
        self::assertNotNull($actual);
        self::assertTrue($actual->equivalent($expected));
        $complement = PredicateConstraints::complement($actual);
        self::assertTrue($actual->meet($complement)->isBottom());
        self::assertTrue($actual->join($complement)->isUnknown());
    }

    /** @return iterable<string, array{string, AbstractType}> */
    public static function predicateCases(): iterable
    {
        foreach (self::nativePredicates() as $name => [$kinds]) {
            yield $name => [$name, AbstractType::of(...$kinds)];
        }
    }

    #[Test]
    public function unknownOrUnqualifiedPredicatesAreNotCertified(): void
    {
        foreach (['is_int', '\is_resource', '\is_real', '\custom', ''] as $name) {
            self::assertNull(PredicateConstraints::native($name));
        }
    }

    /** @return iterable<string, array{string, AbstractType}> */
    public static function signatureCases(): iterable
    {
        yield 'mixed' => ['MiXeD', AbstractType::unknown()];
        yield 'int' => ['INT', AbstractType::of(Kind::Integer)];
        yield 'float' => ['FLOAT', AbstractType::of(Kind::Float_)];
        yield 'string' => ['STRING', AbstractType::of(Kind::String_)];
        yield 'bool' => ['BOOL', AbstractType::of(Kind::True_, Kind::False_)];
        yield 'true' => ['TRUE', AbstractType::of(Kind::True_)];
        yield 'false' => ['FALSE', AbstractType::of(Kind::False_)];
        yield 'null' => ['NULL', AbstractType::of(Kind::Null_)];
        yield 'array' => ['ARRAY', AbstractType::of(Kind::Array_)];
        yield 'object' => ['OBJECT', AbstractType::of(Kind::Object_)];
    }

    #[DataProvider('signatureCases')]
    #[Test]
    public function signatureCategoriesAreCaseInsensitive(string $name, AbstractType $expected): void
    {
        $type = FunctionSignatureTypes::resolve(self::type($name));
        self::assertNotNull($type);
        self::assertTrue($type->equivalent($expected));
    }

    #[Test]
    public function signatureRejectsUnsupportedNodesAndBounds(): void
    {
        self::assertNull(FunctionSignatureTypes::resolve(new NameNode('int', Span::zero())));
        self::assertNull(FunctionSignatureTypes::resolve(self::type('External')));
        self::assertNull(FunctionSignatureTypes::resolve(self::union([])));
        $parts = array_fill(0, 16, self::type('int'));
        $result = FunctionSignatureTypes::resolve(self::union($parts));
        self::assertNotNull($result);
        self::assertTrue($result->equivalent(AbstractType::of(Kind::Integer)));
        self::assertNull(FunctionSignatureTypes::resolve(self::union([...$parts, self::type('bool')])));
        self::assertNull(FunctionSignatureTypes::resolve(self::union([new NameNode('int', Span::zero())])));
        self::assertNull(FunctionSignatureTypes::resolve(self::union([self::union([self::type('int')])])));
    }

    #[Test]
    public function voidAndScalarSignatureContracts(): void
    {
        $null = AbstractType::of(Kind::Null_);
        $void = self::type('VOID');
        self::assertTrue(FunctionSignatureTypes::acceptsReturn(declared: $void, value: $null, explicitValue: false));
        self::assertFalse(FunctionSignatureTypes::acceptsReturn(declared: $void, value: $null, explicitValue: true));
        self::assertFalse(FunctionSignatureTypes::acceptsReturn(declared: self::type('null'), value: $null, explicitValue: false));
        foreach (Kind::cases() as $kind) {
            $expected = !in_array(needle: $kind, haystack: [Kind::Array_, Kind::Object_, Kind::Resource_], strict: true);
            self::assertSame($expected, FunctionSignatureTypes::scalarValues()->contains($kind));
            self::assertSame($expected, FunctionParameterEffect::scalar(AbstractType::of($kind)));
        }
        self::assertFalse(FunctionParameterEffect::scalar(AbstractType::bottom()));
    }

    #[Test]
    public function bottomIsNotAnAcceptedParameterType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FunctionParameterEffect(AbstractType::bottom());
    }

    #[Test]
    public function predicateDepthBoundaryDoesNotCertifyUnsupportedDepth(): void
    {
        $refiner = new PredicateRefiner();
        $input = TypeEnvironment::empty()->assign('$x', AbstractType::of(Kind::True_, Kind::False_));
        $node = new VariableNode('$x', Span::zero());

        for ($depth = 1; $depth <= 8; ++$depth) {
            $node = new UnaryNode(operator: TokenKind::BoolNot, operand: $node, prefix: true, nodeSpan: Span::zero());
            $state = $refiner->refine(node: $node, input: $input, truth: true);
            self::assertNotNull($state);
            self::assertSame($depth === 8, $state->isQuarantined());
            if ($depth < 8) {
                self::assertTrue($state->typeOf('$x')->equivalent(AbstractType::of($depth % 2 === 0 ? Kind::True_ : Kind::False_)));
            }
        }
    }

    #[Test]
    public function regionAndLocationKeysPreserveCanonicalIdentity(): void
    {
        $region = new HeapRegion(HeapRegionKind::Object_, 'file:42');
        self::assertSame('Object_:7:file:42', $region->key());
        $location = MemoryLocation::property(region: $region, name: 'Field', declaringClass: '\App\A');
        self::assertSame('Object_:7:file:42:p:5:app\a:Field', $location->key());
        self::assertTrue($location->equivalent(MemoryLocation::property(region: $region, name: 'Field', declaringClass: 'APP\A')));
        self::assertFalse($location->equivalent(MemoryLocation::property(region: $region, name: 'field', declaringClass: 'APP\A')));
        $array = new HeapRegion(HeapRegionKind::Array_, 'a');
        self::assertSame('Array_:1:a:i:1', MemoryLocation::element($array, '1')->key());
        self::assertSame('Array_:1:a:s:01', MemoryLocation::element($array, '01')->key());
    }

    #[Test]
    public function pointsToEquivalenceDistinguishesUnknownFromNonHeap(): void
    {
        $unknown = PointsToSet::unknown();
        self::assertTrue($unknown->mayBeNonHeap);
        self::assertFalse($unknown->equivalent(PointsToSet::nonHeap()));
        $region = new HeapRegion(HeapRegionKind::Object_, 'r');
        $points = PointsToSet::region($region);
        self::assertSame([$region], $points->regions());
        self::assertFalse($points->equivalent($points->join(PointsToSet::nonHeap())));
        $state = PointsToState::empty();
        self::assertFalse($state->equivalent($state->invalidate()));
        self::assertFalse($state->equivalent($state->assign('$x', $points)));
        self::assertFalse($state->assign('$x', $points)->equivalent($state->assign('$x', PointsToSet::nonHeap())));
        $once = $state->allocate('$x', $region);
        $many = $once->allocate('$x', $region);
        self::assertSame(Multiplicity::Many, $many->join($once)->multiplicity($region));
        self::assertFalse($once->equivalent($many));
    }

    #[Test]
    public function cellArrayJoinAndEquivalenceDistinguishMissingShapes(): void
    {
        $type = AbstractType::of(Kind::Array_);
        $points = PointsToSet::unknown();
        $unknownShape = new HeapCell($type, $points);
        $knownShape = HeapCell::forArray(ArraySnapshot::empty());
        self::assertFalse($unknownShape->equivalent($knownShape));
        self::assertFalse($knownShape->equivalent($unknownShape));
        self::assertNull($knownShape->join($unknownShape)->array);
        self::assertNull($unknownShape->join($knownShape)->array);
        self::assertTrue($knownShape->equivalent($knownShape));
        self::assertNotNull($knownShape->join($knownShape)->array);
    }

    #[Test]
    public function saturatedDomainsDifferFromEmptyDomains(): void
    {
        $arrays = ArrayValueState::empty();
        self::assertFalse($arrays->equivalent($arrays->invalidate()));
        self::assertFalse($arrays->equivalent($arrays->assign('$x', ArraySnapshot::empty())));
        $escapes = EscapeState::empty();
        self::assertFalse($escapes->equivalent($escapes->invalidate()));
        self::assertFalse($escapes->equivalent($escapes->expose(PointsToSet::region(new HeapRegion(HeapRegionKind::Object_, 'r')))));
    }

    private static function type(string $name): TypeNode
    {
        return new TypeNode(name: $name, isNullable: false, isUnion: false, isIntersection: false, parts: [], nodeSpan: Span::zero());
    }

    /** @param list<Node> $parts */
    private static function union(array $parts): TypeNode
    {
        return new TypeNode(name: '', isNullable: false, isUnion: true, isIntersection: false, parts: $parts, nodeSpan: Span::zero());
    }
}
