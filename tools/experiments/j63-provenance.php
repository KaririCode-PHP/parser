<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\Semantic\NameBinder;
use KaririCode\Parser\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;

final class KcAllocationProbe
{
    public static array $constructors = [];
    public static array $clones = [];
    public static array $sites = [];
    public static array $retainedSites = [];
    public static ?WeakMap $origins = null;

    public static function reset(bool $instrumented): void
    {
        self::$constructors = self::$clones = self::$sites = self::$retainedSites = [];
        self::$origins = $instrumented ? new WeakMap() : null;
    }

    public static function created(object $object, string $class): void
    {
        self::$constructors[$class] = (self::$constructors[$class] ?? 0) + 1;
        self::record($object, $class, 'constructor');
    }

    public static function copied(object $object): void
    {
        $class = $object::class;
        self::$clones[$class] = (self::$clones[$class] ?? 0) + 1;
        self::record($object, $class, 'clone');
    }

    private static function record(object $object, string $class, string $kind): void
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 4);
        $frame = $trace[2] ?? [];
        $caller = $trace[3] ?? [];
        $file = $frame['file'] ?? 'unknown';
        $root = dirname(__DIR__, 2) . '/';
        $file = str_starts_with($file, $root) ? substr($file, strlen($root)) : basename($file);
        $site = $kind . '|' . $class . '|' . $file . ':' . ($frame['line'] ?? 0)
            . '|' . ($caller['class'] ?? '') . ($caller['type'] ?? '') . ($caller['function'] ?? '');
        if (self::$origins === null || isset(self::$origins[$object])) {
            throw new RuntimeException('Duplicate or uninitialized provenance entry: ' . $class);
        }
        self::$origins[$object] = $site;
        self::$sites[$site] = (self::$sites[$site] ?? 0) + 1;
    }

    public static function retain(object $object): void
    {
        if (self::$origins === null) {
            return;
        }
        if (!isset(self::$origins[$object])) {
            throw new RuntimeException('Untracked reachable object: ' . $object::class);
        }
        $site = self::$origins[$object];
        self::$retainedSites[$site] = (self::$retainedSites[$site] ?? 0) + 1;
    }
}

function retainedAllocations(array $roots): array
{
    $seen = [];
    $counts = [];
    while ($roots !== []) {
        $value = array_pop($roots);
        if (is_array($value)) {
            foreach ($value as $item) {
                if (is_array($item) || is_object($item)) {
                    $roots[] = $item;
                }
            }
        } elseif (is_object($value) && !$value instanceof UnitEnum) {
            $id = spl_object_id($value);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $class = $value::class;
            if ($value instanceof Node || in_array($class, [
                KaririCode\Parser\ValueObject\Position::class,
                KaririCode\Parser\ValueObject\Span::class,
                KaririCode\Parser\ValueObject\Token::class,
            ], true)) {
                $counts[$class] = ($counts[$class] ?? 0) + 1;
                KcAllocationProbe::retain($value);
            }
            $roots[] = get_mangled_object_vars($value);
        }
    }

    return $counts;
}

$root = $argv[1] ?? '';
$mode = $argv[2] ?? '';
$instrumented = ($argv[3] ?? '') === 'instrumented';
if (!in_array($mode, ['syntax', 'semantic'], true)) {
    throw new InvalidArgumentException('Invalid mode');
}
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker());
$config = new ParseConfig(bind: $mode === 'semantic', typeCheck: $mode === 'semantic', targetVersion: PhpVersion::Php84);
$totals = [];
$siteTotals = [];
$hash = hash_init('sha256');
$files = $bytes = $accepted = 0;
foreach (corpus($root) as $path) {
    $source = file_get_contents($path);
    if ($source === false) {
        throw new RuntimeException('Unreadable source');
    }
    KcAllocationProbe::reset($instrumented);
    $result = $parser->parse($source, $config);
    $retained = retainedAllocations([$result->ast, $result->diagnostics->all()]);
    hash_update($hash, serialize([$path, hash('sha256', $source), $result->ast, $result->diagnostics->all(), $result->diagnostics->isTruncated()]));
    $classes = array_unique([...array_keys($retained), ...array_keys(KcAllocationProbe::$constructors), ...array_keys(KcAllocationProbe::$clones)]);
    foreach ($classes as $class) {
        $constructed = KcAllocationProbe::$constructors[$class] ?? 0;
        $copied = KcAllocationProbe::$clones[$class] ?? 0;
        $reachable = $retained[$class] ?? 0;
        if ($instrumented && $reachable > $constructed + $copied) {
            throw new RuntimeException('Unaccounted reachable objects: ' . $class);
        }
        $totals[$class] ??= ['constructors' => 0, 'clones' => 0, 'reachable' => 0];
        $totals[$class]['constructors'] += $constructed;
        $totals[$class]['clones'] += $copied;
        $totals[$class]['reachable'] += $reachable;
    }
    foreach (KcAllocationProbe::$sites as $site => $created) {
        $reachable = KcAllocationProbe::$retainedSites[$site] ?? 0;
        if ($reachable > $created) {
            throw new RuntimeException('Provenance count mismatch');
        }
        $siteTotals[$site] ??= ['created' => 0, 'reachable' => 0, 'not_returned' => 0];
        $siteTotals[$site]['created'] += $created;
        $siteTotals[$site]['reachable'] += $reachable;
        $siteTotals[$site]['not_returned'] += $created - $reachable;
    }
    ++$files;
    $bytes += strlen($source);
    $accepted += (int) ($result->ast !== null && !$result->hasErrors());
    unset($result);
}
if ($files === 0) {
    throw new RuntimeException('Empty corpus');
}
ksort($totals);
$groups = [];
foreach ($totals as $class => $row) {
    $name = str_contains($class, '\\AST\\') ? 'AST' : substr($class, strrpos($class, '\\') + 1);
    $groups[$name] ??= ['constructors' => 0, 'clones' => 0, 'reachable' => 0];
    foreach ($row as $key => $value) {
        $groups[$name][$key] += $value;
    }
}
echo json_encode(['files' => $files, 'bytes' => $bytes, 'accepted' => $accepted, 'digest' => hash_final($hash), 'groups' => $groups, 'classes' => $totals, 'sites' => $siteTotals], JSON_THROW_ON_ERROR), PHP_EOL;
