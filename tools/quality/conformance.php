<?php

declare(strict_types=1);

// Conformance corpus (P0-PHP85, P0-AST, P0-PHP86): php-src's .phpt sources
// and the sources of real packages, compiled by the Zend engine that runs
// this script (php -n -l) and parsed for the same version by the parser and
// by nikic/php-parser. Verdicts, the first error of each and the compile-time
// deprecations are compared per case; the report aggregates them.
//
// The parser runs alone, with the checks it makes while parsing; with
// --semantic, NameBinder and PhpTypeChecker run after it, as in the README.
//
// Usage:
//   php tools/quality/conformance.php run --out results.json [--semantic] [--phpt DIR]... [--tree NAME=DIR]... [--limit N]
//   php tools/quality/conformance.php report results.json... > report.md
//   php tools/quality/conformance.php extract --dir DIR [--phpt DIR]... [--tree NAME=DIR]...
//   php tools/quality/conformance.php self-test

require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;

const PHPT_DIRS = ['Zend', 'tests', 'ext', 'sapi'];
// INI settings that change how a source is lexed: a test that sets one is
// out of the comparison, as `php -n` and the parser assume the defaults.
const LEXING_INI = ['short_open_tag', 'zend.multibyte', 'zend.script_encoding', 'zend.detect_unicode'];
const MAX_BYTES = 1_048_576;
const LINT_BATCH = 250;

/** @return array<string, string> the sections of a .phpt file, by name */
function phptSections(string $text): array
{
    $sections = [];
    $current  = null;

    foreach (preg_split('/(?<=\n)/', $text) ?: [] as $line) {
        if (preg_match('/\A--([A-Z_0-9]+)--[ \t]*\r?\n?\z/', $line, $m) === 1) {
            $current            = $m[1];
            $sections[$current] = '';

            continue;
        }

        if ($current !== null) {
            $sections[$current] .= $line;
        }
    }

    return $sections;
}

/** @return array{?string, ?string} the source a .phpt file compiles, or why it is skipped */
function phptSource(string $text): array
{
    $sections = phptSections($text);

    foreach (explode("\n", $sections['INI'] ?? '') as $line) {
        $key = strtolower(trim(explode('=', $line, 2)[0]));

        if (in_array($key, LEXING_INI, true)) {
            return [null, 'INI sets ' . $key];
        }
    }

    return match (true) {
        isset($sections['FILE'])          => [$sections['FILE'], null],
        isset($sections['FILEEOF'])       => [(string) preg_replace('/[\r\n]+\z/', '', $sections['FILEEOF']), null],
        isset($sections['FILE_EXTERNAL']) => [null, 'external FILE'],
        default                           => [null, 'no FILE section'],
    };
}

/**
 * The cases under the roots: php-src test trees and package trees, in a
 * stable order; a source already seen under another id counts once.
 *
 * @param list<string> $phptRoots
 * @param array<string, string> $trees name => directory
 *
 * @return array{cases: list<array{id: string, origin: string, source: string}>, skipped: array<string, int>, duplicates: int}
 */
function collect(array $phptRoots, array $trees, ?int $limit): array
{
    $cases = $skipped = $seen = [];
    $duplicates = 0;
    $add = static function (string $id, string $origin, ?string $source, ?string $reason) use (&$cases, &$skipped, &$seen, &$duplicates): void {
        if ($source === null || $reason !== null) {
            $skipped[$origin . ': ' . $reason] = ($skipped[$origin . ': ' . $reason] ?? 0) + 1;

            return;
        }

        $hash = sha1($source);

        if (isset($seen[$hash])) {
            ++$duplicates;

            return;
        }

        $seen[$hash] = true;
        $cases[]     = ['id' => $id, 'origin' => $origin, 'source' => $source];
    };

    foreach ($phptRoots as $root) {
        $root = rtrim($root, '/');

        foreach (files($root, PHPT_DIRS, 'phpt') as $path) {
            [$source, $reason] = phptSource((string) file_get_contents($path));
            $add(basename($root) . substr($path, strlen($root)), 'php-src', $source, $reason);
        }
    }

    foreach ($trees as $name => $root) {
        $root = rtrim($root, '/');

        foreach (files($root, null, 'php') as $path) {
            $size = (int) filesize($path);
            $add($name . substr($path, strlen($root)), 'packages', $size > MAX_BYTES ? null : (string) file_get_contents($path), $size > MAX_BYTES ? 'larger than 1 MiB' : null);
        }
    }

    return ['cases' => $limit === null ? $cases : array_slice($cases, 0, $limit), 'skipped' => $skipped, 'duplicates' => $duplicates];
}

