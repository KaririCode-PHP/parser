<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic;

use KaririCode\Parser\AST\Decl\NamespaceNode;
use KaririCode\Parser\AST\Expr\LiteralNode;
use KaririCode\Parser\AST\Node;
use KaririCode\Parser\AST\Stmt\DeclareNode;
use KaririCode\Parser\AST\Stmt\HaltCompilerNode;
use KaririCode\Parser\AST\Stmt\InlineHtmlNode;
use KaririCode\Parser\AST\Stmt\NopNode;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Parser\ResourceBudget;

/**
 * Checks Zend top-level script structure rules for declare(strict_types) and namespace placement.
 *
 * Preconditions: a parsed file AST root.
 * Thread-safety: stateless.
 * Side effects: emits diagnostics to the bag without mutating the AST.
 * Example: ScriptStructureRules::checkRoot(ast: $ast, version: PhpVersion::Php84, bag: $bag).
 * References: SPEC-001 (9826); Zend/zend_compile.c zend_compile_declare() and zend_compile_namespace().
 *
 * @internal
 */
final class ScriptStructureRules
{
    public static function checkRoot(Node $ast, PhpVersion $version, DiagnosticBag $bag, ?ResourceBudget $budget = null): void
    {
        $statements = $ast->children();
        $strictBlocked = false;
        $namespaceBlocked = false;
        $namespaceMode = 0;

        foreach ($statements as $index => $stmt) {
            $budget?->checkpoint($stmt->span());
            if ($stmt instanceof InlineHtmlNode && $index === 0 && self::isShebang($stmt->content())) {
                continue;
            }
            if ($stmt instanceof NopNode) {
                $strictBlocked = $strictBlocked || $version === PhpVersion::Php84;
                continue;
            }
            if ($stmt instanceof DeclareNode) {
                self::checkTopLevelDeclare(declare: $stmt, blocked: $strictBlocked, namespaceMode: $namespaceMode, bag: $bag);
                continue;
            }
            if ($stmt instanceof NamespaceNode) {
                $namespaceMode = self::checkNamespace(
                    namespace: $stmt,
                    blocked: $namespaceBlocked,
                    mode: $namespaceMode,
                    bag: $bag,
                );
                $strictBlocked = true;
                continue;
            }
            if (self::outsideBracedNamespace(stmt: $stmt, mode: $namespaceMode)) {
                self::error(bag: $bag, node: $stmt, message: 'No code may exist outside of namespace {}');
            }
            $strictBlocked = true;
            $namespaceBlocked = true;
        }
    }

    /** Zend accepts the outermost halt statement after bracketed namespaces. */
    private static function outsideBracedNamespace(Node $stmt, int $mode): bool
    {
        return $mode === 2 && !$stmt instanceof HaltCompilerNode;
    }

    public static function checkNestedDeclare(DeclareNode $declare, DiagnosticBag $bag): void
    {
        if (self::strictTypesValue($declare) !== null) {
            self::checkDeclare(declare: $declare, blocked: true, bag: $bag);
        }
    }

    private static function checkTopLevelDeclare(DeclareNode $declare, bool $blocked, int $namespaceMode, DiagnosticBag $bag): void
    {
        if ($namespaceMode === 2 && self::strictTypesValue($declare) === null) {
            self::error(bag: $bag, node: $declare, message: 'No code may exist outside of namespace {}');

            return;
        }
        self::checkDeclare(declare: $declare, blocked: $blocked, bag: $bag);
    }

    private static function checkDeclare(DeclareNode $declare, bool $blocked, DiagnosticBag $bag): void
    {
        $value = self::strictTypesValue($declare);
        if ($value === null) {
            return;
        }
        if ($declare->hasBody()) {
            self::error(bag: $bag, node: $declare, message: 'strict_types declaration must not use block mode');

            return;
        }
        if ($blocked) {
            self::error(bag: $bag, node: $declare, message: 'strict_types declaration must be the very first statement in the script');

            return;
        }
        if (!$value instanceof LiteralNode) {
            self::error(bag: $bag, node: $value, message: 'declare(strict_types) value must be a literal');

            return;
        }
        if (!self::isStrictTypesBit($value)) {
            self::error(bag: $bag, node: $value, message: 'strict_types declaration must have 0 or 1 as its value');
        }
    }

    private static function checkNamespace(NamespaceNode $namespace, bool $blocked, int $mode, DiagnosticBag $bag): int
    {
        $current = self::isBraced($namespace) ? 2 : 1;
        if ($mode !== 0 && $mode !== $current) {
            self::error(
                bag: $bag,
                node: $namespace,
                message: 'Cannot mix bracketed namespace declarations with unbracketed namespace declarations',
            );

            return $mode;
        }
        if ($mode === 0 && $blocked) {
            self::error(
                bag: $bag,
                node: $namespace,
                message: 'Namespace declaration statement has to be the very first statement or after any declare call in the script',
            );
        }

        return $current;
    }

    private static function strictTypesValue(DeclareNode $declare): ?Node
    {
        foreach ($declare->directives() as $name => $value) {
            if (strtolower($name) === 'strict_types') {
                return $value;
            }
        }

        return null;
    }

    private static function isStrictTypesBit(LiteralNode $literal): bool
    {
        if ($literal->literalKind() !== TokenKind::LiteralInteger) {
            return false;
        }
        $parsed = self::parseInteger($literal->value());

        return $parsed === 0 || $parsed === 1;
    }

    public static function parseInteger(string $raw): ?int
    {
        $value = IntegerLiteralValue::parse($raw);

        return \is_int($value) ? $value : null;
    }

    private static function isBraced(NamespaceNode $namespace): bool
    {
        return $namespace->attribute('bracedNamespace') === true || $namespace->statements() !== [];
    }

    private static function isShebang(string $content): bool
    {
        return preg_match('/\A#![^\r\n]*(?:\r\n|\n)\z/', $content) === 1;
    }

    private static function error(DiagnosticBag $bag, Node $node, string $message): void
    {
        $bag->error(
            code: DiagnosticCode::INVALID_SCRIPT_STRUCTURE,
            pass: PassKind::TypeCheck,
            message: $message,
            span: $node->span(),
        );
    }
}
