<?php

declare(strict_types=1);

// Linux-only, deliberately outside PHPUnit/Infection. Each case gets a
// fresh PHP process, a wall-clock watchdog and process address-space cap.
// Usage: php tools/quality/fuzz-isolated.php [seed] [mutation-count]

use Random\Engine\Mt19937;
use Random\Randomizer;

const PHP_HEAP = '64M';
const ADDRESS_SPACE = '536870912';
const OUTPUT_LIMIT = '1048576';
const TIMEOUT = '2s';

function runChild(array $args, string $source, string $scratch): array
{
    $input = $scratch . '/input';
    $output = $scratch . '/stdout';
    $errors = $scratch . '/stderr';
    if (file_put_contents($input, $source) !== strlen($source)) {
        throw new RuntimeException('Cannot write child input');
    }
    $command = ['/usr/bin/timeout', '--kill-after=1s', TIMEOUT, '/usr/bin/prlimit', '--as=' . ADDRESS_SPACE, '--fsize=' . OUTPUT_LIMIT, '--', PHP_BINARY, '-d', 'memory_limit=' . PHP_HEAP, '-d', 'display_errors=stderr', '-d', 'log_errors=0', ...$args];
    $process = proc_open($command, [
        0 => ['file', $input, 'r'],
        1 => ['file', $output, 'w'],
        2 => ['file', $errors, 'w'],
    ], $pipes);

    if (!is_resource($process)) {
        throw new RuntimeException('Cannot launch isolated worker');
    }

    $exit = proc_close($process);

    return [
        'exit' => $exit,
        'stdout' => (string) file_get_contents($output, false, null, 0, 8192),
        'stderr' => (string) file_get_contents($errors, false, null, 0, 8192),
    ];
}