/**
 * @param list<string>|null $only top-level directories to descend into
 *
 * @return list<string>
 */
function files(string $root, ?array $only, string $extension): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        static fn(SplFileInfo $f): bool => $f->getFilename() !== '.git',
    ));

    foreach ($iterator as $file) {
        /** @var SplFileInfo $file */
        $relative = substr($file->getPathname(), strlen($root) + 1);

        if ($file->getExtension() === $extension && ($only === null || in_array(explode('/', $relative, 2)[0], $only, true))) {
            $files[] = $file->getPathname();
        }
    }

    sort($files);

    return $files;
}

/** A Zend message without its file prefix of a parameter and anonymous class names, as ADR-016 compares them. */
function normalizeDeprecation(string $message): string
{
    return (string) preg_replace(['/\A(?:\S+::)?\S*\(\): /', '/class@anonymous\S*?\$\w+/'], ['', 'class@anonymous'], $message);
}

/**
 * Zend's verdict on each file, from one `php -l` process per batch; a file
 * a batch leaves without a verdict (the process died) is linted alone.
 *
 * @param list<string> $paths
 *
 * @return array<string, array{ok: bool, message: ?string, deprecations: list<string>}>
 */
function lint(array $paths): array
{
    $verdicts = [];

    foreach (array_chunk($paths, LINT_BATCH) as $batch) {
        $verdicts += lintBatch($batch);

        foreach (array_diff($batch, array_keys($verdicts)) as $path) {
            $verdicts += lintBatch([$path]) ?: [$path => ['ok' => false, 'message' => 'no verdict: the linter died', 'deprecations' => []]];
        }
    }

    return $verdicts;
}

/**
 * @param list<string> $paths
 *
 * @return array<string, array{ok: bool, message: ?string, deprecations: list<string>}>
 */
function lintBatch(array $paths): array
{
    $command = escapeshellarg(PHP_BINARY) . ' -n -d error_reporting=-1 -d display_errors=1 -d memory_limit=1G -l '
        . implode(' ', array_map(escapeshellarg(...), $paths)) . ' 2>&1';
    $output  = [];
    exec($command, $output);
    $messages = $deprecations = $verdicts = [];

    foreach ($output as $line) {
        if (preg_match('/\A(?:PHP )?(Parse error|Fatal error|Deprecated|Warning): (.*) in (\S+) on line \d+\z/', $line, $m) === 1) {
            if ($m[1] === 'Deprecated') {
                $deprecations[$m[3]][] = normalizeDeprecation($m[2]);
            } elseif ($m[1] !== 'Warning') {
                $messages[$m[3]] ??= $m[1] . ': ' . $m[2];
            }
        } elseif (preg_match('/\ANo syntax errors detected in (\S+)\z/', $line, $m) === 1) {
            $verdicts[$m[1]] = ['ok' => true, 'message' => null, 'deprecations' => sorted($deprecations[$m[1]] ?? [])];
        } elseif (preg_match('/\AErrors parsing (\S+)\z/', $line, $m) === 1) {
            $verdicts[$m[1]] = ['ok' => false, 'message' => $messages[$m[1]] ?? 'error', 'deprecations' => sorted($deprecations[$m[1]] ?? [])];
        }
    }

    return $verdicts;
}

