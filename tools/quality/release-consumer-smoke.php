<?php

declare(strict_types=1);

use KaririCode\Parser\Core\AST\Decl\ClassNode;
use KaririCode\Parser\Core\AST\Decl\MethodNode;
use KaririCode\Parser\Core\AST\Decl\NamespaceNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Integration\LspDiagnosticBridge;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use KaririCode\Parser\ValueObject\ResourceLimits;
use KaririCode\Parser\Core\Visitor\PrettyPrinter;

require __DIR__ . '/vendor/autoload.php';

function expectContract(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @template T of Node
 *
 * @param class-string<T> $type
 *
 * @return T
 */
function childOfType(Node $parent, string $type): Node
{
    foreach ($parent->children() as $child) {
        if ($child instanceof $type) {
            return $child;
        }
    }

    throw new RuntimeException('Missing AST node: ' . $type);
}

/** @return array<string, list<string>> */
function extractRouteLiterals(ClassNode $controller): array
{
    $routes = [];
    foreach ($controller->members() as $member) {
        if (!$member instanceof MethodNode) {
            continue;
        }
        $route = $member->attributeGroups()[0]->attributes()[0] ?? null;
        expectContract($route?->name() === 'Route', 'Expected Route on ' . $member->name());
        $routes[$member->name()] = array_map(
            static function (Node $argument): string {
                if (!$argument instanceof LiteralNode) {
                    throw new RuntimeException('Expected a literal route argument.');
                }

                return $argument->value();
            },
            $route?->arguments() ?? [],
        );
    }

    return $routes;
}

expectContract(!class_exists('PhpParser\ParserFactory'), 'Development dependency leaked into the consumer.');
$source = file_get_contents(__DIR__ . '/controller.php.txt');
if ($source === false) {
    throw new RuntimeException('Missing controller source fixture.');
}
$config = new ParseConfig(targetVersion: PhpVersion::Php84, limits: new ResourceLimits(maxSourceBytes: 4096));
$parser = new PhpParser();

$result = $parser->parse($source, $config);
if ($result->hasErrors() || $result->ast === null) {
    throw new RuntimeException('The shipped package cannot parse the controller.');
}
$namespace = childOfType($result->ast, NamespaceNode::class);
$controller = childOfType($result->ast, ClassNode::class);
expectContract($namespace->name() === 'KaririCode\ClassDiscovery\Example\Controller', 'Namespace changed.');
expectContract($controller->name() === 'ProductController', 'Controller declaration changed.');
expectContract(str_contains($controller->docComment()?->text ?? '', 'HTTP controller for product resource operations.'), 'Class PHPDoc was lost.');

$expected = ['index' => ["'/products'", "'GET'"], 'show' => ["'/products/{id}'", "'GET'"]];
expectContract(extractRouteLiterals($controller) === $expected, 'Route attributes changed.');
$group = $controller->attributeGroups()[0] ?? throw new RuntimeException('Missing class attribute group.');
$span = $group->span();
expectContract(substr($source, $span->startOffset, $span->endOffset - $span->startOffset) === "#[Route('/products')]", 'Class attribute byte span changed.');

$printed = (new PrettyPrinter(strict: true))->printFile($result->ast);
$roundTrip = $parser->parse($printed, $config);
if ($roundTrip->hasErrors() || $roundTrip->ast === null) {
    throw new RuntimeException('Strict printer output does not parse.');
}
$printedController = childOfType($roundTrip->ast, ClassNode::class);
expectContract(extractRouteLiterals($printedController) === $expected, 'Round-trip changed route discovery.');

$broken = "<?php\n\$ação = \"😀\" +;";
$invalid = $parser->parse($broken, $config);
$lsp = (new LspDiagnosticBridge())->toLsp($invalid->diagnostics, $broken, PositionEncoding::Utf16);
expectContract($invalid->hasErrors() && $invalid->ast !== null, 'Editor recovery did not return a partial AST.');
expectContract(($lsp[0]['range']['start'] ?? null) === ['line' => 1, 'character' => 14], 'UTF-16 diagnostic range changed.');

$limited = $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php84, limits: new ResourceLimits(maxSourceBytes: 8)));
expectContract($limited->ast === null && ($limited->diagnostics->errors()[0]->code ?? null) === DiagnosticCode::RESOURCE_LIMIT_EXCEEDED, 'Source-size limit did not reject the input.');
$reused = $parser->parse($source, $config);
expectContract(!$reused->hasErrors() && $reused->ast !== null, 'Parser did not recover after the resource limit.');
echo 'Installed consumer: route discovery, byte span, strict round-trip, UTF-16 recovery and resource limit passed on PHP ', PHP_VERSION, PHP_EOL;
