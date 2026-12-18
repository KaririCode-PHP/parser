<?php

declare(strict_types=1);

require getcwd() . '/tools/quality/bootstrap.php';

use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Integration\KaririCodeCacheBridge;
use KaririCode\Parser\Core\Optimization\AstCache;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;

$scenario = $argv[1] ?? '';
$input = $argv[2] ?? 'vendor/nikic/php-parser/lib';
$parser = new PhpParser(new NameBinder(), new PhpTypeChecker(), new AstCache(2));
$syntax = new ParseConfig(bind: false, typeCheck: false);
$results = [];

function measure(string $name, Closure $operation, int $count, int $warmup = 0): void
{
    global $results;
    for ($w = 0; $w < $warmup; ++$w) {
        $operation(-$warmup + $w);
    }
    $samples = [];
    $output = null;
    for ($i = 0; $i < $count; ++$i) {
        memory_reset_peak_usage();
        $start = hrtime(true);
        $output = $operation($i);
        $samples[] = [
            'ms' => (hrtime(true) - $start) / 1e6,
            'used_bytes' => memory_get_usage(false),
            'peak_live' => memory_get_peak_usage(false),
            'peak_allocated' => memory_get_peak_usage(true),
            'rss_peak' => getrusage()['ru_maxrss'] * 1024,
        ];
    }
    $results[$name] = ['samples' => $samples, 'last_result' => $output];
}

