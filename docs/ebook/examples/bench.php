<?php

declare(strict_types=1);

/** Small teaching harness, not the official parser competition runner. */
function ebookMode(): string
{
    $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    return ($status['jit']['on'] ?? false) ? 'jit' : (($status['opcache_enabled'] ?? false) ? 'opcache' : 'plain');
}

function ebookRequireMode(): void
{
    $expected = getenv('EBOOK_MODE');
    if ($expected !== false && $expected !== ebookMode()) {
        throw new RuntimeException("Requested $expected, actual " . ebookMode());
    }
    if (ini_get('opcache.enable_cli') && ini_get('opcache.jit_buffer_size') !== '0'
        && in_array((string) ini_get('opcache.jit'), ['tracing', '1254'], true) && ebookMode() !== 'jit') {
        throw new RuntimeException('Tracing requested but JIT is not active');
    }
}

function checkEqual(mixed $actual, mixed $expected, string $label): void
{
    if ($actual !== $expected) {
        throw new RuntimeException("Equivalence check failed: $label");
    }
}

function sample(callable $fn, int $calls, int $ops): float
{
    $start = hrtime(true);
    for ($i = 0; $i < $calls; ++$i) {
        $fn();
    }
    return (hrtime(true) - $start) / ($calls * $ops);
}

function calibrateVariant(callable $fn, float $seconds): int
{
    $fn();
    for ($n = 1; ; $n *= 2) {
        $elapsed = sample($fn, $n, 1) * $n / 1e9;
        if ($elapsed >= $seconds / 4 || $n >= 1048576) {
            return max(1, (int) min(1048576, $n * $seconds / max($elapsed, 1e-9)));
        }
    }
}

function percentile(array $values, float $p): float
{
    sort($values, SORT_NUMERIC);
    return (float) $values[max(0, (int) ceil(count($values) * $p) - 1)];
}

/** Bootstrap the median of paired per-round candidate/base ratios. */
function pairedInterval(array $ratios): array
{
    $rng = new Random\Randomizer(new Random\Engine\Mt19937(42));
    $n = count($ratios);
    $estimates = [];
    for ($b = 0; $b < 5000; ++$b) {
        $draw = [];
        for ($j = 0; $j < $n; ++$j) {
            $draw[] = $ratios[$rng->getInt(0, $n - 1)];
        }
        $estimates[] = percentile($draw, .5);
    }
    return [percentile($estimates, .025), percentile($estimates, .975)];
}

