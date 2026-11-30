<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\AST\Expr\MethodCallNode;
use KaririCode\Parser\AST\Expr\StaticCallNode;
use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\AbstractType;
use KaririCode\Parser\Semantic\MethodDispatchContext;
use KaririCode\Parser\Semantic\MethodDispatchResolver;
use KaririCode\Parser\Semantic\NominalNameContext;
use KaririCode\Parser\Semantic\NominalTypeIndex;
use PHPUnit\Framework\TestCase;

final class MethodDispatchResolutionTest extends TestCase
{
    private const string SOURCE = 'class A { public function work() {} final public function fixed() {} private function hidden() {} protected function shared() {} public static function make() {} } class B extends A { public function work() {} public function hidden() {} public static function make() {} } class C extends A {} final class D extends A {}';

    public function testOverrideAndCaseInsensitiveMethodName(): void
    {
        $resolver = self::resolver();
        $result = $resolver->instance(self::method('$a->WORK()'), AbstractType::exactObject('B'));
        self::assertNotNull($result);
        self::assertSame('b::work', $result->uniqueImplementation()?->key());
    }

    public function testInheritedBodyPreservesCalledClass(): void
    {
        $resolver = self::resolver();
        $result = $resolver->instance(self::method('$a->work()'), AbstractType::exactObject('C'));
        self::assertNotNull($result);
        $target = $result->uniqueImplementation();
        self::assertNotNull($target);
        self::assertSame('a::work', $target->key());
        self::assertSame('c', $target->calledClass);
    }

    public function testPolymorphicTargetsAndSharedBodyRemainDistinct(): void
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

    public function testLexicalPrivateMethodIsNotOverriddenByChildPublicMethod(): void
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

    public function testProtectedVisibilityRequiresRelatedScope(): void
    {
        $resolver = self::resolver();
        $call = self::method('$a->shared()');
        $receiver = AbstractType::exactObject('B');
        self::assertNull($resolver->instance($call, $receiver));
        self::assertNotNull($resolver->instance(call: $call, receiver: $receiver, context: new MethodDispatchContext(scope: 'B')));
    }

    public function testFinalMethodsDoNotRequireSubclassEnumeration(): void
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

    public function testStaticCallsSeparateLexicalSelectionAndForwardedClass(): void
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

    public function testNamespacedStaticCallResolvesImportedClass(): void
    {
        $resolver = self::resolver('namespace Model { class A { public static function make() {} } }');
        $context = new MethodDispatchContext(names: new NominalNameContext('App', ['alias' => 'model\a']));
        $target = $resolver->staticCall(self::staticMethod('Alias::make()'), $context);
        self::assertNotNull($target);
        self::assertSame('model\a::make', $target->key());
    }

    public function testUnsupportedDispatchNeverReturnsPartialTargets(): void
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
