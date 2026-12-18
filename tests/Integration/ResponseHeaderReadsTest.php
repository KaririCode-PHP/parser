<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── The reads of $http_response_header (ADR-016 amendment) ───────────
//
// deprecation-cases.php holds the sources every target compiles. Here:
// those only PHP 8.6 parses, partial applications, recorded from Zend
// 8.6.0; and the divergences the amendment lists, pinned.

final class ResponseHeaderReadsTest extends TestCase
{
    private const string MESSAGE = 'The predefined locally scoped $http_response_header variable is deprecated, call http_get_last_response_headers() instead';

    /** @return array<string, array{string, int}> a source, and how many deprecations Zend 8.6.0 raises linting it */
    public static function partialApplications(): array
    {
        return [
            'argument' => ['f($http_response_header, ?);', 1],
            'dimension argument' => ['f($http_response_header[0], ?);', 0],
            'by-reference argument' => ['preg_match("/a/", "a", $http_response_header, ?); echo $http_response_header;', 0],
            'method argument' => ['$o->m($http_response_header, ?);', 1],
            'static method argument' => ['C::m($http_response_header, ?);', 1],
            'method object' => ['$http_response_header->m(?);', 1],
            'function declared earlier' => ['function g(&$x, $y) {} g($http_response_header, ?); echo $http_response_header;', 0],
        ];
    }

    #[DataProvider('partialApplications')]
    #[Test]
    public function aPartialApplicationSendsItsArgumentsAsACall(string $body, int $raised): void
    {
        self::assertSame(\array_fill(start_index: 0, count: $raised, value: self::MESSAGE), self::deprecations(body: $body, target: PhpVersion::Php86));
    }

    #[Test]
    public function onlyPhp85AndLaterTargetsRaiseIt(): void
    {
        self::assertSame([], self::deprecations(body: 'echo $http_response_header;', target: PhpVersion::Php84));
        self::assertSame([self::MESSAGE], self::deprecations(body: 'echo $http_response_header;', target: PhpVersion::Php85));
    }

    /** Zend 8.6.0 raises one: it folds the name; the parser looks only at sources that spell it whole. */
    #[Test]
    public function aNameSplitAcrossLiteralsIsADivergence(): void
    {
        self::assertSame([], self::deprecations(body: '$x = ${"http_" . "response_header"};', target: PhpVersion::Php86));
    }

    /** Zend 8.6.0 raises none: it knows the constructor of a class bound early, and sends the argument by reference; Zend 8.5 raises both. */
    #[Test]
    public function aByReferenceConstructorArgumentIsReadAsZend85ReadsIt(): void
    {
        $body = 'class D { function __construct(&$x) {} } new D($http_response_header); echo $http_response_header;';

        self::assertSame([self::MESSAGE, self::MESSAGE], self::deprecations(body: $body, target: PhpVersion::Php86));
    }

    /** @return list<string> */
    private static function deprecations(string $body, PhpVersion $target): array
    {
        $found = [];

        foreach ((new PhpParser())->parse('<?php ' . $body, new ParseConfig(bind: false, typeCheck: false, targetVersion: $target))->diagnostics->all() as $diagnostic) {
            if ($diagnostic->severity->name === 'Warning') {
                $found[] = $diagnostic->message;
            }
        }

        return $found;
    }
}