function compare(array $variants, int $operationsPerCall = 1, int $rounds = 15, float $targetSeconds = 0.05): void
{
    global $argv;
    ebookRequireMode();
    $rounds = getenv('EBOOK_ROUNDS') !== false ? (int) getenv('EBOOK_ROUNDS') : $rounds;
    $targetSeconds = getenv('EBOOK_TARGET_SECONDS') !== false ? (float) getenv('EBOOK_TARGET_SECONDS') : $targetSeconds;
    if ($rounds < 1 || $targetSeconds <= 0 || $operationsPerCall < 1 || $variants === []) {
        throw new InvalidArgumentException('Invalid benchmark configuration');
    }
    $only = getenv('EBOOK_ONLY');
    $only = $only === false ? null : $only;
    $isolated = in_array('--isolated', $argv, true) || getenv('EBOOK_ISOLATED') === '1' || ebookMode() === 'jit';
    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--only=')) {
            $only = substr($arg, 7);
        }
    }
    if ($only !== null) {
        $fn = $variants[$only] ?? throw new InvalidArgumentException("Unknown variant $only");
        $calls = calibrateVariant($fn, $targetSeconds);
        echo json_encode(['sample' => sample($fn, $calls, $operationsPerCall), 'mode' => ebookMode(), 'calls' => $calls], JSON_THROW_ON_ERROR), "\n";
        return;
    }
    $names = array_keys($variants);
    $samples = array_fill_keys($names, []);
    $calls = [];
    if (!$isolated) {
        foreach ($variants as $name => $fn) {
            $calls[$name] = calibrateVariant($fn, $targetSeconds);
        }
    }
    for ($r = 0; $r < $rounds; ++$r) {
        $shift = $r % count($names);
        $order = array_merge(array_slice($names, $shift), array_slice($names, 0, $shift));
        foreach ($order as $name) {
            $samples[$name][] = $isolated ? childSample($name, $targetSeconds) : sample($variants[$name], $calls[$name], $operationsPerCall);
        }
    }
    printf("%s, %d rounds; %s\n", $isolated ? 'fresh subprocess per variant/round' : 'shared process', $rounds, $rounds < 10 ? 'SMOKE ONLY' : 'exploratory statistics');
    printf("%-42s %12s %12s %12s %12s %12s %22s\n", 'variant', 'min ns/op', 'P50', 'P95', 'P99*', 'paired ratio', '95% CI*');
    $baseline = reset($samples);
    foreach ($samples as $name => $values) {
        $ratios = array_map(static fn(float $a, float $b): float => $a / max($b, 1e-9), $values, $baseline);
        $ci = $rounds >= 10 ? pairedInterval($ratios) : null;
        printf("%-42s %12.2f %12.2f %12.2f %12.2f %12.4f %22s\n", $name, min($values), percentile($values, .5), percentile($values, .95), percentile($values, .99), percentile($ratios, .5), $ci === null ? 'not estimated' : sprintf('[%.4f, %.4f]', ...$ci));
    }
    echo "* Exploratory, especially P99 with few rounds; no automatic win verdict.\n";
    $json = getenv('EBOOK_SAMPLES');
    if ($json !== false && $json !== '') {
        $payload = ['php' => PHP_VERSION, 'binary' => PHP_BINARY, 'mode' => ebookMode(), 'isolated' => $isolated, 'rounds' => $rounds, 'targetSeconds' => $targetSeconds, 'operationsPerCall' => $operationsPerCall, 'unit' => 'ns/op', 'samples' => $samples];
        if (file_put_contents($json, json_encode($payload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n") === false) {
            throw new RuntimeException('Cannot save raw samples');
        }
    }
}

function childSample(string $name, float $seconds): float
{
    global $argv;
    $args = array_values(array_filter(array_slice($argv, 1), static fn(string $a): bool => $a !== '--isolated' && !str_starts_with($a, '--only=')));
    $cmd = [PHP_BINARY];
    foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size', 'memory_limit'] as $key) {
        array_push($cmd, '-d', $key . '=' . ini_get($key));
    }
    array_push($cmd, $argv[0], ...$args);
    $err = tempnam(sys_get_temp_dir(), 'ebook-');
    if ($err === false) { throw new RuntimeException('Cannot allocate stderr file'); }
    try {
        $env = array_merge(getenv(), ['EBOOK_MODE' => ebookMode(), 'EBOOK_TARGET_SECONDS' => (string) $seconds, 'EBOOK_ONLY' => $name]);
        $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $err, 'w']], $pipes, null, $env);
        if (!is_resource($proc)) { throw new RuntimeException('Cannot start child'); }
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($proc);
        if ($code !== 0) { throw new RuntimeException("Child failed ($code): " . file_get_contents($err)); }
        $lines = explode("\n", trim($out));
        $data = json_decode(end($lines), true, 512, JSON_THROW_ON_ERROR);
        checkEqual($data['mode'], ebookMode(), 'child execution mode');
        if (!is_numeric($data['sample']) || $data['sample'] <= 0) { throw new RuntimeException('Invalid child sample'); }
        return (float) $data['sample'];
    } finally {
        unlink($err);
    }
}

function environment(): void
{
    ebookRequireMode();
    printf("PHP %s | execution=%s | JIT setting=%s\n\n", PHP_VERSION, ebookMode(), ini_get('opcache.jit'));
}