/**
 * @param list<string> $list
 *
 * @return list<string>
 */
function sorted(array $list): array
{
    sort($list);

    return $list;
}

function target(): PhpVersion
{
    return match (PHP_MAJOR_VERSION * 100 + PHP_MINOR_VERSION) {
        804     => PhpVersion::Php84,
        805     => PhpVersion::Php85,
        806     => PhpVersion::Php86,
        default => throw new RuntimeException('No parser target for PHP ' . PHP_VERSION),
    };
}

/** @return array{ok: bool, pass: ?string, code: ?int, message: ?string, line: ?int, deprecations: list<string>, ms: float} */
function ours(PhpParser $parser, string $source, PhpVersion $target): array
{
    $start = hrtime(true);

    try {
        $result = $parser->parse($source, new ParseConfig(limits: new ResourceLimits(maxDurationMs: 20_000), targetVersion: $target));
        $errors = $result->diagnostics->errors();
        $first  = $errors[0] ?? null;
        $deps   = [];

        foreach ($result->diagnostics->all() as $diagnostic) {
            if ($diagnostic->code === DiagnosticCode::DEPRECATED_SYNTAX) {
                $deps[] = $diagnostic->message;
            }
        }

        return ['ok' => $errors === [], 'pass' => $first?->pass->name, 'code' => $first?->code, 'message' => $first?->message,
            'line' => $first?->span->start->line, 'deprecations' => sorted($deps), 'ms' => (hrtime(true) - $start) / 1e6];
    } catch (Throwable $e) {
        return ['ok' => false, 'pass' => 'crash', 'code' => null, 'message' => $e::class . ': ' . $e->getMessage(), 'line' => null,
            'deprecations' => [], 'ms' => (hrtime(true) - $start) / 1e6];
    }
}

/** @return array{ok: bool, message: ?string} */
function nikicVerdict(\PhpParser\Parser $parser, string $source): array
{
    try {
        $parser->parse($source);

        return ['ok' => true, 'message' => null];
    } catch (\PhpParser\Error $e) {
        return ['ok' => false, 'message' => $e->getMessage()];
    } catch (Throwable $e) {
        return ['ok' => false, 'message' => 'crash: ' . $e::class . ': ' . $e->getMessage()];
    }
}

/**
 * @param array<string, list<string>|string|null> $options
 *
 * @return array{cases: list<array{id: string, origin: string, source: string}>, skipped: array<string, int>, duplicates: int}
 */
function collectFrom(array $options): array
{
    $trees = [];

    foreach ((array) ($options['tree'] ?? []) as $tree) {
        [$name, $dir] = explode('=', (string) $tree, 2) + [1 => ''];
        $trees[$name] = $dir;
    }

    return collect(array_map('strval', (array) ($options['phpt'] ?? [])), $trees, isset($options['limit']) ? (int) $options['limit'] : null);
}

/**
 * Writes each case's source to DIR/<n>.php and their ids to DIR/index.json,
 * for tools that read a directory of sources.
 *
 * @param array<string, list<string>|string|null> $options
 */
