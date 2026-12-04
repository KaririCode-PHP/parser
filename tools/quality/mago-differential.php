<?php

declare(strict_types=1);

// Differential against Mago (carthage-software/mago), the PHP toolchain in
// Rust. Mago ships as a native binary, which neither CI nor the assistant
// executes: the maintainer installs it and runs this harness
// (docs/quality/mago.md). Each source of the conformance corpus goes
// through Mago, and Mago's verdict is set against Zend's and the parser's
// from a results file of tools/quality/conformance.php.
//
// Usage:
//   php tools/quality/mago-differential.php run --mago <command> --sources <dir> --results <results.json> --out <mago.json>
//       [--args "lint --semantics"] [--jobs 4] [--timeout 10]
//   php tools/quality/mago-differential.php report <mago.json>... > report.md
//   php tools/quality/mago-differential.php self-test
//
// <dir> is written by `conformance.php extract` with the same --phpt and
// --tree options as the run that wrote <results.json>. Mago rejects a
// source when it exits with a status other than 0; a source it takes
// longer than --timeout seconds on is a timeout, one it dies on a crash.

const DEFAULT_ARGS = 'lint --semantics';
const OUTPUT_BYTES = 4096;

/**
 * @param array<string, string|list<string>> $options
 */
function run(array $options): void
{
    foreach (['mago', 'sources', 'results', 'out'] as $required) {
        if (!isset($options[$required]) || !is_string($options[$required]) || $options[$required] === '') {
            throw new InvalidArgumentException("run needs --$required");
        }
    }

    $mago    = $options['mago'];
    $args    = is_string($options['args'] ?? null) ? $options['args'] : DEFAULT_ARGS;
    $jobs    = max(1, (int) ($options['jobs'] ?? 4));
    $timeout = max(1, (int) ($options['timeout'] ?? 10));
    $dir     = rtrim($options['sources'], '/');
    /** @var array<string, string> $index */
    $index   = json_decode((string) file_get_contents("$dir/index.json"), true, 512, JSON_THROW_ON_ERROR);
    /** @var array{target: string, revision: string, semantic?: bool, cases: list<array<string, mixed>>} $results */
    $results = json_decode((string) file_get_contents($options['results']), true, 512, JSON_THROW_ON_ERROR);
    $cases   = [];

    foreach ($results['cases'] as $case) {
        $cases[(string) $case['id']] = $case;
    }

    $commands = [];

    foreach ($index as $file => $id) {
        if (isset($cases[$id])) {
            $commands[$id] = $mago . ' ' . $args . ' ' . escapeshellarg("$dir/$file.php");
        }
    }

    $start    = hrtime(true);
    $verdicts = pool(commands: $commands, jobs: $jobs, timeout: $timeout);
    $rows     = [];

    foreach ($verdicts as $id => $verdict) {
        $case   = $cases[$id];
        $rows[] = ['id' => $id, 'origin' => $case['origin'], 'zend' => $case['zend']['ok'], 'ours' => $case['ours']['ok'], 'zendMessage' => $case['zend']['message'], 'mago' => $verdict];
    }

    $out = [
        'tool'     => 'mago',
        'version'  => trim((string) shell_exec($mago . ' --version 2>&1')),
        'args'     => $args,
        'target'   => $results['target'],
        'revision' => $results['revision'],
        'semantic' => $results['semantic'] ?? false,
        'seconds'  => round((hrtime(true) - $start) / 1e9, 3),
        'cases'    => $rows,
    ];

    file_put_contents($options['out'], json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    fwrite(STDERR, count($rows) . " sources through Mago in {$out['seconds']} s\n");
}

/**
 * Runs the commands, at most $jobs at a time, each for at most $timeout
 * seconds.
 *
 * @param array<string, string> $commands id => shell command
 *
 * @return array<string, array{status: string, exit: ?int, ms: float, message: string}>
 */
function pool(array $commands, int $jobs, int $timeout): array
{
    $pending  = $commands;
    $running  = [];
    $verdicts = [];

    while ($pending !== [] || $running !== []) {
        while ($pending !== [] && count($running) < $jobs) {
            $id      = (string) array_key_first($pending);
            $command = $pending[$id];
            unset($pending[$id]);
            $pipes   = [];
            // exec: a timeout kills the command, not only the shell that started it.
            $process = proc_open('exec ' . $command . ' 2>&1', [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w']], $pipes);

            if ($process === false) {
                $verdicts[$id] = ['status' => 'crash', 'exit' => null, 'ms' => 0.0, 'message' => 'proc_open failed'];

                continue;
            }

            stream_set_blocking($pipes[1], false);
            $running[$id] = ['process' => $process, 'pipe' => $pipes[1], 'start' => hrtime(true), 'output' => ''];
        }

        foreach ($running as $id => $job) {
            $chunk = stream_get_contents($job['pipe']);
            $running[$id]['output'] .= is_string($chunk) ? $chunk : '';
            $status  = proc_get_status($job['process']);
            $elapsed = (hrtime(true) - $job['start']) / 1e6;

            if ($status['running'] && $elapsed < $timeout * 1000) {
                continue;
            }

            if ($status['running']) {
                proc_terminate($job['process'], 9);
                $verdicts[$id] = ['status' => 'timeout', 'exit' => null, 'ms' => round($elapsed, 3), 'message' => ''];
            } else {
                $rest   = stream_get_contents($job['pipe']);
                $output = $running[$id]['output'] . (is_string($rest) ? $rest : '');
                $verdicts[$id] = [
                    'status'  => $status['signaled'] ? 'crash' : ($status['exitcode'] === 0 ? 'ok' : 'rejected'),
                    'exit'    => $status['signaled'] ? null : $status['exitcode'],
                    'ms'      => round($elapsed, 3),
                    'message' => firstLine($output),
                ];
            }

            fclose($job['pipe']);
            proc_close($job['process']);
            unset($running[$id]);
        }

        if ($running !== []) {
            usleep(1000);
        }
    }

    return $verdicts;
}

/** The line of Mago's output that names the problem: the first that says error, else the first. */
function firstLine(string $output): string
{
    $lines = array_values(array_filter(array_map(
        static fn(string $line): string => trim((string) preg_replace('/\e\[[0-9;]*m/', '', $line)),
        explode("\n", substr($output, 0, OUTPUT_BYTES)),
    ), static fn(string $line): bool => $line !== ''));

    foreach ($lines as $line) {
        if (stripos($line, 'error') !== false) {
            return $line;
        }
    }

    return $lines[0] ?? '';
}

/** The class of a message, for grouping: without paths, names, numbers and quoted text. */
function shape(?string $message): string
{
    return (string) preg_replace(
        ['/\S+\.php(:\d+)*/', '/"[^"]*"/', "/`[^`]*`/", "/'[^']*'/", '/\$\w+/', '/\b\d+\b/', '/\s+in \S+ on line \S+$/'],
        ['FILE', '"…"', '`…`', "'…'", '$…', 'N', ''],
        (string) preg_replace('/^(PHP )?(Fatal|Parse) error:\s+/', '', (string) $message),
    );
}

/** @param list<string> $files */
function report(array $files): string
{
    if ($files === []) {
        throw new InvalidArgumentException('report needs at least one file');
    }

    $runs = array_map(static fn(string $f): array => json_decode((string) file_get_contents($f), true, 512, JSON_THROW_ON_ERROR), $files);
    usort($runs, static fn(array $a, array $b): int => strcmp((string) $a['target'], (string) $b['target']));
    $out  = [
        '# Mago differential',
        '',
        sprintf('Mago `%s` (`mago %s`); parser revision `%s`, %s. Zend\'s verdict is that of the conformance run of each target (`php -n -l`).', $runs[0]['version'], $runs[0]['args'], substr((string) $runs[0]['revision'], 0, 7), ($runs[0]['semantic'] ?? false) ? 'with NameBinder and PhpTypeChecker' : 'the parser alone'),
        '',
        '| Target | Origin | Cases | Zend rejects | Mago agrees | Mago rejects valid | Mago accepts invalid | Mago timeouts / crashes | Parser agrees | Parser rejects valid | Parser accepts invalid | Mago time (s), median per source (ms) |',
        '|---|---|---:|---:|---:|---:|---:|---|---:|---:|---:|---|',
    ];
    $groups = [];

    foreach ($runs as $run) {
        foreach (['php-src', 'packages'] as $origin) {
            $rows = array_values(array_filter($run['cases'], static fn(array $r): bool => $r['origin'] === $origin));

            if ($rows === []) {
                continue;
            }

            $count  = static fn(callable $f): int => count(array_filter($rows, $f));
            $ms     = array_map(static fn(array $r): float => (float) $r['mago']['ms'], $rows);
            sort($ms);
            $settled = static fn(array $r): bool => in_array($r['mago']['status'], ['ok', 'rejected'], true);
            $out[]   = sprintf(
                '| %s | %s | %s | %s | %s | %s | %s | %d / %d | %s | %s | %s | %.1f, %.2f |',
                $run['target'],
                $origin,
                number_format(count($rows)),
                number_format($count(static fn(array $r): bool => !$r['zend'])),
                percent($count(static fn(array $r): bool => $settled($r) && ($r['mago']['status'] === 'ok') === $r['zend']), count($rows)),
                number_format($count(static fn(array $r): bool => $r['zend'] && $r['mago']['status'] === 'rejected')),
                number_format($count(static fn(array $r): bool => !$r['zend'] && $r['mago']['status'] === 'ok')),
                $count(static fn(array $r): bool => $r['mago']['status'] === 'timeout'),
                $count(static fn(array $r): bool => $r['mago']['status'] === 'crash'),
                percent($count(static fn(array $r): bool => $r['ours'] === $r['zend']), count($rows)),
                number_format($count(static fn(array $r): bool => $r['zend'] && !$r['ours'])),
                number_format($count(static fn(array $r): bool => !$r['zend'] && $r['ours'])),
                array_sum($ms) / 1000,
                $ms[intdiv(count($ms), 2)],
            );

            foreach ($rows as $r) {
                if ($r['zend'] && $r['mago']['status'] === 'rejected') {
                    $groups[$run['target']][$origin]['over'][shape($r['mago']['message'])][] = $r['id'];
                } elseif (!$r['zend'] && $r['mago']['status'] === 'ok') {
                    $groups[$run['target']][$origin]['under'][shape($r['zendMessage'])][] = $r['id'];
                }
            }
        }
    }

    foreach ($groups as $target => $origins) {
        foreach ($origins as $origin => $kinds) {
            foreach (['over' => 'Mago rejects what Zend compiles', 'under' => 'Mago accepts what Zend rejects'] as $kind => $title) {
                $out = [...$out, ...groupTable(title: "$title — $target, $origin", groups: $kinds[$kind] ?? [], header: $kind === 'over' ? 'Mago message shape' : 'Zend message shape')];
            }
        }
    }

    return implode("\n", $out) . "\n";
}

/**
 * @param array<string, list<string>> $groups
 *
 * @return list<string>
 */
function groupTable(string $title, array $groups, string $header): array
{
    if ($groups === []) {
        return [];
    }

    uasort($groups, static fn(array $a, array $b): int => count($b) <=> count($a));
    $lines = ['', "### $title", '', "| Cases | $header | Examples |", '|---:|---|---|'];

    foreach (array_slice($groups, 0, 25, true) as $shape => $ids) {
        $lines[] = sprintf('| %d | %s | %s |', count($ids), str_replace('|', '\|', $shape), implode(', ', array_map(static fn(string $id): string => "`$id`", array_slice($ids, 0, 2))));
    }

    if (count($groups) > 25) {
        $lines[] = sprintf('| … | %d more shapes | |', count($groups) - 25);
    }

    return $lines;
}

function percent(int $part, int $whole): string
{
    return sprintf('%s (%.2f %%)', number_format($part), $whole === 0 ? 0 : 100 * $part / $whole);
}

function ensure(bool $condition, string $what): void
{
    if (!$condition) {
        throw new RuntimeException("self-test failed: $what");
    }
}

/** Runs the harness on a stub that stands for Mago: it never executes Mago. */
function selfTest(): void
{
    $dir = sys_get_temp_dir() . '/kariricode-mago-self-test-' . bin2hex(random_bytes(4));
    ensure(mkdir("$dir/sources", 0777, true), 'temporary directory');
    $sources = ['valid' => '<?php echo 1;', 'invalid' => '<?php echo ;', 'linked' => '<?php class A {} class A {}', 'slow' => '<?php // sleep'];
    $index   = [];
    $cases   = [];

    foreach (array_keys($sources) as $i => $id) {
        file_put_contents("$dir/sources/$i.php", $sources[$id]);
        $index[(string) $i] = $id;
        $zend               = $id === 'valid' || $id === 'slow';
        $cases[]            = ['id' => $id, 'origin' => 'php-src', 'zend' => ['ok' => $zend, 'message' => $zend ? null : 'Fatal error: x in /tmp/1.php on line 1'], 'ours' => ['ok' => $id !== 'invalid'], 'nikic' => ['ok' => true]];
    }

    file_put_contents("$dir/sources/index.json", json_encode($index, JSON_THROW_ON_ERROR));
    file_put_contents("$dir/results.json", json_encode(['target' => 'Php86', 'revision' => str_repeat('a', 40), 'semantic' => true, 'cases' => $cases], JSON_THROW_ON_ERROR));
    // The stub: a version, an error for `echo ;`, a hang for `sleep`.
    file_put_contents("$dir/stub.php", <<<'PHP'
        <?php
        if (($argv[1] ?? '') === '--version') { echo "mago 0.0.0-stub\n"; exit(0); }
        $source = (string) file_get_contents((string) end($argv));
        if (str_contains($source, 'sleep')) { sleep(5); }
        if (str_contains($source, 'echo ;')) { echo "\e[31merror[syntax]\e[0m: Unexpected token `;` in " . end($argv) . ":1:12\n"; exit(1); }
        exit(0);
        PHP);
    $mago = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$dir/stub.php");
    run(['mago' => $mago, 'args' => 'lint', 'sources' => "$dir/sources", 'results' => "$dir/results.json", 'out' => "$dir/mago.json", 'jobs' => '2', 'timeout' => '1']);
    $out    = json_decode((string) file_get_contents("$dir/mago.json"), true, 512, JSON_THROW_ON_ERROR);
    $status = array_column(array_map(static fn(array $r): array => ['id' => $r['id'], 'status' => $r['mago']['status']], $out['cases']), 'status', 'id');
    ensure($out['version'] === 'mago 0.0.0-stub', 'version');
    ksort($status);
    ensure($status === ['invalid' => 'rejected', 'linked' => 'ok', 'slow' => 'timeout', 'valid' => 'ok'], 'verdicts');
    $invalid = array_values(array_filter($out['cases'], static fn(array $r): bool => $r['id'] === 'invalid'))[0];
    ensure($invalid['mago']['message'] === 'error[syntax]: Unexpected token `;` in ' . "$dir/sources/1.php:1:12", 'message without colours');
    ensure(shape($invalid['mago']['message']) === 'error[syntax]: Unexpected token `…` in FILE', 'shape');
    $report = report(["$dir/mago.json"]);
    ensure(str_contains($report, '| Php86 | php-src | 4 | 2 | 2 (50.00 %) | 0 | 1 | 1 / 0 | 3 (75.00 %) | 0 | 1 |'), 'report row');
    ensure(str_contains($report, '| 1 | x | `linked` |'), 'accepted invalid group');
    array_map(unlink(...), [...(glob("$dir/sources/*") ?: []), "$dir/results.json", "$dir/mago.json", "$dir/stub.php"]);
    rmdir("$dir/sources");
    rmdir($dir);
    echo "self-test passed\n";
}

/** @return array{string, array<string, string|list<string>>} */
function arguments(array $argv): array
{
    $options    = [];
    $positional = [];

    for ($i = 2; $i < count($argv); ++$i) {
        if (str_starts_with($argv[$i], '--')) {
            $options[substr($argv[$i], 2)] = $argv[++$i] ?? '';
        } else {
            $positional[] = $argv[$i];
        }
    }

    $options['files'] = $positional;

    return [$argv[1] ?? '', $options];
}

[$command, $options] = arguments($argv);

match ($command) {
    'run'       => run($options),
    'report'    => print(report(is_array($options['files']) ? $options['files'] : [])),
    'self-test' => selfTest(),
    default     => throw new InvalidArgumentException('usage: mago-differential.php run|report|self-test'),
};
