<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Core\Parser\BuiltinReferenceParameters;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── By-reference parameters of internal functions ────────────────────
//
// The data comes from the php-src stubs of 8.4.28, 8.5.13 and 8.6.0
// (tools/quality/reference-parameters.php). The PHP that runs the tests
// must agree on every function of php-src it has: the same parameters,
// taken by reference or not, up to those a later version appends.

final class BuiltinReferenceParametersTest extends TestCase
{
    /** The extensions of php-src 8.6.0 (ext/), and Core: those of other origins have no stub there. */
    private const array PHP_SRC = [
        'core', 'bcmath', 'bz2', 'calendar', 'com_dotnet', 'ctype', 'curl', 'date', 'dba', 'dom', 'enchant', 'exif', 'ffi',
        'fileinfo', 'filter', 'ftp', 'gd', 'gettext', 'gmp', 'hash', 'iconv', 'imap', 'intl', 'json', 'ldap', 'lexbor',
        'libxml', 'mbstring', 'mysqli', 'mysqlnd', 'odbc', 'zend opcache', 'openssl', 'pcntl', 'pcre', 'pdo', 'pgsql', 'phar',
        'posix', 'random', 'readline', 'reflection', 'session', 'shmop', 'simplexml', 'snmp', 'soap', 'sockets', 'sodium',
        'spl', 'sqlite3', 'standard', 'sysvmsg', 'sysvsem', 'sysvshm', 'tidy', 'tokenizer', 'uri', 'xml', 'xmlreader',
        'xmlwriter', 'xsl', 'zip', 'zlib',
    ];

    #[Test]
    public function theRunningPhpTakesTheSameParametersByReference(): void
    {
        $checked = 0;

        foreach (\get_defined_functions()['internal'] as $function) {
            if (!\in_array(needle: \strtolower((string) (new \ReflectionFunction($function))->getExtensionName()), haystack: self::PHP_SRC, strict: true)) {
                continue;
            }

            $running  = self::parameters($function);
            $recorded = BuiltinReferenceParameters::FUNCTIONS[\strtolower($function)] ?? [];

            if ($recorded === [] && !self::takesAReference($running)) {
                continue;
            }

            self::assertSame($running, \array_slice(array: $recorded, offset: 0, length: \count($running)), $function);
            ++$checked;
        }

        self::assertGreaterThan(50, $checked, 'the core extensions take references');
    }

    #[Test]
    public function everyRecordedFunctionTakesAReference(): void
    {
        foreach (BuiltinReferenceParameters::FUNCTIONS as $function => $parameters) {
            self::assertTrue(self::takesAReference($parameters), $function);
            self::assertSame(\strtolower($function), $function);
        }
    }

    /** @return list<string> */
    private static function parameters(string $function): array
    {
        $parameters = [];

        foreach ((new \ReflectionFunction($function))->getParameters() as $parameter) {
            $parameters[] = ($parameter->isPassedByReference() ? '&' : '') . ($parameter->isVariadic() ? '...' : '') . $parameter->getName();
        }

        return $parameters;
    }

    /** @param list<string> $parameters */
    private static function takesAReference(array $parameters): bool
    {
        foreach ($parameters as $parameter) {
            if (\str_starts_with($parameter, '&')) {
                return true;
            }
        }

        return false;
    }
}
