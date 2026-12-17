<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use KaririCode\Parser\Core\AST\Decl\ParamNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;

// PHP 8.6 parameter doc comments against Zend 8.6: every fixed fixture
// runs under Zend, which reports ReflectionParameter::getDocComment() for
// each parameter of its target; the parser reports Node::docComment() for
// each parameter of the source. Fixtures declare and reflect only; they
// call nothing else.

if (PHP_VERSION_ID < 80600 || PHP_VERSION_ID >= 80700) {
    throw new RuntimeException('Requires Zend PHP 8.6');
}

$reflect = <<<'PHP'

    $r = match (true) {
        $target === 'closure' => new ReflectionFunction($fn),
        $target === 'hook' => (new ReflectionProperty('C', 'x'))->getHook(PropertyHookType::Set),
        is_array($target) => new ReflectionMethod($target[0], $target[1]),
        default => new ReflectionFunction($target),
    };
    echo json_encode(array_map(static fn(ReflectionParameter $p): string|false => $p->getDocComment(), $r->getParameters()), JSON_THROW_ON_ERROR);
    PHP;

$cases  = require dirname(__DIR__, 2) . '/tests/Fixture/php86-parameter-doc-cases.php';
$parser = new PhpParser();
$rows   = [];

foreach ($cases as $id => $case) {
    [$body, $target, $zendExpected] = $case;
    $parserExpected = $case[3] ?? $zendExpected;
    $source = "<?php\n" . $body . "\n";
    $script = $source . '$target = ' . var_export($target, true) . ";\n" . $reflect;
    $path   = tempnam(sys_get_temp_dir(), 'parameter-doc-');

    if ($path === false) {
        throw new RuntimeException('Unable to create fixed fixture');
    }

    try {
        if (file_put_contents($path, $script) !== strlen($script)) {
            throw new RuntimeException('Unable to write fixture');
        }

        $output = [];
        $status = -1;
        exec(escapeshellarg(PHP_BINARY) . ' -n ' . escapeshellarg($path) . ' 2>&1', $output, $status);
        $zend = $status === 0 ? json_decode(implode("\n", $output), true, flags: JSON_THROW_ON_ERROR) : ['zend status ' . $status => implode("\n", $output)];

        $ast  = $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php86, bind: false, typeCheck: false))->ast;
        $docs = [];
        $walk = static function (Node $node) use (&$walk, &$docs): void {
            if ($node instanceof ParamNode) {
                $docs[] = $node->docComment()->text ?? false;
            }

            foreach ($node->children() as $child) {
                $walk($child);
            }
        };

        if ($ast !== null) {
            $walk($ast);
        }

        $rows[] = [
            'id' => $id, 'zend_expected' => $zendExpected, 'zend' => $zend,
            'parser_expected' => $parserExpected, 'parser' => $docs, 'divergence' => isset($case[3]),
        ];
    } finally {
        unlink($path);
    }
}

$failures = array_filter($rows, static fn(array $row): bool => $row['zend'] !== $row['zend_expected'] || $row['parser'] !== $row['parser_expected']);
echo json_encode(['php' => PHP_VERSION, 'cases' => $rows, 'mismatches' => count($failures)], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
exit($failures === [] ? 0 : 1);