switch ($scenario) {
    case 'cache':
        $config = new ParseConfig(bind: false, typeCheck: false, optimize: true);
        $source = '<?php echo $value + 1;';
        $source4k = '<?php ' . str_repeat('echo $value + 1;' . "\n", 240);
        $parser->parse('<?php ;', $config);
        $cache = new AstCache(2);
        $ast = $parser->parse($source, $syntax)->ast;
        measure('cold_parse', static fn() => $parser->parse($source, $config)->ast !== null, 1);
        measure('warm_hit_parse', static fn() => $parser->parse($source, $config)->ast !== null, 100);
        measure('cold_parse_4k', static fn() => $parser->parse($source4k, $config)->ast !== null, 1);
        measure('warm_hit_parse_4k', static fn() => $parser->parse($source4k, $config)->ast !== null, 100);
        measure('changed_source_parse', static fn(int $i) => $parser->parse($source . " /*{$i}*/", $config)->ast !== null, 100, 2);
        measure('changed_source_parse_4k', static fn(int $i) => $parser->parse($source4k . " /*{$i}*/", $config)->ast !== null, 20, 2);
        measure('insert', static fn() => $cache->put($source, $ast), 1);
        measure('get_hit', static fn() => $cache->get($source) === $ast, 100, 2);
        measure('get_miss', static fn() => $cache->get($source . ' ') === null, 100, 2);
        measure('insert_eviction', static fn(int $i) => $cache->put($source . " /*{$i}*/", $ast), 100, 2);
        $results['evicted_original'] = $cache->get($source) === null;
        break;
    case 'external':
        $backend = new class {
            public ?string $key = null;
            public array $values = [];

            public function get(string $key): mixed
            {
                $this->key = $key;
                return isset($this->values[$key]) ? unserialize($this->values[$key]) : null;
            }

            public function set(string $key, Node $value): void
            {
                $this->values[$key] = serialize($value);
            }
        };
        $bridge = new KaririCodeCacheBridge($backend);
        foreach ([1024, 65536, 1048575, 1048576, 1048577, 4194304] as $size) {
            $source = str_repeat('x', $size);
            $expected = 'parser.' . hash('sha224', '6:ast-v6' . $source);
            measure('hash_and_external_miss_' . $size, static function () use ($bridge, $backend, $source, $expected): bool {
                return $bridge->get($source) === null && $backend->key === $expected;
            }, 20, 2);
        }
        $source = '<?php echo $value + 1;';
        $ast = $parser->parse($source, $syntax)->ast;
        measure('serialize_and_store', static fn() => $bridge->put($source, $ast), 20, 2);
        measure('external_hit_and_decode', static fn() => $bridge->get($source) !== null, 20, 2);
        $source4k = '<?php ' . str_repeat('echo $value + 1;' . "\n", 240);
        $ast4k = $parser->parse($source4k, $syntax)->ast;
        measure('serialize_and_store_4k', static fn() => $bridge->put($source4k, $ast4k), 20, 2);
        measure('external_hit_and_decode_4k', static fn() => $bridge->get($source4k) !== null, 20, 2);
        break;
    case 'inheritance':
    case 'inheritance-empty':
    case 'inheritance-wide':
        foreach ([10, 50, 100, 250, 500, 1000] as $size) {
            $source = '<?php ';
            for ($i = 0; $i < $size; ++$i) {
                $parent = $i === 0 ? '' : ' extends C' . ($scenario === 'inheritance-wide' ? 0 : $i - 1);
                $method = $scenario === 'inheritance-empty' && $i > 0
                    ? '' : "public function m{$i}(): int { return {$i}; }";
                $source .= "class C{$i}{$parent} { {$method} }\n";
            }
            measure((string) $size, static function () use ($parser, $source): array {
                $result = $parser->parse($source);

                return ['errors' => $result->hasErrors(), 'bytes' => strlen($source), 'passes' => $result->passTimings];
            }, 5, 2);
        }
        break;
    case 'recovery':
        $engine = $input;
        if (!in_array($engine, ['kariricode', 'nikic'], true)) {
            throw new InvalidArgumentException('recovery requires kariricode or nikic');
        }
        $candidate = $engine === 'kariricode' ? new PhpParser() : nikic();
        $fixtures = [
            'missing_delimiter' => '<?php function broken() { if (1 { echo 1; } } function after() {}',
            'unclosed_interpolation' => '<?php echo "' . str_repeat('a {$v ', 1000),
            'invalid_character' => "<?php echo 1; \x01 echo 2;",
            'invalid_comment' => '<?php echo 1; /* unfinished',
            'truncated' => '<?php class A { public function f(',
            'dense_malformed_1k' => '<?php ' . str_repeat('echo $x + ;', 90),
            'dense_malformed_16k' => '<?php ' . str_repeat('echo $x + ;', 1489),
        ];
        foreach ($fixtures as $name => $source) {
            measure($name, static function () use ($candidate, $syntax, $source): array {
                if ($candidate instanceof PhpParser) {
                    $result = $candidate->parse($source, $syntax);
                    return ['bytes' => strlen($source),
                        'ast' => $result->ast !== null, 'diagnostics' => count($result->diagnostics->all())];
                }
                $handler = new \PhpParser\ErrorHandler\Collecting();
                $ast = $candidate->parse($source, $handler);
                return ['bytes' => strlen($source),
                    'ast' => $ast !== null, 'diagnostics' => count($handler->getErrors())];
            }, 20, 2);
            $results[$name]['sha256'] = hash('sha256', $source);
        }
        $results['engine'] = $engine;
        break;
    case 'controls':
        $source = '<?php ' . str_repeat('echo $value + 1;', 400);
        $nested = '<?php ' . str_repeat('(', 50) . '1' . str_repeat(')', 50) . ';';
        foreach ([
            'unbudgeted' => [$source, null],
            'budgeted' => [$source, new ResourceLimits()],
            'cancellation' => [$source, new ResourceLimits(cancellationProbe: static fn() => true)],
            'token_limit' => [$source, new ResourceLimits(maxTokens: 10)],
            'node_limit' => [$source, new ResourceLimits(maxNodes: 10)],
            'recursion_limit' => [$nested, new ResourceLimits(maxRecursionDepth: 8)],
            'deadline' => [$source, new ResourceLimits(maxDurationMs: 0)],
            'reuse_after_limits' => [$source, null],
        ] as $id => [$bytes, $limits]) {
            measure($id, static function () use ($parser, $bytes, $limits): array {
                $result = $parser->parse($bytes, new ParseConfig(bind: false, typeCheck: false, limits: $limits));
                return ['ast' => $result->ast !== null, 'errors' => $result->hasErrors(),
                    'codes' => array_map(static fn($d) => $d->code, $result->diagnostics->all())];
            }, 20, 2);
        }
        break;
    case 'worker':
        foreach ([1000, 10000, 100000] as $iterations) {
            measure((string) $iterations, static function () use ($parser, $syntax, $iterations): array {
                $points = [];
                for ($i = 0; $i < $iterations; ++$i) {
                    $result = $parser->parse($i % 10 === 0 ? '<?php echo ;' : '<?php echo $x + 1;', $syntax);
                    unset($result);
                    if ($i % 1000 === 999 || $i === 0) {
                        $points[] = ['iteration' => $i + 1, 'live' => memory_get_usage(false), 'gc' => gc_status()];
                    }
                }

                return $points;
            }, 1);
        }
        break;
    case 'native':
        $inputs = array_map('file_get_contents', corpus($input));
        measure('zend_tokenizer', static function () use ($inputs): int {
            $tokens = 0;
            foreach ($inputs as $source) {
                $tokens += count(PhpToken::tokenize($source));
            }
            return $tokens;
        }, 20, 2);
        if (extension_loaded('ast')) {
            measure('php_ast', static function () use ($inputs): int {
                $accepted = 0;
                foreach ($inputs as $source) {
                    try {
                        ast\parse_code($source, max(ast\get_supported_versions()));
                        ++$accepted;
                    } catch (ParseError) {
                        continue;
                    }
                }
                return $accepted;
            }, 20, 2);
            $results['ast_extension'] = phpversion('ast');
        }
        break;
    default:
        throw new InvalidArgumentException('Usage: scenarios.php cache|external|inheritance|inheritance-empty|inheritance-wide|recovery|controls|worker|native [corpus]');
}
echo json_encode(['scenario' => $scenario, 'php' => PHP_VERSION, 'results' => $results],
    JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