function saveFailure(string $directory, int $seed, string $case, string $source, array $result): void
{
    $base = $directory . '/' . $seed . '-' . $case . '-' . substr(hash('sha256', $source), 0, 16);
    // Binary file, not an executable PHP fixture. No source is evaluated.
    if (file_put_contents($base . '.bin', $source) !== strlen($source)) {
        throw new RuntimeException('Cannot save failing input');
    }
    $metadata = [
        'seed' => $seed,
        'case' => $case,
        'sha256' => hash('sha256', $source),
        'bytes' => strlen($source),
        'exit' => $result['exit'],
        'stdout_base64' => base64_encode($result['stdout']),
        'stderr_base64' => base64_encode($result['stderr']),
    ];
    if (file_put_contents($base . '.json', json_encode($metadata, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n") === false) {
        throw new RuntimeException('Cannot save failure metadata');
    }
    fwrite(STDERR, "FAIL {$case}: exit={$result['exit']} reproducer={$base}.bin\n");
}

function generatedCases(int $seed, int $count): Generator
{
    $families = [
        'groups' => '<?php echo ' . str_repeat('(', 2048) . '1' . str_repeat(')', 2048) . ';',
        'left-chain' => '<?php echo 1' . str_repeat(' + 1', 4096) . ';',
        'right-chain' => '<?php $a' . str_repeat(' = $a', 4096) . ';',
        'statements' => '<?php ' . str_repeat('echo 1;', 4096),
        'variable-chain' => '<?php echo ' . str_repeat('$', 4096) . 'a;',
        'nested-blocks' => '<?php ' . str_repeat('if (true) {', 512) . 'echo 1;' . str_repeat('}', 512),
        'interpolation' => '<?php echo "' . str_repeat('$a ', 8192) . '";',
        'broken-comments' => '<?php /*' . str_repeat('*', 32768),
        'binary' => "<?php \0" . str_repeat("\xff\0", 8192),
    ];
    yield from $families;

    $random = new Randomizer(new Mt19937($seed));
    $bases = [
        '$a = f(1, 2);', 'if ($x) { echo 1; } else { echo 2; }',
        'function f(int $x): int { return $x + 1; }',
        'class C { public int $x = 1; }', 'echo "hello {$a[0]}";',
        '$a = [1, 2, 3];', 'namespace A; use B\C; new C();',
        'function f((A&B)|null $x): void {}', '$x = match ($a) { 1 => 2, default => 3 };',
    ];
    $inserts = ['(', ')', '{', '}', '[', ']', ';', ',', '$', '?', '"', "'", '/*', "\0", "\xff", '=>', '??', 'namespace', '<<<X', "\n"];

    for ($i = 0; $i < $count; ++$i) {
        $body = $bases[$random->getInt(0, count($bases) - 1)];
        $edits = $random->getInt(1, 5);

        for ($j = 0; $j < $edits; ++$j) {
            $at = $random->getInt(0, strlen($body));
            $insert = $inserts[$random->getInt(0, count($inserts) - 1)];
            $body = substr_replace($body, str_repeat($insert, $random->getInt(1, 4)), $at, $random->getInt(0, 3));
        }

        yield "mutant-{$i}" => '<?php ' . $body;
    }
}

if (PHP_OS_FAMILY !== 'Linux' || !is_executable('/usr/bin/timeout') || !is_executable('/usr/bin/prlimit')) {
    fwrite(STDERR, "Isolated fuzzing requires Linux, GNU timeout and util-linux prlimit.\n");
    exit(2);
}
$seed = filter_var($argv[1] ?? '2718', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
$count = filter_var($argv[2] ?? '96', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
if ($seed === false || $count === false) {
    fwrite(STDERR, "Usage: php tools/quality/fuzz-isolated.php [seed 0..2147483647] [count 1..10000]\n");
    exit(2);
}

$scratch = sys_get_temp_dir() . '/parser-fuzz-' . bin2hex(random_bytes(12));
$failures = dirname(__DIR__, 2) . '/build/parser-fuzz';
if (!mkdir($scratch, 0700) || (!is_dir($failures) && !mkdir($failures, 0700, true))) {
    throw new RuntimeException('Cannot create harness directories');
}

try {
    // Confirm both watchdogs are active, not merely configured.
    $timeout = runChild(['-r', 'sleep(10);'], '', $scratch);
    if (!in_array($timeout['exit'], [124, 137], true)) {
        throw new RuntimeException('Wall-clock watchdog self-test failed');
    }
    $memory = runChild(['-r', 'echo strlen(str_repeat("x", 96 * 1024 * 1024));'], '', $scratch);
    if ($memory['exit'] === 0 || !str_contains($memory['stderr'], 'Allowed memory size')) {
        throw new RuntimeException('PHP heap watchdog self-test failed');
    }

    // Confirm the OS-level caps from inside the restricted child.
    $caps = runChild(['-r', 'echo file_get_contents("/proc/self/limits");'], '', $scratch);
    if ($caps['exit'] !== 0
        || preg_match('/^Max address space\s+536870912\s+536870912\s+bytes/m', $caps['stdout']) !== 1
        || preg_match('/^Max file size\s+1048576\s+1048576\s+bytes/m', $caps['stdout']) !== 1) {
        throw new RuntimeException('OS resource cap self-test failed');
    }

    $failed = 0;
    $tested = 0;
    foreach (generatedCases($seed, $count) as $case => $source) {
        ++$tested;
        $result = runChild([__DIR__ . '/fuzz-worker.php'], $source, $scratch);
        $report = json_decode($result['stdout'], true);
        if ($result['exit'] !== 0 || ($report['status'] ?? null) !== 'ok' || !is_bool($report['rejected'] ?? null) || !is_int($report['errors'] ?? null) || $result['stderr'] !== '') {
            ++$failed;
            saveFailure($failures, $seed, $case, $source, $result);
        }
    }
    printf("Isolated fuzz: seed=%d cases=%d failures=%d\n", $seed, $tested, $failed);
} finally {
    foreach (['input', 'stdout', 'stderr'] as $file) {
        if (is_file($scratch . '/' . $file)) {
            unlink($scratch . '/' . $file);
        }
    }
    rmdir($scratch);
}

exit($failed === 0 ? 0 : 1);