function extractSources(array $options): void
{
    $dir = (string) $options['dir'];

    if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
        throw new RuntimeException('Unable to create ' . $dir);
    }

    $index = [];

    foreach (collectFrom($options)['cases'] as $i => $case) {
        file_put_contents("$dir/$i.php", $case['source']);
        $index[$i] = $case['id'];
    }

    file_put_contents("$dir/index.json", json_encode($index, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n");
    fwrite(STDERR, count($index) . " sources written to $dir\n");
}

/** @param array<string, list<string>|string|null> $options */
function run(array $options): void
{
    $collected = collectFrom($options);
    $target    = target();
    $dir       = sys_get_temp_dir() . '/kariricode-conformance-' . bin2hex(random_bytes(6));

    if (!mkdir($dir)) {
        throw new RuntimeException('Unable to create ' . $dir);
    }

    $paths = [];

    foreach ($collected['cases'] as $i => $case) {
        $paths[$i] = $dir . '/' . $i . '.php';
        file_put_contents($paths[$i], $case['source']);
    }

    $zend     = lint(array_values($paths));
    $semantic = isset($options['semantic']);
    $parser   = $semantic ? new PhpParser(new NameBinder(), new PhpTypeChecker()) : new PhpParser();
    $newest = \PhpParser\PhpVersion::getNewestSupported();
    $wanted = \PhpParser\PhpVersion::fromComponents(PHP_MAJOR_VERSION, PHP_MINOR_VERSION);
    $nikic  = (new \PhpParser\ParserFactory())->createForVersion($wanted->older($newest) ? $wanted : $newest);
    $rows   = [];

    foreach ($collected['cases'] as $i => $case) {
        $rows[] = ['id' => $case['id'], 'origin' => $case['origin'], 'zend' => $zend[$paths[$i]] ?? ['ok' => false, 'message' => 'no verdict', 'deprecations' => []],
            'ours' => ours($parser, $case['source'], $target), 'nikic' => nikicVerdict($nikic, $case['source'])];
        unlink($paths[$i]);
    }

    rmdir($dir);
    $result = ['php' => PHP_VERSION, 'target' => $target->name, 'nikic' => \Composer\InstalledVersions::getPrettyVersion('nikic/php-parser'),
        'semantic' => $semantic, 'revision' => revision(), 'skipped' => $collected['skipped'],
        'duplicates' => $collected['duplicates'], 'cases' => $rows];
    file_put_contents((string) $options['out'], json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    fwrite(STDERR, sprintf("%s: %d cases, written to %s\n", $target->name, count($rows), (string) $options['out']));
}

/** The parser's commit, marked when its sources or lock file differ from it. */
function revision(): string
{
    $head     = trim((string) shell_exec('git rev-parse HEAD 2>/dev/null'));
    $modified = trim((string) shell_exec('git status --porcelain --untracked-files=no -- src composer.lock 2>/dev/null')) !== '';

    return $head . ($modified ? '+modified' : '');
}

/** The class of a mismatch, for grouping: the message without names, numbers and quoted text. */
function shape(?string $message): string
{
    return (string) preg_replace(['/"[^"]*"/', "/'[^']*'/", '/\$\w+/', '/\b\d+\b/', '/\b[A-Z][\w\\\\]*::\w+\b/'], ['"…"', "'…'", '$…', 'N', 'X::y'], (string) $message);
}

/** @param list<string> $files */
function report(array $files): string
{
    $out = ["# Conformance report", ''];
    $runs = array_map(static fn(string $f): array => json_decode((string) file_get_contents($f), true, 512, JSON_THROW_ON_ERROR), $files);
    usort($runs, static fn(array $a, array $b): int => strcmp($a['target'], $b['target']));
    $first = $runs[0];
    $out[] = sprintf('Parser revision `%s`, %s; nikic/php-parser %s. Each target is compiled by the Zend version of the same minor (`php -n -l`).', preg_replace('/\A([0-9a-f]{7})[0-9a-f]*/', '$1', $first['revision']), ($first['semantic'] ?? false) ? 'with NameBinder and PhpTypeChecker' : 'the parser alone', $first['nikic']);
    $out[] = '';
    $out[] = '| Target | Zend | Origin | Cases | Zend rejects | Agree | Parser rejects valid code | Parser accepts invalid code | Parser crashes | nikic rejects valid code | nikic accepts invalid code | Deprecations: same / missing / extra |';
    $out[] = '|---|---|---|---:|---:|---:|---:|---:|---:|---:|---:|---|';
    $groups = [];

    foreach ($runs as $run) {
        foreach (['php-src', 'packages'] as $origin) {
            $rows = array_values(array_filter($run['cases'], static fn(array $r): bool => $r['origin'] === $origin));

            if ($rows === []) {
                continue;
            }

            $c = ['rejects' => 0, 'agree' => 0, 'over' => 0, 'under' => 0, 'crash' => 0, 'nover' => 0, 'nunder' => 0, 'dsame' => 0, 'dmissing' => 0, 'dextra' => 0];

            foreach ($rows as $r) {
                $zendOk = $r['zend']['ok'];
                $c['rejects'] += $zendOk ? 0 : 1;
                $c['crash']   += $r['ours']['pass'] === 'crash' ? 1 : 0;

                if ($r['ours']['ok'] === $zendOk) {
                    ++$c['agree'];
                } elseif ($zendOk) {
                    ++$c['over'];
                    $groups[$run['target']][$origin]['over'][($r['ours']['pass'] ?? '?') . ' — ' . shape($r['ours']['message'])][] = $r['id'];
                } else {
                    ++$c['under'];
                    $groups[$run['target']][$origin]['under'][shape($r['zend']['message'])][] = $r['id'];
                }

                $c['nover']  += $zendOk && !$r['nikic']['ok'] ? 1 : 0;
                $c['nunder'] += !$zendOk && $r['nikic']['ok'] ? 1 : 0;

                if ($zendOk && $r['ours']['ok'] && ($r['zend']['deprecations'] !== [] || $r['ours']['deprecations'] !== [])) {
                    $same = array_intersect($r['zend']['deprecations'], $r['ours']['deprecations']);
                    $c['dsame']    += count($same);
                    $c['dmissing'] += count($r['zend']['deprecations']) - count($same);
                    $c['dextra']   += count($r['ours']['deprecations']) - count(array_intersect($r['ours']['deprecations'], $r['zend']['deprecations']));
                }
            }

            $out[] = sprintf(
                '| %s | %s | %s | %s | %s | %s (%.2f %%) | %s | %s | %s | %s | %s | %s / %s / %s |',
                $run['target'],
                $run['php'],
                $origin,
                n(count($rows)),
                n($c['rejects']),
                n($c['agree']),
                100 * $c['agree'] / count($rows),
                n($c['over']),
                n($c['under']),
                n($c['crash']),
                n($c['nover']),
                n($c['nunder']),
                n($c['dsame']),
                n($c['dmissing']),
                n($c['dextra']),
            );
        }
    }

    $out[] = '';
    $out[] = 'Skipped before comparison (per run): ' . implode('; ', array_map(static fn(string $k, int $v): string => $k . ' ' . n($v), array_keys($first['skipped']), $first['skipped'])) . '; duplicate sources ' . n($first['duplicates']) . '.';

    foreach ($groups as $target => $origins) {
        foreach ($origins as $origin => $kinds) {
            foreach (['over' => 'The parser rejects what Zend compiles', 'under' => 'The parser accepts what Zend rejects'] as $kind => $title) {
                if (!isset($kinds[$kind])) {
                    continue;
                }

                $out[] = '';
                $out[] = sprintf('### %s — %s, %s', $title, $target, $origin);
                $out[] = '';
                $out[] = '| Cases | ' . ($kind === 'over' ? 'First parser error (pass — message shape)' : 'Zend message shape') . ' | Examples |';
                $out[] = '|---:|---|---|';
                uasort($kinds[$kind], static fn(array $a, array $b): int => count($b) <=> count($a));

                foreach (array_slice($kinds[$kind], 0, 25, true) as $shape => $ids) {
                    $out[] = sprintf('| %d | %s | %s |', count($ids), str_replace('|', '\|', mb_strimwidth($shape, 0, 160, '…')), implode(', ', array_map(static fn(string $id): string => '`' . $id . '`', array_slice($ids, 0, 2))));
                }

                if (count($kinds[$kind]) > 25) {
                    $out[] = sprintf('| … | %d more shapes | |', count($kinds[$kind]) - 25);
                }
            }
        }
    }

    return implode("\n", $out) . "\n";
}

function n(int $value): string
{
    return number_format($value);
}

function ensure(bool $condition, string $what): void
{
    if (!$condition) {
        throw new RuntimeException('self-test failed: ' . $what);
    }
}

function selfTest(): void
{
    $phpt = "--TEST--\nx\n--INI--\nerror_reporting=E_ALL\n--FILE--\n<?php\necho 1;\n--EXPECT--\n1\n";
    ensure(phptSource($phpt) === ["<?php\necho 1;\n", null], 'case 1');
    ensure(phptSource("--TEST--\nx\n--FILEEOF--\n<?php echo 2;\n\n") === ['<?php echo 2;', null], 'case 2');
    ensure(phptSource("--TEST--\nx\n--INI--\nshort_open_tag=0\n--FILE--\n<? echo 1;\n") === [null, 'INI sets short_open_tag'], 'case 3');
    ensure(phptSource("--TEST--\nx\n--FILE_EXTERNAL--\nfiles/a.inc\n") === [null, 'external FILE'], 'case 4');
    ensure(phptSource("--TEST--\nx\n--REDIRECTTEST--\nreturn [];\n") === [null, 'no FILE section'], 'case 5');
    ensure(normalizeDeprecation('f(): Implicitly marking parameter $x as nullable is deprecated') === 'Implicitly marking parameter $x as nullable is deprecated', 'case 6');
    ensure(shape('Cannot redeclare function f() (previously declared in /tmp/1.php:3)') === 'Cannot redeclare function f() (previously declared in /tmp/N.php:N)', 'case 7');
    $dir = sys_get_temp_dir() . '/kariricode-conformance-self-test-' . bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents("$dir/1.php", "<?php echo 1;\n");
    file_put_contents("$dir/2.php", "<?php echo 1\n");
    file_put_contents("$dir/3.php", "<?php function f(int \$x = null) {}\n");
    $v = lint(["$dir/1.php", "$dir/2.php", "$dir/3.php"]);
    ensure($v["$dir/1.php"]['ok'] && !$v["$dir/2.php"]['ok'] && $v["$dir/3.php"]['ok'], 'case 8');
    ensure(str_starts_with((string) $v["$dir/2.php"]['message'], 'Parse error: '), 'case 9');
    ensure($v["$dir/3.php"]['deprecations'] === ['Implicitly marking parameter $x as nullable is deprecated, the explicit nullable type must be used instead'], 'case 10');
    array_map(unlink(...), glob("$dir/*.php") ?: []);
    rmdir($dir);
    echo "self-test passed\n";
}

/** @return array{string, array<string, list<string>|string>} */
function arguments(array $argv): array
{
    $command = $argv[1] ?? '';
    $options = [];
    $positional = [];

    for ($i = 2; $i < count($argv); ++$i) {
        if ($argv[$i] === '--semantic') {
            $options['semantic'] = '1';
        } elseif (str_starts_with($argv[$i], '--')) {
            $key = substr($argv[$i], 2);
            $value = $argv[++$i] ?? '';
            in_array($key, ['phpt', 'tree'], true) ? $options[$key][] = $value : $options[$key] = $value;
        } else {
            $positional[] = $argv[$i];
        }
    }

    $options['files'] = $positional;

    return [$command, $options];
}

[$command, $options] = arguments($argv);

match ($command) {
    'run'       => isset($options['out']) ? run($options) : throw new InvalidArgumentException('run needs --out'),
    'report'    => print(report($options['files'])),
    'extract'   => isset($options['dir']) ? extractSources($options) : throw new InvalidArgumentException('extract needs --dir'),
    'self-test' => selfTest(),
    default     => throw new InvalidArgumentException('usage: conformance.php run|report|self-test'),
};
