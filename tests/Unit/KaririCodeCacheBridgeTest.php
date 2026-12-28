<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\AST\Expr\BinaryNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Expr\PrintNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Integration\KaririCodeCacheBridge;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\Comment;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\Span;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class KaririCodeCacheBridgeTest extends TestCase
{
    /** The levels ADR-012 lets a tree nest to in the external cache. */
    private const int LIMIT = 512;

    #[Test]
    public function withoutAnExternalCacheTheInProcessCacheAnswers(): void
    {
        $bridge = new KaririCodeCacheBridge(capacity: 1);
        $tree   = new LiteralNode(TokenKind::LiteralInteger, '1', Span::zero());

        self::assertNull($bridge->get('<?php 1;'));

        $bridge->put('<?php 1;', $tree);
        self::assertSame($tree, $bridge->get('<?php 1;'));

        $bridge->put('<?php 2;', $tree);
        self::assertNull($bridge->get('<?php 1;'), 'capacity 1 evicted the first source');
    }

    #[Test]
    public function theExternalCacheGetsPsr16SafeKeysFromASha224Digest(): void
    {
        $external = new class {
            /** @var array<string, mixed> */
            public array $entries = [];

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->entries[$key] ?? $default;
            }

            public function set(string $key, mixed $value): bool
            {
                $this->entries[$key] = $value;

                return true;
            }
        };
        $tree   = new LiteralNode(TokenKind::LiteralInteger, '1', Span::zero());
        $bridge = new KaririCodeCacheBridge($external);

        $bridge->put('<?php 1;', $tree);

        $key = 'parser.' . hash('sha224', '6:ast-v6<?php 1;');
        self::assertSame([$key], array_keys($external->entries));
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_.]{1,64}\z/', $key);
        self::assertSame($tree, (new KaririCodeCacheBridge($external))->get('<?php 1;'), 'another process finds it');
        self::assertNull((new KaririCodeCacheBridge($external, cacheNamespace: 'ast-v3'))->get('<?php 1;'), 'a tree cached before PHP 8.6 parameter comments and writes is not served');
    }

    /** @return array<string, array{mixed}> what a writer of a shared cache can leave under the key of a source */
    public static function entriesThatAreNoTree(): array
    {
        $tree  = self::literal();
        $class = \sprintf('O:%d:"%s":0:{}', \strlen(LiteralNode::class), LiteralNode::class);

        return [
            'text'                                  => ['not a tree'],
            'the serialized text of a tree'         => [serialize($tree)],
            'true'                                  => [true],
            'a list that holds a tree'              => [[$tree]],
            'an object of another class'            => [new \ArrayObject([$tree])],
            'a closure that would return a tree'    => [static fn(): Node => $tree],
            'a class the unserializer did not allow' => [unserialize($class, ['allowed_classes' => false])],
        ];
    }

    #[DataProvider('entriesThatAreNoTree')]
    #[Group('fail-closed')]
    #[Test]
    public function anExternalEntryThatIsNotATreeIsAMiss(mixed $entry): void
    {
        $external = new class ($entry) {
            public function __construct(private readonly mixed $entry) {}

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->entry;
            }

            public function set(string $key, mixed $value): bool
            {
                return true;
            }
        };
        $bridge = new KaririCodeCacheBridge($external);

        self::assertNull($bridge->get('<?php 1;'), 'the entry is refused');

        $tree = self::literal();
        $bridge->put('<?php 1;', $tree);

        self::assertSame($tree, $bridge->get('<?php 1;'), 'and does not hide the tree of this process');
    }

    /**
     * A tree 512 levels deep, as serialize() writes it, goes to the external
     * cache; one level deeper, it stays in process. Each pair has its deepest
     * level somewhere else: the positions of a span, a comment, an array, a
     * node that two paths share, the second one level deeper.
     *
     * @return array<string, array{Node, Node}>
     */
    public static function treesAtTheLimit(): array
    {
        $limit  = self::LIMIT;
        $shared = static function (int $levels): Node {
            $leaf = self::literal();

            return self::wrapped(new BinaryNode(TokenKind::Plus, self::wrapped($leaf, 1), $leaf, Span::zero()), $levels);
        };

        return [
            'the positions of a span' => [self::wrapped(self::literal(), $limit - 3), self::wrapped(self::literal(), $limit - 2)],
            'a comment'               => [self::wrapped(self::commented(), $limit - 4), self::wrapped(self::commented(), $limit - 3)],
            'an array'                => [self::wrapped(self::arrayed(), $limit - 4), self::wrapped(self::arrayed(), $limit - 3)],
            'a node two paths share'  => [$shared($limit - 5), $shared($limit - 4)],
        ];
    }

    #[DataProvider('treesAtTheLimit')]
    #[Test]
    public function onlyATreeWithinMaxDepthGoesToTheExternalCache(Node $fits, Node $deeper): void
    {
        $limit = self::LIMIT;
        self::assertNotFalse(unserialize(serialize($fits), ['max_depth' => $limit]), 'unserialize() reads the first back');
        self::assertFalse(@unserialize(serialize($deeper), ['max_depth' => $limit]), 'and refuses the second');

        $external = self::externalCache();
        $bridge   = new KaririCodeCacheBridge($external);
        $bridge->put('fits', $fits);
        $bridge->put('deeper', $deeper);

        self::assertSame([self::key('fits')], array_keys($external->entries));
        self::assertSame($deeper, $bridge->get('deeper'), 'the in-process cache keeps it');
    }

    #[Test]
    public function aTreeTooDeepToSerializeInAFiberStaysInProcess(): void
    {
        // serialize() stops near 1,500 levels in the 2 MiB of a Fiber.
        $tree     = self::wrapped(self::literal(), 1600);
        $external = new class {
            /** @var array<string, string> */
            public array $entries = [];

            public function set(string $key, mixed $value): bool
            {
                $this->entries[$key] = serialize($value);

                return true;
            }
        };
        $bridge = new KaririCodeCacheBridge($external);

        (new \Fiber(static fn() => $bridge->put('deep', $tree)))->start();

        self::assertSame([], $external->entries);
        self::assertSame($tree, $bridge->get('deep'));
    }

    #[Test]
    public function aTreeThatPathsShareIsWalkedOnce(): void
    {
        // 2^60 paths through 61 nodes: a walk that followed every path would
        // not end, so one second of CPU time ends the run instead.
        $tree = self::literal();
        for ($i = 0; $i < 60; ++$i) {
            $tree = new BinaryNode(TokenKind::Plus, $tree, $tree, Span::zero());
        }
        $external = self::externalCache();
        $bridge   = new KaririCodeCacheBridge($external);
        $seconds  = (int) ini_get('max_execution_time');

        set_time_limit(1);

        try {
            $bridge->put('shared', $tree);
        } finally {
            set_time_limit($seconds);
        }

        self::assertSame([self::key('shared')], array_keys($external->entries));
    }

    #[Test]
    public function aTreeAtTheParserLimitsStaysInProcess(): void
    {
        $parser   = new PhpParser();
        $config   = new ParseConfig(bind: false, typeCheck: false);
        $external = self::externalCache();
        $bridge   = new KaririCodeCacheBridge($external);
        $plain    = $parser->parse('<?php echo 1;', $config)->ast;
        $chain    = $parser->parse('<?php $t = 1' . str_repeat(' + 1', 8191) . ';', $config)->ast;
        self::assertNotNull($plain);
        self::assertNotNull($chain);

        $bridge->put('plain', $plain);
        $bridge->put('chain', $chain);

        self::assertSame([self::key('plain')], array_keys($external->entries));
    }

    /**
     * An external cache that keeps what it is given.
     *
     * @return object{entries: array<string, mixed>}
     */
    private static function externalCache(): object
    {
        return new class {
            /** @var array<string, mixed> */
            public array $entries = [];

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->entries[$key] ?? $default;
            }

            public function set(string $key, mixed $value): bool
            {
                $this->entries[$key] = $value;

                return true;
            }
        };
    }

    private static function key(string $source): string
    {
        return 'parser.' . hash('sha224', '6:ast-v6' . $source);
    }

    /** Three levels: the literal, its span, the span's positions. */
    private static function literal(): Node
    {
        return new LiteralNode(TokenKind::LiteralInteger, '1', Span::zero());
    }

    /** Four levels: the literal, its attributes, the list of comments, the comment. */
    private static function commented(): Node
    {
        return self::literal()->withAttribute('comments', [new Comment(text: '// c', line: 1, column: 0, offset: 0)]);
    }

    /** Four levels: the literal, its attributes, two arrays; an empty array and an enum case are none. */
    private static function arrayed(): Node
    {
        return self::literal()->withAttribute('x', [[[], TokenKind::Plus]]);
    }

    /** $node under $levels print nodes, one level each. */
    private static function wrapped(Node $node, int $levels): Node
    {
        for ($i = 0; $i < $levels; ++$i) {
            $node = new PrintNode($node, Span::zero());
        }

        return $node;
    }
}
