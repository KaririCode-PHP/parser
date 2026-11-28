<?php

declare(strict_types=1);

namespace Fixture\Php84;

use InvalidArgumentException;
use Fixture\Contracts\{Shape, Named as HasName};

use function strlen;
use function array_map;

use const PHP_EOL;

interface HasTitle
{
    public string $title { get; }

    public function describe(): string;
}

interface Labeled
{
    public function label(): string;
}

enum Suit: string implements Labeled
{
    case Hearts = 'H';
    case Spades = 'S';

    public const self Wild = self::Spades;

    public function label(): string
    {
        return match ($this) {
            self::Hearts => 'Red',
            self::Spades, => 'Black',
        };
    }
}

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_PROPERTY)]
final readonly class Marker
{
    public function __construct(public string $label = 'x') {}
}

abstract class Base implements HasTitle
{
    abstract public string $title { get; }

    final public const int VERSION = 84;

    public private(set) int $revision = 0;

    public protected(set) string $owner = 'system';

    public function describe(): string
    {
        return "{$this->title} r{$this->revision}";
    }
}

#[Marker(label: 'user')]
final class User extends Base
{
    private array $tags = [];

    public string $title {
        get => $this->first . ' ' . $this->last;
    }

    public string $email {
        get => $this->email;
        set(string $value) {
            if (!str_contains($value, '@')) {
                throw new InvalidArgumentException('invalid');
            }
            $this->email = strtolower($value);
        }
    }

    public string $slug {
        set => strtolower($value);
    }

    public array $snapshot {
        &get => $this->tags;
    }

    public function __construct(
        public string $first,
        public string $last,
        #[\SensitiveParameter]
        private ?string $secret = null,
        public int $age = 0 {
            set => max(0, $value);
        },
        private (\Countable&\ArrayAccess)|null $bag = null,
        private Clock $clock = new Clock(),
    ) {}

    #[\Override]
    public function describe(): string
    {
        $fmt = sprintf(...);
        $len = strlen(...);

        return $fmt('%s (%d)', parent::describe(), $len(title: $this->title));
    }

    public function withTag(string ...$tags): static
    {
        $clone = clone $this;
        foreach ($tags as $i => &$tag) {
            $tag = trim($tag);
        }
        unset($tag);
        $clone->tags = [...$this->tags, ...$tags];

        return $clone;
    }

    public static function pairs(iterable $rows): \Generator
    {
        static $calls = 0, $seen = [];
        ++$calls;
        foreach ($rows as ['id' => $id, 'data' => [$a, , $c]]) {
            yield $id => [$a, $c];
        }
        yield from self::more();
    }

    private static function more(): \Generator
    {
        yield 1;
    }
}

final class Clock
{
    public function now(): int
    {
        return 0;
    }
}

function render(array $items, ?User $user): string
{
    $out = <<<HTML
        <ul class="{$user?->last}">
          <li>items</li>
        </ul>
        HTML;
    $raw = <<<'RAW'
        literal $not_interpolated
        RAW;
    $total = 0;
    $counter = static fn(int $x): int => $x * 2;
    $acc = function (int $v) use (&$total): void {
        $total += $v;
    };
    $ref = fn&(array &$a) => $a;
    array_map(#[\Pure] static fn($i) => $i, $items);
    $obj = new class (10) {
        public function __construct(public int $n) {}
    };
    $now = new Clock()->now();
    $label = $user?->describe() ?? 'guest';
    [$first, [, $second]] = [1, [2, 3]];
    list('a' => $x, 'b' => $y) = ['a' => 1, 'b' => 2];
    try {
        $n = intdiv(10, $total ?: 1);
    } catch (\DivisionByZeroError|\ArithmeticError) {
        $n = 0;
    } finally {
        $total = -1;
    }
    for ($i = 0, $j = 10; $i < $j; $i++, $j--) {
        if ($i % 2) {
            continue;
        } elseif ($i === 4) {
            break;
        } else {
            $total += $i;
        }
    }
    retry:
    if ($total < 0) {
        $total = 0;
        goto retry;
    }
    return $out . $raw . $label . $now . @$items[99] . (string) $obj->n . PHP_EOL;
}
?>
<?php if (true): ?>
    <p>alt syntax</p>
<?php elseif (false): ?>
<?php else: ?>
<?php endif; ?>
<?php foreach ([1, 2] as $v): ?><i><?= $v ?></i><?php endforeach;
