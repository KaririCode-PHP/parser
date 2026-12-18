<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Integration;

use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NoDiscardNamespaceTest extends TestCase
{
    /** @return array<string, array{string, int, int}> */
    public static function cases(): array
    {
        return [
            'namespace local and relative calls' => ['namespace App; #[\NoDiscard] function f(): int { return 1; } f(); namespace\f(); \App\F();', 3, 0],
            'forward call' => ['namespace App; f(); #[\NoDiscard] function f(): int { return 1; }', 1, 0],
            'attribute alias' => ['namespace App; use \NoDiscard as MustUse; #[MustUse] function f(): int { return 1; } f();', 1, 0],
            'attribute alias invalid declaration' => ['namespace App; use NoDiscard as MustUse; #[MustUse] function f(): void {}', 0, 1],
            'namespaced custom attribute' => ['namespace App; #[NoDiscard] function f(): void {} f();', 0, 0],
            'shadowed builtin attribute' => ['use Vendor\NoDiscard; #[NoDiscard] function f(): void {} f();', 0, 0],
            'unrelated imports do not disable checks' => ['use Vendor\Other; #[NoDiscard] function f(): int { return 1; } f();', 1, 0],
            'function alias across namespaces' => ['namespace Lib; #[\NoDiscard] function f(): int { return 1; } namespace App; use function Lib\f as run; RUN();', 1, 0],
            'qualified namespace alias' => ['namespace Lib; #[\NoDiscard] function f(): int { return 1; } namespace App; use Lib as L; L\f();', 1, 0],
            'group function imports' => ['namespace Lib; #[\NoDiscard] function f(): int { return 1; } namespace App; use Lib\{function f as run, Other}; run();', 1, 0],
            'import order' => ['namespace Lib; #[\NoDiscard] function f(): int { return 1; } namespace App; run(); use function Lib\f as run; run();', 1, 0],
            'attribute order' => ['namespace App; #[Mark] function a(): void {} use NoDiscard as Mark; #[Mark] function b(): void {}', 0, 1],
            'namespace isolation' => ['namespace A { use NoDiscard as Mark; #[Mark] function f(): int { return 1; } f(); } namespace B { #[Mark] function f(): void {} f(); \A\f(); }', 2, 0],
            'separate blocks with same namespace' => ['namespace A { use NoDiscard as Mark; #[Mark] function f(): int { return 1; } } namespace A { #[Mark] function g(): void {} f(); g(); }', 1, 0],
            'runtime fallback not inferred' => ['namespace { #[\NoDiscard] function f(): int { return 1; } } namespace App { f(); \f(); }', 1, 0],
            'separate import categories' => ['namespace App; use function Vendor\NoDiscard; #[NoDiscard] function f(): void {}', 0, 0],
            'class alias does not resolve unqualified function' => ['namespace Lib; #[\NoDiscard] function f(): int { return 1; } namespace App; use Lib\f as run; run();', 0, 0],
            'conditional declaration not indexed' => ['namespace App; if ($flag) { #[\NoDiscard] function f(): int { return 1; } } f();', 0, 0],
            'explicit consumption and callable' => ['namespace App; use NoDiscard as Mark; #[Mark] function f(): int { return 1; } $x = f(); (void) f(); f(...); echo f(); f();', 1, 0],
        ];
    }

    #[DataProvider('cases')]
    #[Test]
    public function namespaceAwareNoDiscard(string $body, int $warnings, int $errors): void
    {
        $result = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse('<?php ' . $body);
        $all = $result->diagnostics->all();
        self::assertCount($warnings, array_filter($all, static fn(Diagnostic $d): bool => $d->code === DiagnosticCode::DISCARDED_RETURN_VALUE), $body);
        self::assertCount($errors, array_filter($all, static fn(Diagnostic $d): bool => $d->code === DiagnosticCode::INVALID_NO_DISCARD), $body);
        self::assertCount($errors, $result->diagnostics->errors(), $body);
    }
}
