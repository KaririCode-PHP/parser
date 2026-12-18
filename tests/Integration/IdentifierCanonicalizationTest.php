<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\AST\Decl\UseNode;
use KaririCode\Parser\Enum\AbstractTypeKind as Kind;
use KaririCode\Parser\Enum\HeapRegionKind;
use KaririCode\Parser\Enum\SymbolKind;
use KaririCode\Parser\Core\Semantic\AbstractType;
use KaririCode\Parser\Core\Semantic\HeapRegion;
use KaririCode\Parser\Core\Semantic\MemoryLocation;
use KaririCode\Parser\Core\Semantic\NoDiscardScope;
use KaririCode\Parser\Core\Semantic\ReferenceSlot;
use KaririCode\Parser\Core\Semantic\Symbol\BuiltinRegistry;
use KaririCode\Parser\Core\Semantic\TypeEnvironment;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class IdentifierCanonicalizationTest extends TestCase
{
    #[Test]
    public function classAndFunctionImportsResolveInSeparateNamespaces(): void
    {
        $scope = new NoDiscardScope('App\Feature');
        $span = Span::zero();
        $scope->import(new UseNode('\Vendor\Library', 'Alias', 'class', $span));
        $scope->import(new UseNode('\Vendor\compute', 'Alias', 'function', $span));
        $scope->import(new UseNode('\Other\Implicit', null, 'class', $span));
        $scope->import(new UseNode('\Other\RUN', null, 'function', $span));
        $scope->import(new UseNode('\Vendor\FLAG', 'Ignored', 'const', $span));

        self::assertSame('vendor\library', $scope->attributeName('aLIAS'));
        self::assertSame('vendor\compute', $scope->functionName('ALIAS'));
        self::assertSame('other\implicit', $scope->attributeName('IMPLICIT'));
        self::assertSame('other\run', $scope->functionName('run'));
        self::assertSame('app\feature\run', $scope->attributeName('RUN'));
        self::assertSame('app\feature\implicit', $scope->functionName('Implicit'));
        self::assertSame('app\feature\ignored', $scope->attributeName('Ignored'));
        self::assertSame('app\feature\ignored', $scope->functionName('Ignored'));
    }

    #[Test]
    public function qualifiedAndAbsoluteNamesDoNotLosePathComponents(): void
    {
        $scope = new NoDiscardScope('App\Feature');
        $scope->import(new UseNode('\Vendor\Library', 'Alias', 'class', Span::zero()));
        $scope->import(new UseNode('\Elsewhere\run', 'Run', 'function', Span::zero()));

        foreach ([false, true] as $function) {
            $resolve = $function ? $scope->functionName(...) : $scope->attributeName(...);
            self::assertSame('vendor\library\sub\deep\name', $resolve('ALIAS\Sub\Deep\Name'));
            self::assertSame('app\feature\other\sub\name', $resolve('Other\Sub\Name'));
            self::assertSame('app\feature\local\name', $resolve('NaMeSpAcE\Local\Name'));
            self::assertSame('alias\sub\name', $resolve('\Alias\Sub\Name'));
            self::assertSame('app\feature\run\child', $resolve('Run\Child'));
        }

        self::assertSame('app\feature\mixedname', $scope->declaredFunction('MixedName'));
        $global = new NoDiscardScope('');
        self::assertSame('mixedname', $global->declaredFunction('MixedName'));
        self::assertSame('mixedname', $global->functionName('MixedName'));
        self::assertSame('other\name', $global->attributeName('Other\Name'));
    }

    #[Test]
    public function exactClassesNormalizeOnlyAsciiCaseAndLeadingSeparator(): void
    {
        $a = AbstractType::exactObject('\App\Service');
        $b = AbstractType::exactObject('app\SERVICE');
        $c = AbstractType::exactObject('App\Other\Service');
        self::assertSame('app\service', $a->exactClass());
        self::assertTrue($a->equivalent($b));
        self::assertFalse($a->equivalent($c));
        self::assertSame(['app\other\service', 'app\service'], $a->join($c)->exactClasses());
        self::assertTrue($a->join($b)->equivalent($a));
        self::assertTrue($a->meet($c)->isBottom());
        self::assertFalse(AbstractType::exactObject('App\É')->equivalent(AbstractType::exactObject('App\é')));
    }

    #[Test]
    public function propertiesRetainExactCaseAndDeclaringClassIdentity(): void
    {
        $region = new HeapRegion(HeapRegionKind::Object_, 'scope:1');
        $otherRegion = new HeapRegion(HeapRegionKind::Object_, 'scope:2');
        $upper = MemoryLocation::property($region, 'Value', '\App\Base');
        $same = MemoryLocation::property($region, 'Value', 'app\BASE');
        $lower = MemoryLocation::property($region, 'value', 'App\Base');
        $child = MemoryLocation::property($region, 'Value', 'App\Child');
        $dynamic = MemoryLocation::property($region, 'Value');
        self::assertTrue($upper->equivalent($same));
        self::assertSame($upper->key(), $same->key());
        self::assertSame(ReferenceSlot::heapStorageName($upper), ReferenceSlot::heapStorageName($same));

        foreach ([$lower, $child, $dynamic, MemoryLocation::property($otherRegion, 'Value', 'App\Base')] as $distinct) {
            self::assertFalse($upper->equivalent($distinct));
            self::assertNotSame($upper->key(), $distinct->key());
            self::assertNotSame(ReferenceSlot::heapStorageName($upper), ReferenceSlot::heapStorageName($distinct));
        }
    }

    #[Test]
    public function emptyExplicitDeclaringClassIsRejectedButAbsentOwnerIsValid(): void
    {
        $region = new HeapRegion(HeapRegionKind::Object_, 'scope:1');
        self::assertNotSame('', MemoryLocation::property($region, 'Value')->key());
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Declaring class must not be empty');
        MemoryLocation::property($region, 'Value', '\\');
    }

    #[Test]
    public function localNamesAndReferenceSlotsRemainCaseSensitive(): void
    {
        $int = AbstractType::of(Kind::Integer);
        $str = AbstractType::of(Kind::String_);
        $state = TypeEnvironment::empty()->assign('$Value', $int, [1])->assign('$value', $str, ['one']);
        self::assertTrue($state->typeOf('$Value')->equivalent($int));
        self::assertTrue($state->typeOf('$value')->equivalent($str));
        self::assertSame([1], $state->keyCandidates('$Value'));
        self::assertSame(['one'], $state->keyCandidates('$value'));
        self::assertFalse($state->aliasRelations()->mayAlias('$Value', '$value'));
        self::assertFalse(ReferenceSlot::local('$Value')->equivalent(ReferenceSlot::local('$value')));
        $aliased = $state->bindReference('$Value', '$value')->assign('$Value', $int);
        self::assertTrue($aliased->typeOf('$value')->equivalent($int));
        self::assertTrue($state->typeOf('$value')->equivalent($str));
    }

    #[Test]
    public function portableBuiltinClassAndFunctionNamesIgnoreAsciiCase(): void
    {
        $registry = new BuiltinRegistry();
        self::assertSame(SymbolKind::Function_, BuiltinRegistry::kind('\STRLEN'));
        self::assertSame(SymbolKind::Class_, BuiltinRegistry::kind('\DaTeTiMe'));
        self::assertTrue($registry->has('\ARRAY_MAP', includeRuntime: false));
        self::assertFalse($registry->has('Vendor\ARRAY_MAP', includeRuntime: false));
        self::assertSame(SymbolKind::Constant, BuiltinRegistry::kind('\PHP_EOL'));
        // Runtime-only constants must retain exact spelling.
        self::assertTrue($registry->has('T_STRING'));
        self::assertFalse($registry->has('t_string'));
    }
}
