<?php

declare(strict_types=1);

namespace App\Demo;

use App\Contracts\{Shape, Named as NamedContract};
use function App\Support\helper;
use const App\Support\LIMIT;

const VERSION = '1.0', BUILD = 42;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class Marker
{
    public function __construct(public readonly string $label = 'm') {}
}

interface Measurable extends \Countable
{
    public const int UNIT = 1;

    public string $label { get; }

    public function measure(int|float $value, ?string $unit = null): float;
}

trait Greets
{
    public static int $count = 0;

    abstract protected function name(): string;

    public function greet(string $greeting = 'Hi'): string
    {
        return "{$greeting}, {$this->name()}!";
    }
}

trait Waves
{
    public function greet(): string
    {
        return 'wave';
    }
}

enum Suit: string implements \JsonSerializable
{
    case Hearts = 'H';
    case Spades = 'S';

    const Wild = self::Spades;

    public function color(): string
    {
        return match ($this) {
            self::Hearts => 'Red',
            self::Spades => 'Black',
        };
    }

    public function jsonSerialize(): mixed
    {
        return $this->value;
    }
}

#[Marker('box'), \AllowDynamicProperties]
abstract class Box implements Measurable, NamedContract
{
    use Greets, Waves {
        Greets::greet insteadof Waves;
        Waves::greet as protected wave;
    }

    final public const string KIND = 'box';

    protected static ?self $last = null;

    private array $items = [];

    public private(set) int $size = 0 {
        get => $this->size;
        set(int $value) {
            if ($value < 0) {
                throw new \InvalidArgumentException('negative');
            }
            $this->size = $value;
        }
    }

    public string $label {
        get => strtoupper($this->name());
    }

    public function __construct(
        protected readonly int $width = 1,
        public int $depth { set => $value * 2; },
    ) {
        static::$last = $this;
    }

    abstract protected function name(): string;

    public function measure(int|float $value, ?string $unit = null): float
    {
        return (float) $value * self::UNIT;
    }

    public function count(): int
    {
        return \count($this->items);
    }

    public function &items(): array
    {
        return $this->items;
    }

    public static function make(int ...$sizes): static
    {
        return new static(...$sizes);
    }
}

function flow(iterable $list, int $limit = LIMIT): \Generator
{
    global $config;
    static $calls = 0, $seen;

    ++$calls;
    $seen ??= [];

    foreach ($list as $key => &$value) {
        if ($key === 'skip') {
            continue;
        } elseif ($key === 'stop') {
            break;
        } else {
            $value = $value ?: null;
        }
    }
    unset($value, $seen[0]);

    for ($i = 0, $j = 10; $i < $j; $i++, $j--) {
        while (true) {
            do {
                break 2;
            } while ($i > 5);
        }
    }

    switch ($limit) {
        case 1:
        case 2:
            $x = 'small';
            break;
        default:
            $x = 'big';
    }

    try {
        $r = yield $x => $limit;
        yield from helper($r);
    } catch (\RuntimeException | \LogicException $e) {
        echo $e->getMessage(), PHP_EOL;
    } catch (\Throwable) {
        print 'other';
    } finally {
        $calls--;
    }

    if ($limit > 3):
        echo 'alt';
    elseif ($limit > 2):
        echo 'two';
    else:
        echo 'none';
    endif;

    while ($limit-- > 0):
        $limit -= 1;
    endwhile;

    for (;;):
        break;
    endfor;

    foreach ([[1, 2]] as [$a, $b]):
    endforeach;

    switch ($limit):
        case 0:
            goto done;
    endswitch;

    done:
    return isset($config['a'], $x) && !empty($list) ? $calls : null;
}

$box = new class (3) extends \ArrayObject implements \Stringable {
    public function __construct(private int $n)
    {
        parent::__construct([]);
    }

    public function __toString(): string
    {
        return (string) $this->n;
    }
};

$values = [1, 'two' => 2, ...[3, 4], &$ref, [5, [6]]];
[$first, , $third] = [1, 2, 3];
list('a' => $aa, 'b' => list($bb)) = ['a' => 1, 'b' => [2]];
$math = (1 + 2 * 3 - 4 / 2 % 3) ** 2 ** 1;
$bits = (~1 & 2 | 4 ^ 8) << 1 >> 2;
$logic = $a && $b || !$c and $d or $e xor $f;
$compare = [1 < 2, 1 <= 2, 1 > 2, 1 >= 2, 1 == 2, 1 != 2, 1 === 2, 1 !== 2, 1 <=> 2, 1 <> 2];
$assign = $n += 1;
$n -= 1; $n *= 2; $n /= 2; $n %= 3; $n **= 2; $n .= 'x'; $n &= 1; $n |= 2; $n ^= 3; $n <<= 1; $n >>= 1; $n ??= 0;
$casts = [(int) '1', (float) '1.5', (string) 1, (bool) 1, (array) $box, (object) [], (integer) 1, (double) 1, (boolean) 0];
$mixed = $box instanceof \Stringable ? clone $box : ($fallback ?? null);
$short = $value ?: 'default';
$call = strlen(...);
$named = str_pad(string: 'x', length: 5, pad_type: STR_PAD_LEFT);
$chain = $box?->n?->value ?? Box::KIND . Suit::Hearts->value . Box::$last::class;
$dynamic = $box->{'n'} . $box::class . $obj->$prop . $class::$static . $class::{'CONST'};
$closure = static function (int $x, &$y = 1) use ($values, &$ref): ?int {
    return $x + $y;
};
$arrow = fn (int $x): int => $x * 2;
$byRef = fn &(array &$a) => $a;
$silenced = @file_get_contents('missing');
$exec = `ls -la {$dir}`;
$text = "Total: {$box->n} items, first {$values[0]}, key $values[two] and ${name} \$escaped";
$here = <<<EOT
    Name: {$box}
      Indented $first
    EOT;
$now = <<<'EOT'
    raw $text
    EOT;
$thrown = $maybe ?? throw new \LogicException('missing');
$printed = print 'p';
$evaluated = eval('return 1;');
include 'a.php';
include_once 'b.php';
require 'c.php';
require_once __DIR__ . '/d.php';
$magic = [__LINE__, __FILE__, __DIR__, __FUNCTION__, __CLASS__, __TRAIT__, __METHOD__, __NAMESPACE__];
$incdec = [$i++, $i--, ++$i, --$i, -$i, +$i];
echo $box, PHP_EOL;
?>
<p>inline <?= $text ?> html</p>
<?php
exit(0);
