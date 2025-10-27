<?php

declare(strict_types=1);

namespace KaririCode\Parser\Lexer;

/**
 * Enumeration of all PHP token types.
 *
 * TokenType provides a type-safe enumeration of every possible token in PHP 8.4+.
 * This enum maps directly to PHP's native token constants but adds:
 * - Type safety: No invalid token types possible
 * - Exhaustive matching: IDE + static analyzers can verify completeness
 * - Categorization: Tokens grouped by purpose
 * - Metadata: isKeyword(), isOperator(), etc.
 *
 * Advantages over nikic/php-parser:
 * - Uses PHP 8.1+ enums (vs integer constants)
 * - Type-safe throughout the system
 * - No magic numbers
 * - IDE autocomplete for all tokens
 *
 * Token Categories:
 * - Keywords: function, class, if, etc.
 * - Operators: +, -, ==, ===, etc.
 * - Literals: strings, numbers, booleans
 * - Identifiers: variable names, function names
 * - Symbols: (, ), {, }, [, ]
 * - Whitespace: spaces, tabs, newlines
 * - Comments: //, /* *\/, /** *\/
 *
 * @example Token Type Checking
 * ```php
 * if ($token->type() === TokenType::T_FUNCTION) {
 *     echo "Found function declaration";
 * }
 * ```
 *
 * @example Category Checking
 * ```php
 * if ($token->type()->isKeyword()) {
 *     echo "This is a reserved keyword";
 * }
 * ```
 * @package KaririCode\Parser\Lexer
 * @author  Walmir Silva <walmir.silva@kariricode.org>
 * @link    https://kariricode.org/parser
 * @since   1.0.0
 */
enum TokenType: string
{
    // ========================================
    // PHP Opening/Closing Tags
    // ========================================
    case T_OPEN_TAG = 'T_OPEN_TAG';                     // <?php
    case T_OPEN_TAG_WITH_ECHO = 'T_OPEN_TAG_WITH_ECHO'; // <?=
    case T_CLOSE_TAG = 'T_CLOSE_TAG';                   // ?\>

        // ========================================
        // Keywords - Control Flow
        // ========================================
    case T_IF = 'T_IF';                       // if
    case T_ELSE = 'T_ELSE';                   // else
    case T_ELSEIF = 'T_ELSEIF';              // elseif
    case T_ENDIF = 'T_ENDIF';                 // endif
    case T_SWITCH = 'T_SWITCH';               // switch
    case T_CASE = 'T_CASE';                   // case
    case T_DEFAULT = 'T_DEFAULT';             // default
    case T_ENDSWITCH = 'T_ENDSWITCH';         // endswitch
    case T_MATCH = 'T_MATCH';                 // match (PHP 8.0+)

        // ========================================
        // Keywords - Loops
        // ========================================
    case T_FOR = 'T_FOR';                     // for
    case T_ENDFOR = 'T_ENDFOR';               // endfor
    case T_FOREACH = 'T_FOREACH';             // foreach
    case T_ENDFOREACH = 'T_ENDFOREACH';       // endforeach
    case T_WHILE = 'T_WHILE';                 // while
    case T_ENDWHILE = 'T_ENDWHILE';           // endwhile
    case T_DO = 'T_DO';                       // do
    case T_BREAK = 'T_BREAK';                 // break
    case T_CONTINUE = 'T_CONTINUE';           // continue

        // ========================================
        // Keywords - Functions/Classes
        // ========================================
    case T_FUNCTION = 'T_FUNCTION';           // function
    case T_FN = 'T_FN';                       // fn (PHP 7.4+)
    case T_CLASS = 'T_CLASS';                 // class
    case T_INTERFACE = 'T_INTERFACE';         // interface
    case T_TRAIT = 'T_TRAIT';                 // trait
    case T_ENUM = 'T_ENUM';                   // enum (PHP 8.1+)
    case T_EXTENDS = 'T_EXTENDS';             // extends
    case T_IMPLEMENTS = 'T_IMPLEMENTS';       // implements
    case T_ABSTRACT = 'T_ABSTRACT';           // abstract
    case T_FINAL = 'T_FINAL';                 // final
    case T_READONLY = 'T_READONLY';           // readonly (PHP 8.1+)

