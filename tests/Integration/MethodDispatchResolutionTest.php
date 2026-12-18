<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Expr\MethodCallNode;
use KaririCode\Parser\Core\AST\Expr\StaticCallNode;
use KaririCode\Parser\Core\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\MethodDispatchContext;
use KaririCode\Parser\Core\Semantic\MethodDispatchResolver;
use KaririCode\Parser\Core\Semantic\NominalNameContext;
use KaririCode\Parser\Core\Semantic\NominalTypeIndex;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MethodDispatchResolutionTest extends TestCase
{
    private const string SOURCE = 'class A { public function work() {} final public function fixed() {} private function hidden() {} protected function shared() {} public static function make() {} } class B extends A { public function work() {} public function hidden() {} public static function make() {} } class C extends A {} final class D extends A {}';

    #[Test]
    public function overrideAndCaseInsensitiveMethodName(): void
    {
        $resolver = self::resolver();
        $result = $resolver->instance(self::method('$a->WORK()'), AbstractType::exactObject('B'));
        self::assertNotNull($result);
        self::assertSame('b::work', $result->uniqueImplementation()?->key());
    }

    #[Test]
    public function inheritedBodyPreservesCalledClass(): void
    {
        $resolver = self::resolver();
        $result = $resolver->instance(self::method('$a->work()'), AbstractType::exactObject('C'));
        self::assertNotNull($result);
        $target = $result->uniqueImplementation();
        self::assertNotNull($target);
        self::assertSame('a::work', $target->key());
        self::assertSame('c', $target->calledClass);
    }

    #[Test]
    public function polymorphicTargetsAndSharedBodyRemainDistinct(): void
    {
        $resolver = self::resolver();
        $call = self::method('$a->work()');
        $result = $resolver->instance($call, AbstractType::exactObject('B')->join(AbstractType::exactObject('C')));
        self::assertNotNull($result);
        self::assertCount(2, $result->targets);
        self::assertNull($result->uniqueImplementation());
        $shared = $resolver->instance($call, AbstractType::exactObject('C')->join(AbstractType::exactObject('D')));
        self::assertNotNull($shared);
        $target = $shared->uniqueImplementation();
        self::assertNotNull($target);
        self::assertSame('a::work', $target->key());
        self::assertNull($target->calledClass);
    }

    #[Test]
    public function lexicalPrivateMethodIsNotOverriddenByChildPublicMethod(): void
    {
        $resolver = self::resolver();
        $call = self::method('$a->hidden()');
        $receiver = AbstractType::exactObject('B');
        self::assertSame('b::hidden', $resolver->instance($call, $receiver)?->uniqueImplementation()?->key());
        $inside = $resolver->instance(call: $call, receiver: $receiver, context: new MethodDispatchContext(scope: 'A'));
        self::assertNotNull($inside);
        self::assertSame('a::hidden', $inside->uniqueImplementation()?->key());
        self::assertNull($resolver->instance($call, AbstractType::exactObject('A')));
    }

    #[Test]
    public function aScopeOutsideTheReceiverLineageHasNoLexicalPrivateMethod(): void
    {
        $resolver = self::resolver();

        // B is C's sibling: none of B's private methods is in C's lineage.
        $sibling = $resolver->instance(call: self::method('$a->work()'), receiver: AbstractType::exactObject('C'), context: new MethodDispatchContext(scope: 'B'));

        self::assertSame('a::work', $sibling?->uniqueImplementation()?->key());
    }

    #[Test]
    public function protectedVisibilityRequiresRelatedScope(): void
    {
        $resolver = self::resolver();
        $call = self::method('$a->shared()');
        $receiver = AbstractType::exactObject('B');
        self::assertNull($resolver->instance($call, $receiver));
        self::assertNotNull($resolver->instance(call: $call, receiver: $receiver, context: new MethodDispatchContext(scope: 'B')));
    }

    #[Test]
    public function finalMethodsDoNotRequireSubclassEnumeration(): void
    {
        $resolver = self::resolver();
        $target = $resolver->finalInstance('A', 'fixed');
        self::assertNotNull($target);
        self::assertSame('a::fixed', $target->key());
        self::assertNull($target->calledClass);
        self::assertNull($resolver->finalInstance('A', 'work'));
        $finalClass = $resolver->finalInstance('D', 'work');
        self::assertNotNull($finalClass);
        self::assertSame('d', $finalClass->calledClass);
    }

    #[Test]
    public function staticCallsSeparateLexicalSelectionAndForwardedClass(): void
    {
        $resolver = self::resolver();
        $context = new MethodDispatchContext(scope: 'B', calledClass: 'B');
        $parent = $resolver->staticCall(self::staticMethod('parent::make()'), $context);
        self::assertNotNull($parent);
        self::assertSame('a::make', $parent->key());
        self::assertSame('b', $parent->calledClass);
        $lexical = $resolver->staticCall(self::staticMethod('self::make()'), new MethodDispatchContext(scope: 'A', calledClass: 'B'));
        self::assertNotNull($lexical);
        self::assertSame('a::make', $lexical->key());
        self::assertSame('b', $lexical->calledClass);
        $late = $resolver->staticCall(self::staticMethod('static::make()'), new MethodDispatchContext(scope: 'A', calledClass: 'B'));
        self::assertNotNull($late);
        self::assertSame('b::make', $late->key());
        self::assertNull($resolver->staticCall(self::staticMethod('static::make()'), new MethodDispatchContext(scope: 'A')));
        $explicit = $resolver->staticCall(self::staticMethod('A::make()'), $context);
        self::assertNotNull($explicit);
        self::assertSame('a', $explicit->calledClass);
    }

    #[Test]
    public function namespacedStaticCallResolvesImportedClass(): void
    {
        $resolver = self::resolver('namespace Model { class A { public static function make() {} } }');
        $context = new MethodDispatchContext(names: new NominalNameContext('App', ['alias' => 'model\a']));
        $target = $resolver->staticCall(self::staticMethod('Alias::make()'), $context);
        self::assertNotNull($target);
        self::assertSame('model\a::make', $target->key());
    }

    #[Test]
    public function unsupportedDispatchNeverReturnsPartialTargets(): void
    {
        $resolver = self::resolver(self::SOURCE . ' class T { use MissingTrait; } class U extends MissingParent {} class M { public function __call($name, $arguments) {} }');
        $call = self::method('$a->work()');
        foreach (['T', 'U', 'M', 'Missing'] as $name) {
            self::assertNull($resolver->instance($call, AbstractType::exactObject($name)));
        }
        self::assertNull($resolver->instance($call, AbstractType::exactObject('B')->join(AbstractType::exactObject('Missing'))));
        self::assertNull($resolver->instance($call, AbstractType::of(Kind::Object_)));
        self::assertNull($resolver->instance(self::method('$a?->work()'), AbstractType::exactObject('B')));
        self::assertNull($resolver->instance(self::method('$a->$name()'), AbstractType::exactObject('B')));
        self::assertNull($resolver->staticCall(self::staticMethod('A::work()'), new MethodDispatchContext()));
        self::assertNull($resolver->instance(self::method('$a->make()'), AbstractType::exactObject('B')));
    }

    #[Test]
    public function exactReceiverSetsOfUpToSixteenClassesDispatch(): void
    {
        $classes = '';

        for ($i = 0; $i < 17; ++$i) {
            $classes .= "class K{$i} { public function work() {} } ";
        }

        $resolver = self::resolver($classes);
        $call     = self::method('$a->work()');
        $receiver = AbstractType::exactObject('K0');

        for ($i = 1; $i < 16; ++$i) {
            $receiver = $receiver->join(AbstractType::exactObject("K{$i}"));
        }

        self::assertCount(16, $resolver->instance($call, $receiver)->targets ?? []);
        self::assertNull($resolver->instance($call, $receiver->join(AbstractType::exactObject('K16'))));
    }

    #[Test]
    public function abstractOrPossiblyScalarReceiversAreNotDispatched(): void
    {
        $resolver = self::resolver(self::SOURCE . ' abstract class Abs { public function work() {} }');
        $call     = self::method('$a->work()');

        // No object is exactly of an abstract class; an int has no methods.
        self::assertNull($resolver->instance($call, AbstractType::exactObject('Abs')));
        self::assertNull($resolver->instance($call, AbstractType::exactObject('B')->join(AbstractType::of(Kind::Integer))));
    }

    #[Test]
    public function finalInstanceNamesAMethodInAnyCaseAndSkipsStaticOnes(): void
    {
        $resolver = self::resolver();

        self::assertSame('a::fixed', $resolver->finalInstance('A', 'FIXED')?->key());
        // D is final, but make() is static: no instance call reaches it.
        self::assertNull($resolver->finalInstance('D', 'make'));
    }

    #[Test]
    public function staticCallsNameMethodsAndKeywordsInAnyCase(): void
    {
        $resolver = self::resolver();
        $context  = new MethodDispatchContext(scope: 'A', calledClass: 'B');
        $self     = $resolver->staticCall(self::staticMethod('SELF::MAKE()'), $context);

        self::assertNotNull($self);
        self::assertSame('a::make', $self->key());
        self::assertSame('b', $self->calledClass);
        self::assertSame('a::make', $resolver->staticCall(self::staticMethod('Parent::make()'), new MethodDispatchContext(scope: 'B', calledClass: 'B'))?->key());
        self::assertSame('b::make', $resolver->staticCall(self::staticMethod('Static::make()'), $context)?->key());
    }

    #[Test]
    public function staticCallsTakeTheCalledClassMethodOverALexicalPrivateOne(): void
    {
        // As PHP runs them: static::make() in A calls B::make(), self::make() A's private one.
        $resolver = self::resolver('class A { private static function make() {} } class B extends A { public static function make() {} }');
        $context  = new MethodDispatchContext(scope: 'A', calledClass: 'B');

        self::assertSame('b::make', $resolver->staticCall(self::staticMethod('static::make()'), $context)?->key());
        self::assertSame('a::make', $resolver->staticCall(self::staticMethod('self::make()'), $context)?->key());
    }

    #[Test]
    public function staticCallsOnAnExpressionOrWithoutAClassScopeAreNotResolved(): void
    {
        $resolver = self::resolver();
        $context  = new MethodDispatchContext(scope: 'A', calledClass: 'B');

        // (A) is the constant A, not the class A: the class is known at run time.
        self::assertNull($resolver->staticCall(self::staticMethod('(A)::make()'), $context));
        self::assertNull($resolver->staticCall(self::staticMethod('$x::make()'), $context));

        foreach (['self', 'parent', 'static'] as $keyword) {
            self::assertNull($resolver->staticCall(self::staticMethod("{$keyword}::make()"), new MethodDispatchContext()), $keyword);
            self::assertNull($resolver->staticCall(self::staticMethod("{$keyword}::make()"), new MethodDispatchContext(scope: 'Missing')), $keyword);
        }
    }

    private static function resolver(string $source = self::SOURCE): MethodDispatchResolver
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source);
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $index = NominalTypeIndex::fromBlock($parsed->ast);
        self::assertNotNull($index);

        return new MethodDispatchResolver($index);
    }

    private static function method(string $source): MethodCallNode
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source . ';');
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $node = $parsed->ast->statements()[0]->children()[0];
        self::assertInstanceOf(MethodCallNode::class, $node);

        return $node;
    }

    private static function staticMethod(string $source): StaticCallNode
    {
        $parsed = (new PhpParser())->parse('<?php ' . $source . ';');
        self::assertFalse($parsed->hasErrors(), $source);
        self::assertInstanceOf(BlockNode::class, $parsed->ast);
        $node = $parsed->ast->statements()[0]->children()[0];
        self::assertInstanceOf(StaticCallNode::class, $node);

        return $node;
    }
}
