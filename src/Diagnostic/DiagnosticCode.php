<?php

declare(strict_types=1);

namespace KaririCode\Parser\Diagnostic;

// ── Diagnostic Code Constants ────────────────────────────────────────
//
// SPEC-001 §4. All codes in range 9000–9999, unique per diagnostic.
// Each constant is the stable, language-neutral identifier.

final class DiagnosticCode
{
    private function __construct() {}

    // ── Lexer (9000–9099) ────────────────────────────────────────────────
    public const int UNTERMINATED_STRING       = 9001;
    public const int UNTERMINATED_HEREDOC      = 9002;
    public const int INVALID_CHARACTER         = 9003;
    public const int UNTERMINATED_BLOCK_COMMENT = 9004;
    public const int INVALID_ESCAPE_SEQUENCE   = 9005;
    public const int NON_BREAKING_SPACE        = 9006;
    public const int INVALID_HEREDOC_LABEL     = 9050;

    // ── Parser / Syntax (9100–9199) ──────────────────────────────────────
    public const int CPCT_REPAIR               = 9100;
    public const int UNEXPECTED_TOKEN          = 9101;
    public const int UNEXPECTED_EOF            = 9102;
    public const int CASCADE_SUPPRESSED        = 9103;
    public const int MISSING_SEMICOLON         = 9110;
    public const int UNEXPECTED_DELIMITER      = 9111;
    public const int TERNARY_CHAIN             = 9120;
    public const int INSTANCEOF_CHAIN          = 9121;
    public const int NON_ASSOCIATIVE_CHAIN     = 9122;
    public const int EMPTY_ARRAY_ELEMENT       = 9123;
    public const int INVALID_ASSIGNMENT_TARGET = 9124;
    public const int DEPRECATED_SYNTAX         = 9130;

    // ── Binder / Name resolution (9200–9299) ─────────────────────────────
    public const int UNDEFINED_SYMBOL          = 9200;
    public const int DUPLICATE_DECLARATION     = 9201;
    public const int IMPORT_CONFLICT           = 9202;
    public const int UNUSED_IMPORT             = 9210;
    public const int THIS_OUTSIDE_INSTANCE     = 9220;
    public const int SELF_OUTSIDE_CLASS        = 9221;

    // ── TypeChecker (9300–9399) ──────────────────────────────────────────
    public const int TYPE_MISMATCH             = 9300;
    public const int GET_BY_REF_WITH_SET       = 9310;
    public const int READONLY_WITH_HOOK        = 9311;
    public const int SET_PARAM_NOT_CONTRAVARIANT = 9312;
    public const int MAGIC_PROPERTY_OUTSIDE    = 9313;
    public const int ABSTRACT_HOOK_IN_CONCRETE = 9314;
    public const int DEPRECATED_DYNAMIC_PROPERTY = 9320;

    // ── Grammar / Plugin (9400–9499) ─────────────────────────────────────
    public const int GRAMMAR_DUPLICATE_ID      = 9400;
    public const int UNREACHABLE_STATEMENT     = 9401;
    public const int GRAMMAR_CONFLICT          = 9402;

    /** @return list<int> */
    public static function all(): array
    {
        $reflection = new \ReflectionClass(self::class);

        return array_values(array_filter($reflection->getConstants(), 'is_int'));
    }
}