        // ========================================
        // Keywords - Visibility
        // ========================================
    case T_PUBLIC = 'T_PUBLIC';               // public
    case T_PROTECTED = 'T_PROTECTED';         // protected
    case T_PRIVATE = 'T_PRIVATE';             // private
    case T_PRIVATE_SET = 'T_PRIVATE_SET';     // private(set) (PHP 8.4+)
    case T_PROTECTED_SET = 'T_PROTECTED_SET'; // protected(set) (PHP 8.4+)

        // ========================================
        // Keywords - Static/Const
        // ========================================
    case T_STATIC = 'T_STATIC';               // static
    case T_CONST = 'T_CONST';                 // const
    case T_VAR = 'T_VAR';                     // var

        // ========================================
        // Keywords - Namespace/Use
        // ========================================
    case T_NAMESPACE = 'T_NAMESPACE';         // namespace
    case T_USE = 'T_USE';                     // use
    case T_AS = 'T_AS';                       // as
    case T_INSTEADOF = 'T_INSTEADOF';         // insteadof

        // ========================================
        // Keywords - Return/Throw
        // ========================================
    case T_RETURN = 'T_RETURN';               // return
    case T_THROW = 'T_THROW';                 // throw
    case T_TRY = 'T_TRY';                     // try
    case T_CATCH = 'T_CATCH';                 // catch
    case T_FINALLY = 'T_FINALLY';             // finally

        // ========================================
        // Keywords - Boolean/Null
        // ========================================
    case T_TRUE = 'T_TRUE';                   // true
    case T_FALSE = 'T_FALSE';                 // false
    case T_NULL = 'T_NULL';                   // null

        // ========================================
        // Keywords - Type Declarations
        // ========================================
    case T_STRING_TYPE = 'T_STRING_TYPE';     // string
    case T_INT_TYPE = 'T_INT_TYPE';           // int
    case T_FLOAT_TYPE = 'T_FLOAT_TYPE';       // float
    case T_BOOL_TYPE = 'T_BOOL_TYPE';         // bool
    case T_ARRAY_TYPE = 'T_ARRAY_TYPE';       // array
    case T_OBJECT_TYPE = 'T_OBJECT_TYPE';     // object
    case T_CALLABLE_TYPE = 'T_CALLABLE_TYPE'; // callable
    case T_ITERABLE_TYPE = 'T_ITERABLE_TYPE'; // iterable
    case T_VOID_TYPE = 'T_VOID_TYPE';         // void
    case T_MIXED_TYPE = 'T_MIXED_TYPE';       // mixed (PHP 8.0+)
    case T_NEVER_TYPE = 'T_NEVER_TYPE';       // never (PHP 8.1+)

        // ========================================
        // Keywords - Other
        // ========================================
    case T_NEW = 'T_NEW';                     // new
    case T_CLONE = 'T_CLONE';                 // clone
    case T_ECHO = 'T_ECHO';                   // echo
    case T_PRINT = 'T_PRINT';                 // print
    case T_EXIT = 'T_EXIT';                   // exit/die
    case T_DECLARE = 'T_DECLARE';             // declare
    case T_REQUIRE = 'T_REQUIRE';             // require
    case T_REQUIRE_ONCE = 'T_REQUIRE_ONCE';   // require_once
    case T_INCLUDE = 'T_INCLUDE';             // include
    case T_INCLUDE_ONCE = 'T_INCLUDE_ONCE';   // include_once
    case T_EVAL = 'T_EVAL';                   // eval
    case T_ISSET = 'T_ISSET';                 // isset
    case T_EMPTY = 'T_EMPTY';                 // empty
    case T_UNSET = 'T_UNSET';                 // unset
    case T_LIST = 'T_LIST';                   // list
    case T_GLOBAL = 'T_GLOBAL';               // global
    case T_YIELD = 'T_YIELD';                 // yield
    case T_YIELD_FROM = 'T_YIELD_FROM';       // yield from

