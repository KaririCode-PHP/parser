<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Diagnostic;

// ── Diagnostic Code Constants ────────────────────────────────────────
//
// SPEC-001 §4. All codes in range 9500–9999, unique per diagnostic.
// Each constant is the stable, language-neutral identifier.

/**
 * The codes of the diagnostics, one hundred per pass in block 9500–9999:
 * lexer, syntax, binder, type checker, then grammar and plugins.
 *
 * Preconditions: a code is stable API: it is never renumbered or reused; a
 * code no pass emits yet keeps its meaning (SPEC-001 §4.7).
 *
 * Thread-safety: constants only.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Diagnostic\DiagnosticCode;
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $result = (new PhpParser())->parse('<?php $total = 1 $tax = 2;');
 * $codes = array_column($result->diagnostics->errors(), 'code');
 *
 * assert(in_array(DiagnosticCode::MISSING_SEMICOLON, $codes, true));
 * assert(in_array(DiagnosticCode::MISSING_SEMICOLON, DiagnosticCode::all(), true));
 * ```
 *
 * References: SPEC-001, ADR-011. ARFA 1.3 P5: stable, machine-readable
 * codes.
 *
 * @api
 */
final class DiagnosticCode
{
    private function __construct() {}

    // ── Lexer (9500–9599) ────────────────────────────────────────────────
    public const int UNTERMINATED_STRING       = 9501;
    public const int UNTERMINATED_HEREDOC      = 9502;
    public const int INVALID_CHARACTER         = 9503;
    public const int UNTERMINATED_BLOCK_COMMENT = 9504;
    public const int INVALID_ESCAPE_SEQUENCE   = 9505;
    public const int NON_BREAKING_SPACE        = 9506;
    public const int INVALID_UNICODE_ESCAPE    = 9507;
    public const int INVALID_HEREDOC_INDENTATION = 9508;
    public const int INVALID_NUMERIC_LITERAL   = 9509;
    public const int INVALID_HEREDOC_LABEL     = 9550;

    // ── Parser / Syntax (9600–9699) ──────────────────────────────────────
    public const int CPCT_REPAIR               = 9600;
    public const int UNEXPECTED_TOKEN          = 9601;
    public const int UNEXPECTED_EOF            = 9602;
    public const int CASCADE_SUPPRESSED        = 9603;
    public const int MISSING_SEMICOLON         = 9610;
    public const int UNEXPECTED_DELIMITER      = 9611;
    public const int TERNARY_CHAIN             = 9620;
    public const int INSTANCEOF_CHAIN          = 9621;
    public const int NON_ASSOCIATIVE_CHAIN     = 9622;
    public const int EMPTY_ARRAY_ELEMENT       = 9623;
    public const int INVALID_ASSIGNMENT_TARGET = 9624;
    public const int NESTING_TOO_DEEP          = 9625;
    public const int RESOURCE_LIMIT_EXCEEDED   = 9626;
    public const int DEPRECATED_SYNTAX         = 9630;
    public const int UNSUPPORTED_LANGUAGE_FEATURE = 9631;
    public const int INVALID_ATTRIBUTE_PLACEMENT = 9632;
    public const int INVALID_HOOK_MODIFIER     = 9633;
    public const int INVALID_MODIFIER          = 9634;

    // ── Binder / Name resolution (9700–9799) ─────────────────────────────
    public const int UNDEFINED_SYMBOL          = 9700;
    public const int DUPLICATE_DECLARATION     = 9701;
    public const int IMPORT_CONFLICT           = 9702;
    public const int UNUSED_IMPORT             = 9710;
    public const int THIS_OUTSIDE_INSTANCE     = 9720;
    public const int SELF_OUTSIDE_CLASS        = 9721;

    // ── TypeChecker (9800–9899) ──────────────────────────────────────────
    public const int TYPE_MISMATCH             = 9800;
    public const int GET_BY_REF_WITH_SET       = 9810;
    public const int READONLY_WITH_HOOK        = 9811;
    public const int SET_PARAM_NOT_CONTRAVARIANT = 9812;
    public const int MAGIC_PROPERTY_OUTSIDE    = 9813;
    public const int ABSTRACT_HOOK_IN_CONCRETE = 9814;
    public const int INVALID_CONSTANT_EXPRESSION = 9815;
    public const int INVALID_FINAL_PROMOTION = 9816;
    public const int INVALID_NO_DISCARD = 9817;
    public const int DISCARDED_RETURN_VALUE = 9818;
    public const int INCOMPATIBLE_INHERITANCE = 9819;
    public const int DEPRECATED_DYNAMIC_PROPERTY = 9820;
    public const int INVALID_ENUM_MEMBER = 9821;
    public const int INVALID_PARAMETER_NAME = 9822;
    public const int INVALID_ARGUMENT_ORDER = 9823;
    public const int INVALID_DECLARATION_TYPE = 9824;
    public const int INVALID_NEVER_RETURN = 9825;
    public const int INVALID_SCRIPT_STRUCTURE = 9826;
    public const int INVALID_CONTROL_FLOW = 9827;
    public const int INVALID_MEMBER_MODIFIER = 9828;
    public const int INVALID_ATTRIBUTE_TARGET = 9829;
    public const int INVALID_PROPERTY_HOOK = 9830;
    public const int INVALID_CLASS_NAME = 9831;

    // ── Grammar / Plugin (9900–9999) ─────────────────────────────────────
    public const int GRAMMAR_DUPLICATE_ID      = 9900;
    public const int UNREACHABLE_STATEMENT     = 9901;
    public const int GRAMMAR_CONFLICT          = 9902;

    /** @return list<int> */
    public static function all(): array
    {
        $reflection = new \ReflectionClass(self::class);

        return array_values(array_filter($reflection->getConstants(), 'is_int'));
    }
}
