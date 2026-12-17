<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Core\AST\Decl\NamespaceNode;
use KaririCode\Parser\Core\AST\Expr\LiteralNode;
use KaririCode\Parser\Core\AST\Node;
use KaririCode\Parser\Core\AST\Stmt\DeclareNode;
use KaririCode\Parser\Core\AST\Stmt\HaltCompilerNode;
use KaririCode\Parser\Core\AST\Stmt\InlineHtmlNode;
use KaririCode\Parser\Core\AST\Stmt\NopNode;
use KaririCode\Parser\Core\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\TokenKind;

/**
 * Zend's rules on the structure of a script: the directives of a
 * `declare` and the placement of a namespace, checked as Zend compiles the
 * top-level statements (zend_compile_top_stmt()). PhpTypeChecker calls
 * enter() for a statement before it walks it and leave() after: a declare
 * or a namespace is checked before its body, and the code after a braced
 * namespace is refused after the statement's own errors
 * (zend_verify_namespace()).
 *
 * Preconditions: a parsed file AST, its top-level statements in order.
 * Thread-safety: one instance per tree; not shared.
 * Side effects: emits diagnostics to the bag without mutating the AST.
 * Example: $rules->enter(statement: $stmt, index: 0); ...; $rules->leave(statement: $stmt, clean: true).
 * References: SPEC-001 (9826); Zend/zend_compile.c zend_compile_declare(),
 * zend_is_first_statement(), zend_compile_namespace() and
 * zend_verify_namespace().
 *
 * @internal
 */
final class ScriptStructureRules
{
    /** The declare is the first statement as Zend counts for `encoding`: after declares only. */
    private const int FIRST_ENCODING = 1;

    /** The declare is the first statement as Zend counts for `strict_types`: after declares, and from PHP 8.5 on empty statements. */
    private const int FIRST_STRICT = 2;

    private const int NO_NAMESPACE = 0;
    private const int UNBRACED = 1;
    private const int BRACED = 2;

    /** A statement other than a declare or an empty one came before: nothing after it is first. */
    private bool $code = false;

    /** An empty statement came before, which only PHP 8.5 on lets go before strict_types. */
    private bool $nop = false;

    private int $namespaceMode = self::NO_NAMESPACE;

    public function __construct(
        private readonly PhpVersion $version,
        private readonly DiagnosticBag $bag,
    ) {}

    /** What Zend checks of the top-level statement at $index as it starts compiling it. */
    public function enter(Node $statement, int $index): void
    {
        // A closing tag where a statement starts was an empty statement (PhpParser).
        if ($statement->attribute('afterEmptyStatement') === true) {
            $this->nop = true;
        }

        if ($statement instanceof InlineHtmlNode && $index === 0 && self::isShebang($statement->content())) {
            return;
        }

        if ($statement instanceof NopNode) {
            $this->nop = true;

            return;
        }

        if ($statement instanceof DeclareNode) {
            self::checkDeclare(declare: $statement, first: $this->firstFlags(), bag: $this->bag);

            return;
        }

        if ($statement instanceof NamespaceNode) {
            $this->checkNamespace($statement);
        }

        $this->code = true;
    }

    /**
     * zend_verify_namespace() after the top-level statement: no code after a
     * braced namespace but the namespace itself, `__halt_compiler()` and an
     * empty statement. $clean: whether the statement compiled without an
     * error, since Zend stops at the first one.
     */
    public function leave(Node $statement, bool $clean): void
    {
        if ($clean && $this->namespaceMode === self::BRACED && self::isVerified($statement)) {
            self::error(bag: $this->bag, node: $statement, message: 'No code may exist outside of namespace {}');
        }
    }

    /** A declare in a block or a body: never the first statement of the script. */
    public static function checkNestedDeclare(DeclareNode $declare, DiagnosticBag $bag): void
    {
        self::checkDeclare(declare: $declare, first: 0, bag: $bag);
    }

    /** Whether Zend verifies the namespace after $statement (zend_compile_top_stmt()). */
    private static function isVerified(Node $statement): bool
    {
        return !$statement instanceof NamespaceNode && !$statement instanceof HaltCompilerNode && !$statement instanceof NopNode;
    }

    private function firstFlags(): int
    {
        if ($this->code) {
            return 0;
        }

        if (!$this->nop) {
            return self::FIRST_ENCODING | self::FIRST_STRICT;
        }

        return $this->version === PhpVersion::Php84 ? 0 : self::FIRST_STRICT;
    }

    /**
     * zend_compile_declare(): each directive in order, up to the first
     * error. A declare whose `encoding` is not a literal never compiles: the
     * parse stops at it ("Encoding must be a literal",
     * zend_handle_encoding_declaration()).
     */
    private static function checkDeclare(DeclareNode $declare, int $first, DiagnosticBag $bag): void
    {
        $directives = $declare->directives();

        foreach ($directives as $name => $value) {
            if (\strtolower($name) === 'encoding' && ConstantExpressionRules::parsedType($value) === null) {
                return;
            }
        }

        foreach ($directives as $name => $value) {
            $error = self::directiveError(name: $name, value: $value, declare: $declare, first: $first);

            if ($error !== null) {
                self::error(bag: $bag, node: $error[1], message: $error[0]);

                return;
            }
        }
    }

    /** @return array{string, Node}|null the message and the node it is about */
    private static function directiveError(string $name, Node $value, DeclareNode $declare, int $first): ?array
    {
        if (ConstantExpressionRules::parsedType($value) === null) {
            return ["declare({$name}) value must be a literal", $value];
        }

        return match (\strtolower($name)) {
            'encoding'     => ($first & self::FIRST_ENCODING) === 0 ? ['Encoding declaration pragma must be the very first statement in the script', $declare] : null,
            'strict_types' => self::strictTypesError(value: $value, declare: $declare, first: ($first & self::FIRST_STRICT) !== 0),
            default        => null,
        };
    }

    /** @return array{string, Node}|null */
    private static function strictTypesError(Node $value, DeclareNode $declare, bool $first): ?array
    {
        return match (true) {
            !$first                        => ['strict_types declaration must be the very first statement in the script', $declare],
            $declare->hasBody()            => ['strict_types declaration must not use block mode', $declare],
            !self::isStrictTypesBit($value) => ['strict_types declaration must have 0 or 1 as its value', $value],
            default                        => null,
        };
    }

    private function checkNamespace(NamespaceNode $namespace): void
    {
        $current = self::isBraced($namespace) ? self::BRACED : self::UNBRACED;

        if ($this->namespaceMode !== self::NO_NAMESPACE && $this->namespaceMode !== $current) {
            self::error(
                bag: $this->bag,
                node: $namespace,
                message: 'Cannot mix bracketed namespace declarations with unbracketed namespace declarations',
            );

            return;
        }

        if ($this->namespaceMode === self::NO_NAMESPACE && $this->code) {
            self::error(
                bag: $this->bag,
                node: $namespace,
                message: 'Namespace declaration statement has to be the very first statement or after any declare call in the script',
            );
        }

        $this->namespaceMode = $current;
    }

    private static function isStrictTypesBit(Node $value): bool
    {
        if (!$value instanceof LiteralNode || $value->literalKind() !== TokenKind::LiteralInteger) {
            return false;
        }
        $parsed = self::parseInteger($value->value());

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