        // ========================================
        // Operators - Arithmetic
        // ========================================
    case T_PLUS = 'T_PLUS';                   // +
    case T_MINUS = 'T_MINUS';                 // -
    case T_MUL = 'T_MUL';                     // *
    case T_DIV = 'T_DIV';                     // /
    case T_MOD = 'T_MOD';                     // %
    case T_POW = 'T_POW';                     // ** (PHP 5.6+)
    case T_INC = 'T_INC';                     // ++
    case T_DEC = 'T_DEC';                     // --

        // ========================================
        // Operators - Assignment
        // ========================================
    case T_EQUAL = 'T_EQUAL';                 // =
    case T_PLUS_EQUAL = 'T_PLUS_EQUAL';       // +=
    case T_MINUS_EQUAL = 'T_MINUS_EQUAL';     // -=
    case T_MUL_EQUAL = 'T_MUL_EQUAL';         // *=
    case T_DIV_EQUAL = 'T_DIV_EQUAL';         // /=
    case T_MOD_EQUAL = 'T_MOD_EQUAL';         // %=
    case T_POW_EQUAL = 'T_POW_EQUAL';         // **=
    case T_CONCAT_EQUAL = 'T_CONCAT_EQUAL';   // .=
    case T_AND_EQUAL = 'T_AND_EQUAL';         // &=
    case T_OR_EQUAL = 'T_OR_EQUAL';           // |=
    case T_XOR_EQUAL = 'T_XOR_EQUAL';         // ^=
    case T_SL_EQUAL = 'T_SL_EQUAL';           // <<=
    case T_SR_EQUAL = 'T_SR_EQUAL';           // >>=
    case T_COALESCE_EQUAL = 'T_COALESCE_EQUAL'; // ??=

        // ========================================
        // Operators - Comparison
        // ========================================
    case T_IS_EQUAL = 'T_IS_EQUAL';           // ==
    case T_IS_IDENTICAL = 'T_IS_IDENTICAL';   // ===
    case T_IS_NOT_EQUAL = 'T_IS_NOT_EQUAL';   // !=
    case T_IS_NOT_IDENTICAL = 'T_IS_NOT_IDENTICAL'; // !==
    case T_IS_SMALLER = 'T_IS_SMALLER';       // <
    case T_IS_SMALLER_OR_EQUAL = 'T_IS_SMALLER_OR_EQUAL'; // <=
    case T_IS_GREATER = 'T_IS_GREATER';       // >
    case T_IS_GREATER_OR_EQUAL = 'T_IS_GREATER_OR_EQUAL'; // >=
    case T_SPACESHIP = 'T_SPACESHIP';         // <=> (PHP 7.0+)

        // ========================================
        // Operators - Logical
        // ========================================
    case T_BOOLEAN_AND = 'T_BOOLEAN_AND';     // &&
    case T_BOOLEAN_OR = 'T_BOOLEAN_OR';       // ||
    case T_LOGICAL_AND = 'T_LOGICAL_AND';     // and
    case T_LOGICAL_OR = 'T_LOGICAL_OR';       // or
    case T_LOGICAL_XOR = 'T_LOGICAL_XOR';     // xor
    case T_BOOLEAN_NOT = 'T_BOOLEAN_NOT';     // !

        // ========================================
        // Operators - Bitwise
        // ========================================
    case T_AMPERSAND = 'T_AMPERSAND';         // &
    case T_PIPE = 'T_PIPE';                   // |
    case T_CARET = 'T_CARET';                 // ^
    case T_TILDE = 'T_TILDE';                 // ~
    case T_SL = 'T_SL';                       // <<
    case T_SR = 'T_SR';                       // >>

