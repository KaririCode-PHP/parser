<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Conformance;

use JsonException;
use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\ContainerFailure;
use KaririCode\Contract\Exception\NotFound;
use KaririCode\Contract\Exception\Protocol;
use KaririCode\Contract\Exception\Runtime;
use KaririCode\Contract\Exception\Validation;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Exception\PsCode;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpToken;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Executable checks of the ARFA 1.3 and Spec V4.6.0 rules the package
 * claims, so conformance is measured rather than asserted in prose.
 */
#[CoversNothing]
final class ArfaConformanceTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    private const string SOURCE_NAMESPACE = 'KaririCode\\Parser\\';

    /** The syntax pass, where the §30 erratum of ADR-022 applies. */
    private const string SYNTAX_PASS = '#\ACore/(?:Lexer|Token|Parser)/#';

    private const string AST_NAMESPACE = 'KaririCode\\Parser\\Core\\AST\\';

    private const int ERROR_CODE_MIN = 9500;

    private const int ERROR_CODE_MAX = 9999;

    private const int MARKER_WIDTH = 72;

    /** Comment criteria C2–C5 of Spec V4.6.0 §17; C1 is the summary sentence that opens the docblock. */
    private const array COMMENT_MARKERS = ['Preconditions:', 'Thread-safety:', 'Side effects:', 'Example', 'References:'];

    private const array FAMILIES = [Validation::class, NotFound::class, Configuration::class, Protocol::class, ContainerFailure::class, Runtime::class];

    /** Composer gates of Spec V4.6.0 §29.1. */
    private const array QUALITY_GATES = ['test', 'test-conformance', 'phpstan', 'psalm', 'cs-check', 'complexity', 'perf-audit', 'perf-cachegrind', 'mutation', 'security'];

    /** Backed enums, each with its E-003 justification: an external contract reads the value. */
    private const array BACKED_ENUMS = ['Enum/PositionEncoding.php', 'Exception/PsCode.php'];

    /** The concrete exceptions of the package, each built by named constructors only. */
    private const array EXCEPTIONS = ['DuplicateGrammarException', 'MissingStatementContextException', 'UnprintableNodeException'];

    /** Namespaces src may import: its own, the two runtime dependencies (Spec V4.6.0 §31). */
    private const string IMPORTABLE = '#\A(KaririCode\\\\(Parser|Contract|Exception)\\\\|[A-Za-z_][A-Za-z0-9_]*\z)#';

    /**
     * Patterns that search rather than validate: the heredoc closer is
     * found line by line (/m), so it anchors the line start, not the end.
     */
    private const array SEARCH_PATTERNS = ["'/^[ \\t]*'"];

    private const array ADR_SECTIONS = [
        '## Status',
        '## Date',
        '## Context',
        '## Decision',
        '## Consequences',
        '## Alternatives Considered',
        '## References',
    ];

    // ── Files ────────────────────────────────────────────────────────────

    #[Test]
    public function everySourceFileIsStrictAndDeclaresExactlyOneNamedType(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            self::assertStringStartsWith("<?php\n\ndeclare(strict_types=1);\n", $code, $relative);
            self::assertSame(1, self::namedTypeDeclarations($code), $relative);
            self::assertSame(basename($relative, '.php'), self::reflect($relative)->getShortName(), $relative);
        }
    }

    #[Test]
    public function docblocksMeetTheFiveCommentCriteria(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            $doc = (string) self::reflect($relative)->getDocComment();
            $summary = trim((string) preg_replace('#^/\*\*\s*\*\s*#', '', $doc));

            self::assertNotSame('', $doc, $relative . ': C1 role');
            self::assertDoesNotMatchRegularExpression('/^(Represents|This (class|interface|enum)|Class|Interface)\b/', $summary, $relative . ': C1 states a role, not a restatement');

            foreach (self::COMMENT_MARKERS as $marker) {
                self::assertStringContainsString($marker, $doc, $relative);
            }

            self::assertDoesNotMatchRegularExpression('/@(package|author|license)\b/', $code, $relative);
        }
    }

    #[Test]
    public function sectionMarkersAreSeventyTwoColumnsWide(): void
    {
        foreach ([...self::sourceFiles(), ...self::testFiles()] as $relative => $code) {
            foreach (explode("\n", $code) as $number => $line) {
                if (str_starts_with(ltrim($line), '// ─')) {
                    self::assertSame(self::MARKER_WIDTH, mb_strlen(ltrim($line)), sprintf('%s:%d', $relative, $number + 1));
                }
            }
        }
    }

    // ── Types ────────────────────────────────────────────────────────────

    #[Test]
    public function concreteClassesAreFinal(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            $type = self::reflect($relative);

            if ($type->isInterface() || $type->isEnum() || $type->isAbstract()) {
                continue;
            }

            self::assertTrue($type->isFinal(), $relative);
        }
    }

    #[Test]
    public function valueObjectsSnapshotsAndConfigurationAreFinalReadonly(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            if (preg_match('#^(ValueObject/|Event/|Attribute/)#', $relative) !== 1) {
                continue;
            }

            $type = self::reflect($relative);

            // ADR-020: Span builds its positions on the first read, which a
            // readonly class cannot; it stays final and nothing outside it
            // can write a property.
            if ($relative === 'ValueObject/Span.php') {
                self::assertTrue($type->isFinal(), $relative);

                foreach ($type->getProperties() as $property) {
                    self::assertTrue(!$property->isPublic() || $property->isPrivateSet() || $property->isReadOnly(), $relative . '::$' . $property->getName());
                }

                continue;
            }

            self::assertTrue($type->isFinal() && $type->isReadOnly(), $relative);
        }
    }

    #[Test]
    public function readonlyClassesDeclareNoPropertyHooksPerErrataE040(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            $type = self::reflect($relative);

            if (!$type->isReadOnly()) {
                continue;
            }

            foreach ($type->getProperties() as $property) {
                self::assertFalse($property->hasHooks(), $relative . '::$' . $property->getName());
            }

            self::assertSame(1, self::countTokens($code, T_READONLY), $relative . ': readonly repeated inside a readonly class');
        }
    }

    #[Test]
    public function classConstantsAreTyped(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            foreach (self::reflect($relative)->getReflectionConstants() as $constant) {
                if ($constant->isEnumCase()) {
                    continue;
                }

                self::assertTrue($constant->hasType(), $relative . '::' . $constant->getName());
            }
        }
    }

    #[Test]
    public function inheritanceInsideThePackageIsAtMostTwoLevelsDeep(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            $depth = 1;

            for ($parent = self::reflect($relative)->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
                if (str_starts_with($parent->getName(), self::SOURCE_NAMESPACE)) {
                    ++$depth;
                }
            }

            self::assertLessThanOrEqual(2, $depth, $relative);
        }
    }

    #[Test]
    public function noTypeKeepsMutableStaticState(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            foreach (self::reflect($relative)->getProperties() as $property) {
                self::assertFalse($property->isStatic(), $relative . '::$' . $property->getName());
            }

            self::assertSame(0, preg_match('/^\s*static \$/m', $code), $relative . ': static variable');
        }
    }

    #[Test]
    public function namesAndMethodsAvoidTheForbiddenPatterns(): void
    {
        $forbiddenMethods = ['toarray', 'fromarray', 'jsonserialize', 'tojson', '__get', '__set', '__isset', '__unset', '__call', '__callstatic'];

        foreach (self::sourceFiles() as $relative => $code) {
            $type = self::reflect($relative);
            self::assertDoesNotMatchRegularExpression('/(Interface|Manager|Helper|Util|Utils)\z/', $type->getShortName(), $relative);
            self::assertNotContains('JsonSerializable', $type->getInterfaceNames(), $relative);

            foreach ($type->getMethods() as $method) {
                self::assertNotContains(strtolower($method->getName()), $forbiddenMethods, $relative);
            }
        }
    }

    #[Test]
    public function regexesAnchorTheEndWithBackslashZ(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            foreach (PhpToken::tokenize($code) as $token) {
                if ($token->is(T_CONSTANT_ENCAPSED_STRING) && preg_match("#^'/\\^#", $token->text) === 1 && !in_array(needle: $token->text, haystack: self::SEARCH_PATTERNS, strict: true)) {
                    self::assertStringEndsWith('\z/\'', $token->text, $relative);
                }
            }
        }

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function callSitesWithThreeOrMoreArgumentsNameThem(): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $finder = new NodeFinder();
        $offenders = [];
        $checked = 0;

        foreach (self::sourceFiles() as $relative => $code) {
            $ast = (new NodeTraverser(new NameResolver()))->traverse($parser->parse($code) ?? []);
            $private = self::privateMethods($ast);
            $syntaxPass = preg_match(self::SYNTAX_PASS, $relative) === 1;

            foreach ($finder->findInstanceOf($ast, Node\Expr\CallLike::class) as $call) {
                if ($call->isFirstClassCallable() || count($call->getArgs()) < 3 || self::isExemptFromNamedArguments($call)
                    || ($syntaxPass && self::isInternalToTheSyntaxPass($call, $private))) {
                    continue;
                }

                ++$checked;

                if (self::hasUnnamedArgument($call)) {
                    $offenders[] = sprintf('%s:%d', $relative, $call->getStartLine());
                }
            }
        }

        self::assertGreaterThan(0, $checked);
        self::assertSame([], $offenders, 'Spec V4.6.0 §30: name the arguments of every call with three or more.');
    }

    private static function hasUnnamedArgument(Node\Expr\CallLike $call): bool
    {
        foreach ($call->getArgs() as $argument) {
            if ($argument->name === null && !$argument->unpack) {
                return true;
            }
        }

        return false;
    }

    #[Test]
    public function contractsAreInterfaces(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            if (str_starts_with($relative, 'Contract/')) {
                self::assertTrue(self::reflect($relative)->isInterface(), $relative);
            }
        }
    }

    /**
     * ARFA 1.3 P4 and Spec V4.6.0 §31: src imports its own types, the
     * contracts and exception bases of the ecosystem and PHP's own classes;
     * other packages (a cache, a dispatcher) reach it duck-typed through the
     * Integration bridges.
     */
    #[Test]
    public function importsStayInsideThePackageTheContractsAndTheExceptionBases(): void
    {
        $imports = 0;

        foreach (self::sourceFiles() as $relative => $code) {
            preg_match_all('/^use (?:function |const )?([^;]+);/m', $code, $matches);

            foreach ($matches[1] as $import) {
                ++$imports;
                self::assertMatchesRegularExpression(self::IMPORTABLE, trim(explode(' as ', $import)[0]), $relative);
            }
        }

        self::assertGreaterThan(0, $imports);
    }

    #[Test]
    public function enumsArePureUnlessAnExternalContractNeedsABackingType(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            $name = self::reflect($relative)->getName();

            if (enum_exists($name)) {
                $backed = in_array(needle: $relative, haystack: self::BACKED_ENUMS, strict: true);
                self::assertSame($backed, (new \ReflectionEnum($name))->isBacked(), $relative . ': E-003');

                if ($backed) {
                    self::assertStringContainsString('E-003', $code, $relative . ': the justification is written down');
                }
            }
        }
    }

    #[Test]
    public function everyDirectoryIsANamespaceSegment(): void
    {
        foreach (['src', 'tests'] as $root) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(self::ROOT . '/' . $root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST,
            );

            foreach ($iterator as $entry) {
                if ($entry instanceof \SplFileInfo && $entry->isDir()) {
                    self::assertMatchesRegularExpression('/\A[A-Z][A-Za-z0-9]*\z/', $entry->getFilename(), $entry->getPathname());
                }
            }
        }
    }

    /** Public data is read through properties and hooks, not get/set methods. */
    #[Test]
    public function publicMethodsAreNotAccessors(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            $type = self::reflect($relative);

            foreach ($type->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() === $type->getName()) {
                    self::assertDoesNotMatchRegularExpression('/\A(get|set)[A-Z]/', $method->getName(), $relative . '::' . $method->getName());
                }
            }
        }
    }

    // ── Errors ───────────────────────────────────────────────────────────

    #[Test]
    public function errorCodesAreUniqueAndInsideTheReservedBlock(): void
    {
        $codes = [];

        foreach (PsCode::cases() as $case) {
            self::assertGreaterThanOrEqual(self::ERROR_CODE_MIN, $case->value);
            self::assertLessThanOrEqual(self::ERROR_CODE_MAX, $case->value);
            $codes[$case->value] = $case->name;
        }

        self::assertCount(\count(PsCode::cases()), $codes);
        self::assertSame(9991, PsCode::UnprintableNode->value);
        self::assertSame('PS', PsCode::prefix());
        self::assertSame([self::ERROR_CODE_MIN, self::ERROR_CODE_MAX], [PsCode::block()->first, PsCode::block()->last]);
    }

    /** Diagnostics share the block with the exceptions (ADR-011, SPEC-001). */
    #[Test]
    public function diagnosticCodesAreUniqueAndInsideTheReservedBlock(): void
    {
        $codes = DiagnosticCode::all();

        self::assertNotEmpty($codes);
        self::assertSame($codes, array_values(array_unique($codes)));

        foreach ($codes as $code) {
            self::assertGreaterThanOrEqual(self::ERROR_CODE_MIN, $code);
            self::assertLessThanOrEqual(self::ERROR_CODE_MAX, $code);
        }
    }

    #[Test]
    public function exceptionsAreBuiltOnlyByTheirNamedConstructors(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            foreach (self::EXCEPTIONS as $exception) {
                if ($relative === 'Exception/' . $exception . '.php') {
                    continue;
                }

                self::assertDoesNotMatchRegularExpression('/\bnew\s+' . $exception . '\s*\(/', $code, $relative . ' builds ' . $exception . ' directly');
            }
        }
    }

    #[Test]
    public function everyConcreteExceptionBelongsToExactlyOneContractFamily(): void
    {
        $checked = 0;

        foreach (self::sourceFiles() as $relative => $code) {
            $type = self::reflect($relative);

            if (!str_starts_with($relative, 'Exception/') || $type->isAbstract() || $type->isEnum() || $type->isInterface()) {
                continue;
            }

            ++$checked;
            $families = array_filter(self::FAMILIES, static fn(string $family): bool => $type->implementsInterface($family));
            self::assertCount(1, $families, $relative);
        }

        self::assertSame(count(self::EXCEPTIONS), $checked);
    }

    // ── Package metadata and supply chain ────────────────────────────────

    #[Test]
    public function composerDeclaresArfaAsvsAndSpecVersions(): void
    {
        $composer = self::composer();

        self::assertSame(
            ['arfa' => ['version' => '1.3', 'level' => 1], 'asvs' => ['version' => '5.0', 'level' => 2], 'spec' => '4.8.1', 'error-code-range' => 'PS 9500–9999'],
            self::at($composer, 'extra', 'kariricode'),
            'Spec V4.6.0 E-044 and gate G4',
        );
        self::assertSame('^2.11', self::at($composer, 'require', 'kariricode/contract'));
        self::assertSame('^2.0.4', self::at($composer, 'require', 'kariricode/exception'));

        // Spec V4.6.0 §31: PHP, the extension the code calls, kariricode/contract and kariricode/exception only.
        self::assertSame('*', self::at($composer, 'require', 'ext-ctype'));
        $runtime = array_keys((array) self::at($composer, 'require'));
        self::assertSame([], array_values(array_filter($runtime, static fn(string $package): bool => preg_match('#\A(php|ext-ctype|kariricode/(contract|exception))\z#', $package) !== 1)));

        foreach (['require', 'require-dev', 'suggest'] as $section) {
            self::assertNull(self::at($composer, $section, 'kariricode/framework'), $section);
        }
    }

    #[Test]
    public function composerExposesTheQualityGates(): void
    {
        $scripts = self::at(self::composer(), 'scripts');
        self::assertIsArray($scripts);

        foreach ([...self::QUALITY_GATES, 'sbom', 'check'] as $gate) {
            self::assertArrayHasKey($gate, $scripts, 'composer ' . $gate);
        }
    }

    #[Test]
    public function supplyChainIsPinned(): void
    {
        self::assertDoesNotMatchRegularExpression('#^/?composer\.lock$#m', self::document('.gitignore'), 'composer.lock is committed (Spec V4.6.0 §32)');
        $workflows = self::glob('/.github/workflows/*.yml');
        self::assertNotEmpty($workflows);
        $actions = 0;

        foreach ($workflows as $workflow) {
            foreach (self::lines($workflow) as $number => $line) {
                $where = basename($workflow) . ':' . ($number + 1);

                if (preg_match('/^\s*(?:-\s*)?uses:\s*(\S+)/', $line, $match) === 1) {
                    ++$actions;
                    self::assertWorkflowReference($match[1], $where);
                }

                if (preg_match('/^\s*image:\s*(\S+)/', $line, $match) === 1) {
                    self::assertMatchesRegularExpression('/@sha256:[0-9a-f]{64}\z/', $match[1], $where . ': image pinned by digest');
                }
            }
        }

        self::assertGreaterThan(0, $actions);
    }

    private static function assertWorkflowReference(string $reference, string $where): void
    {
        if (str_starts_with($reference, './')) {
            // A reusable workflow in the same repository is resolved by GitHub
            // from the caller's commit, not from a mutable external reference.
            self::assertMatchesRegularExpression('#\A\./\.github/workflows/[a-zA-Z0-9_-]+\.ya?ml\z#', $reference, $where . ': local reusable workflow');
            $relative = substr($reference, 2);
            self::assertMatchesRegularExpression('/^\s+workflow_call:\s*$/m', self::document($relative), $where . ': target declares workflow_call');

            return;
        }

        self::assertMatchesRegularExpression('/@[0-9a-f]{40}\z/', $reference, $where . ': action pinned by commit SHA');
    }

    // ── Documentation ────────────────────────────────────────────────────

    #[Test]
    public function documentationFollowsTheCanonicalLayout(): void
    {
        $adrs = self::glob('/docs/ADR/ADR-*.md');
        self::assertGreaterThanOrEqual(13, count($adrs));
        sort($adrs);

        foreach ($adrs as $index => $path) {
            self::assertMatchesRegularExpression('/\A' . sprintf('ADR-%03d-', $index + 1) . '[a-z0-9-]+\.md\z/', basename($path));
            $adr = (string) file_get_contents($path);

            foreach (self::ADR_SECTIONS as $section) {
                self::assertStringContainsString($section, $adr, basename($path));
            }
        }

        self::assertMatchesRegularExpression('/^- \*\*Status: (PENDING|PASS|FAIL)\*\*/m', self::document('docs/quality/QD-V460-COMPLIANCE.md'));

        foreach (['## Threat Model', '## ASVS 5.0', '## Supply Chain'] as $section) {
            self::assertStringContainsString($section, self::document('SECURITY.md'));
        }

        foreach (['## [4.1.0]', '### Breaking', '### Fixed'] as $heading) {
            self::assertStringContainsString($heading, self::document('CHANGELOG.md'));
        }
    }

    #[Test]
    public function documentationAndSourcesCiteTheCurrentSpec(): void
    {
        $texts = self::sourceFiles();

        foreach (['README.md', 'CHANGELOG.md', ...self::markdownUnder('docs')] as $relative) {
            $texts[$relative] = self::document($relative);
        }

        foreach ($texts as $relative => $text) {
            self::assertDoesNotMatchRegularExpression('/Spec V4\.0\b|\bE-013\b/', $text, $relative . ': cite Spec V4.6.0 and its errata numbers');
        }
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /**
     * Variadic values have no names (E-043): the printf family, and
     * Token::isOneOf(), which takes the token kinds to compare.
     */
    private static function isExemptFromNamedArguments(Node\Expr\CallLike $call): bool
    {
        if ($call instanceof Node\Expr\FuncCall) {
            return $call->name instanceof Node\Name && in_array(needle: $call->name->toLowerString(), haystack: ['sprintf', 'printf', 'vsprintf'], strict: true);
        }

        return ($call instanceof Node\Expr\MethodCall || $call instanceof Node\Expr\NullsafeMethodCall)
            && $call->name instanceof Node\Identifier
            && $call->name->toString() === 'isOneOf';
    }

    /**
     * The §30 erratum of ADR-022: in the syntax pass, a call to a private
     * method of the enclosing class (on `$this`, `self` or `static`) or to
     * the constructor of an AST node may pass its arguments by position;
     * PHP's JIT compiles no call with a named argument.
     *
     * @param array<string, true> $private the private methods of the file's class, lowercase
     */
    private static function isInternalToTheSyntaxPass(Node\Expr\CallLike $call, array $private): bool
    {
        if ($call instanceof Node\Expr\New_) {
            return $call->class instanceof Node\Name && str_starts_with($call->class->toString(), self::AST_NAMESPACE);
        }

        $onSelf = ($call instanceof Node\Expr\MethodCall && $call->var instanceof Node\Expr\Variable && $call->var->name === 'this')
            || ($call instanceof Node\Expr\StaticCall && $call->class instanceof Node\Name && in_array(needle: $call->class->toLowerString(), haystack: ['self', 'static'], strict: true));

        return $onSelf && $call->name instanceof Node\Identifier && isset($private[$call->name->toLowerString()]);
    }

    /**
     * @param array<Node> $ast
     * @return array<string, true> the private methods the file declares, lowercase
     */
    private static function privateMethods(array $ast): array
    {
        $private = [];

        foreach ((new NodeFinder())->findInstanceOf($ast, Node\Stmt\ClassMethod::class) as $method) {
            if ($method->isPrivate()) {
                $private[$method->name->toLowerString()] = true;
            }
        }

        return $private;
    }

    /** @return list<string> */
    private static function glob(string $pattern): array
    {
        $paths = glob(self::ROOT . $pattern);

        return $paths === false ? [] : $paths;
    }

    /** @return list<string> */
    private static function lines(string $path): array
    {
        $lines = file($path);

        return $lines === false ? [] : $lines;
    }

    /** @return array<mixed> */
    private static function composer(): array
    {
        try {
            $composer = json_decode(self::document('composer.json'), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            self::fail('composer.json is not valid JSON: ' . $error->getMessage());
        }

        self::assertIsArray($composer);

        return $composer;
    }

    private static function at(mixed $data, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }

            $data = $data[$key];
        }

        return $data;
    }

    private static function document(string $relative): string
    {
        $path = self::ROOT . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** @return list<string> */
    private static function markdownUnder(string $directory): array
    {
        $root = (string) realpath(self::ROOT);
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'md') {
                $files[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        sort($files);

        return $files;
    }

    /** @return array<string, string> path relative to src/ => contents */
    private static function sourceFiles(): array
    {
        return self::phpFiles(self::ROOT . '/src');
    }

    /** @return array<string, string> */
    private static function testFiles(): array
    {
        return self::phpFiles(self::ROOT . '/tests');
    }

    /** @return array<string, string> */
    private static function phpFiles(string $directory): array
    {
        $files = [];
        $root = (string) realpath($directory);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }

        ksort($files);
        self::assertNotEmpty($files);

        return $files;
    }

    /** @return ReflectionClass<object> */
    private static function reflect(string $relative): ReflectionClass
    {
        $name = self::SOURCE_NAMESPACE . str_replace('/', '\\', substr($relative, 0, -4));
        self::assertTrue(class_exists($name) || interface_exists($name) || enum_exists($name), $name);

        return new ReflectionClass($name);
    }

    private static function namedTypeDeclarations(string $code): int
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($code), static fn(PhpToken $token): bool => !$token->isIgnorable()));
        $count = 0;

        foreach ($tokens as $index => $token) {
            $declares = $token->is([T_CLASS, T_INTERFACE, T_ENUM, T_TRAIT]);
            $previous = $tokens[$index - 1] ?? null;
            $next = $tokens[$index + 1] ?? null;

            if ($declares && $previous?->is([T_DOUBLE_COLON, T_NEW]) !== true && $next?->is(T_STRING) === true) {
                ++$count;
            }
        }

        return $count;
    }

    private static function countTokens(string $code, int $kind): int
    {
        return count(array_filter(PhpToken::tokenize($code), static fn(PhpToken $token): bool => $token->is($kind)));
    }
}