        // ========================================
        // Operators - Other
        // ========================================
    case T_CONCAT = 'T_CONCAT';               // .
    case T_OBJECT_OPERATOR = 'T_OBJECT_OPERATOR'; // ->
    case T_NULLSAFE_OBJECT_OPERATOR = 'T_NULLSAFE_OBJECT_OPERATOR'; // ?-> (PHP 8.0+)
    case T_DOUBLE_COLON = 'T_DOUBLE_COLON';   // ::
    case T_DOUBLE_ARROW = 'T_DOUBLE_ARROW';   // =>
    case T_QUESTION = 'T_QUESTION';           // ?
    case T_COLON = 'T_COLON';                 // :
    case T_SEMICOLON = 'T_SEMICOLON';         // ;
    case T_COMMA = 'T_COMMA';                 // ,
    case T_ELLIPSIS = 'T_ELLIPSIS';           // ...
    case T_COALESCE = 'T_COALESCE';           // ?? (PHP 7.0+)
    case T_ATTRIBUTE = 'T_ATTRIBUTE';         // #[ (PHP 8.0+)

        // ========================================
        // Symbols
        // ========================================
    case T_LPAREN = 'T_LPAREN';               // (
    case T_RPAREN = 'T_RPAREN';               // )
    case T_LBRACE = 'T_LBRACE';               // {
    case T_RBRACE = 'T_RBRACE';               // }
    case T_LBRACKET = 'T_LBRACKET';           // [
    case T_RBRACKET = 'T_RBRACKET';           // ]

        // ========================================
        // Identifiers & Variables
        // ========================================
    case T_STRING = 'T_STRING';               // Identifier (function name, class name)
    case T_VARIABLE = 'T_VARIABLE';           // $variable
    case T_NAME_FULLY_QUALIFIED = 'T_NAME_FULLY_QUALIFIED'; // \Fully\Qualified
    case T_NAME_QUALIFIED = 'T_NAME_QUALIFIED'; // Qualified\Name
    case T_NAME_RELATIVE = 'T_NAME_RELATIVE'; // namespace\Relative

        // ========================================
        // Literals
        // ========================================
    case T_LNUMBER = 'T_LNUMBER';             // 123
    case T_DNUMBER = 'T_DNUMBER';             // 123.45
    case T_CONSTANT_ENCAPSED_STRING = 'T_CONSTANT_ENCAPSED_STRING'; // "string" or 'string'
    case T_ENCAPSED_AND_WHITESPACE = 'T_ENCAPSED_AND_WHITESPACE';   // Part of "string $var"
    case T_START_HEREDOC = 'T_START_HEREDOC'; // <<<EOD
    case T_END_HEREDOC = 'T_END_HEREDOC';     // EOD
    case T_DOLLAR_OPEN_CURLY_BRACES = 'T_DOLLAR_OPEN_CURLY_BRACES'; // ${
    case T_CURLY_OPEN = 'T_CURLY_OPEN';       // {$ in strings

        // ========================================
        // Comments
        // ========================================
    case T_COMMENT = 'T_COMMENT';             // // or /* */
    case T_DOC_COMMENT = 'T_DOC_COMMENT';     // /** */

        // ========================================
        // Whitespace
        // ========================================
    case T_WHITESPACE = 'T_WHITESPACE';       // Spaces, tabs, newlines
    case T_INLINE_HTML = 'T_INLINE_HTML';     // HTML outside <?php ?\>

        // ========================================
        // Special
        // ========================================
    case T_EOF = 'T_EOF';                     // End of file marker
    case T_ERROR = 'T_ERROR';                 // Lexing error
    case T_UNKNOWN = 'T_UNKNOWN';             // Unknown token

    /**
     * Checks if this token is a PHP keyword.
     *
     * Keywords are reserved words that have special meaning in PHP.
     * Examples: function, class, if, return, etc.
     *
     * @return bool True if token is a keyword
     */
    public function isKeyword(): bool
    {
        return match ($this) {
            self::T_IF, self::T_ELSE, self::T_ELSEIF, self::T_ENDIF,
            self::T_SWITCH, self::T_CASE, self::T_DEFAULT, self::T_ENDSWITCH, self::T_MATCH,
            self::T_FOR, self::T_ENDFOR, self::T_FOREACH, self::T_ENDFOREACH,
            self::T_WHILE, self::T_ENDWHILE, self::T_DO, self::T_BREAK, self::T_CONTINUE,
            self::T_FUNCTION, self::T_FN, self::T_CLASS, self::T_INTERFACE, self::T_TRAIT, self::T_ENUM,
            self::T_EXTENDS, self::T_IMPLEMENTS, self::T_ABSTRACT, self::T_FINAL, self::T_READONLY,
            self::T_PUBLIC, self::T_PROTECTED, self::T_PRIVATE,
            self::T_STATIC, self::T_CONST, self::T_VAR,
            self::T_NAMESPACE, self::T_USE, self::T_AS, self::T_INSTEADOF,
            self::T_RETURN, self::T_THROW, self::T_TRY, self::T_CATCH, self::T_FINALLY,
            self::T_TRUE, self::T_FALSE, self::T_NULL,
            self::T_NEW, self::T_CLONE, self::T_ECHO, self::T_PRINT, self::T_EXIT,
            self::T_DECLARE, self::T_REQUIRE, self::T_REQUIRE_ONCE, self::T_INCLUDE, self::T_INCLUDE_ONCE,
            self::T_EVAL, self::T_ISSET, self::T_EMPTY, self::T_UNSET, self::T_LIST, self::T_GLOBAL,
            self::T_YIELD, self::T_YIELD_FROM => true,
            default => false,
        };
    }

    /**
     * Checks if this token is an operator.
     *
     * @return bool True if token is an operator
     */
    public function isOperator(): bool
    {
        return match ($this) {
            self::T_PLUS, self::T_MINUS, self::T_MUL, self::T_DIV, self::T_MOD, self::T_POW,
            self::T_INC, self::T_DEC,
            self::T_EQUAL, self::T_PLUS_EQUAL, self::T_MINUS_EQUAL, self::T_MUL_EQUAL,
            self::T_DIV_EQUAL, self::T_MOD_EQUAL, self::T_POW_EQUAL, self::T_CONCAT_EQUAL,
            self::T_AND_EQUAL, self::T_OR_EQUAL, self::T_XOR_EQUAL, self::T_SL_EQUAL, self::T_SR_EQUAL,
            self::T_COALESCE_EQUAL,
            self::T_IS_EQUAL, self::T_IS_IDENTICAL, self::T_IS_NOT_EQUAL, self::T_IS_NOT_IDENTICAL,
            self::T_IS_SMALLER, self::T_IS_SMALLER_OR_EQUAL, self::T_IS_GREATER, self::T_IS_GREATER_OR_EQUAL,
            self::T_SPACESHIP,
            self::T_BOOLEAN_AND, self::T_BOOLEAN_OR, self::T_LOGICAL_AND, self::T_LOGICAL_OR,
            self::T_LOGICAL_XOR, self::T_BOOLEAN_NOT,
            self::T_AMPERSAND, self::T_PIPE, self::T_CARET, self::T_TILDE, self::T_SL, self::T_SR,
            self::T_CONCAT, self::T_OBJECT_OPERATOR, self::T_NULLSAFE_OBJECT_OPERATOR,
            self::T_DOUBLE_COLON, self::T_DOUBLE_ARROW, self::T_QUESTION, self::T_COALESCE => true,
            default => false,
        };
    }

    /**
     * Checks if this token is a literal value.
     *
     * @return bool True if token is a literal
     */
    public function isLiteral(): bool
    {
        return match ($this) {
            self::T_LNUMBER, self::T_DNUMBER, self::T_CONSTANT_ENCAPSED_STRING,
            self::T_TRUE, self::T_FALSE, self::T_NULL => true,
            default => false,
        };
    }

    /**
     * Checks if this token is a comment.
     *
     * @return bool True if token is a comment
     */
    public function isComment(): bool
    {
        return match ($this) {
            self::T_COMMENT, self::T_DOC_COMMENT => true,
            default => false,
        };
    }

    /**
     * Checks if this token should be ignored during parsing.
     *
     * @return bool True if token should be skipped
     */
    public function isTrivia(): bool
    {
        return match ($this) {
            self::T_WHITESPACE, self::T_COMMENT, self::T_DOC_COMMENT => true,
            default => false,
        };
    }
}
