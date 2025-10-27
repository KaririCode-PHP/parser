<?php

declare(strict_types=1);

namespace KaririCode\Parser\Lexer;

/**
 * Complete enumeration of all PHP token types.
 *
 * TokenType provides a type-safe enumeration of every possible token in PHP 8.4+.
 * This enum maps directly to PHP's native token constants (see token_get_all()).
 *
 * Benefits over raw constants:
 * - Type safety: No invalid token types possible
 * - Exhaustive matching: IDE + static analyzers verify completeness
 * - Categorization: Tokens grouped by purpose with helper methods
 * - Metadata: isKeyword(), isOperator(), isLiteral(), etc.
 *
 * Token Categories:
 * - Keywords: Control flow, declarations, types
 * - Operators: Arithmetic, comparison, logical, bitwise, assignment
 * - Literals: Numbers, strings, boolean, null
 * - Identifiers: Variables, function/class names
 * - Symbols: Brackets, parentheses, braces
 * - Comments: Single-line, multi-line, doc blocks
 * - Whitespace: Spaces, tabs, newlines
 * - Magic Constants: __FILE__, __LINE__, etc.
 * - Special: PHP tags, inline HTML, errors
 *
 * @see https://www.php.net/manual/en/tokens.php
 * @see https://github.com/php/php-langspec
 *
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
    case T_CLOSE_TAG = 'T_CLOSE_TAG';                   // ?\> (without "\")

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
    case T_GOTO = 'T_GOTO';                   // goto (PHP 5.3+)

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
        // Keywords - Functions/Classes/OOP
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
    case T_INSTANCEOF = 'T_INSTANCEOF';       // instanceof

        // ========================================
        // Keywords - Visibility
        // ========================================
    case T_PUBLIC = 'T_PUBLIC';               // public
    case T_PROTECTED = 'T_PROTECTED';         // protected
    case T_PRIVATE = 'T_PRIVATE';             // private
    case T_PRIVATE_SET = 'T_PRIVATE_SET';     // private(set) (PHP 8.4+)
    case T_PROTECTED_SET = 'T_PROTECTED_SET'; // protected(set) (PHP 8.4+)
    case T_PUBLIC_SET = 'T_PUBLIC_SET';       // public(set) (PHP 8.4+)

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
        // Keywords - Return/Throw/Exit
        // ========================================
    case T_RETURN = 'T_RETURN';               // return
    case T_THROW = 'T_THROW';                 // throw
    case T_TRY = 'T_TRY';                     // try
    case T_CATCH = 'T_CATCH';                 // catch
    case T_FINALLY = 'T_FINALLY';             // finally
    case T_EXIT = 'T_EXIT';                   // exit/die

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
    case T_ARRAY_TYPE = 'T_ARRAY_TYPE';       // array (as type hint)
    case T_OBJECT_TYPE = 'T_OBJECT_TYPE';     // object
    case T_CALLABLE_TYPE = 'T_CALLABLE_TYPE'; // callable
    case T_ITERABLE_TYPE = 'T_ITERABLE_TYPE'; // iterable
    case T_VOID_TYPE = 'T_VOID_TYPE';         // void
    case T_MIXED_TYPE = 'T_MIXED_TYPE';       // mixed (PHP 8.0+)
    case T_NEVER_TYPE = 'T_NEVER_TYPE';       // never (PHP 8.1+)
    case T_PARENT = 'T_PARENT';               // parent
    case T_SELF = 'T_SELF';                   // self

        // ========================================
        // Keywords - Array/List
        // ========================================
    case T_ARRAY = 'T_ARRAY';                 // array (as construct)
    case T_LIST = 'T_LIST';                   // list

        // ========================================
        // Keywords - Other
        // ========================================
    case T_NEW = 'T_NEW';                     // new
    case T_CLONE = 'T_CLONE';                 // clone
    case T_ECHO = 'T_ECHO';                   // echo
    case T_PRINT = 'T_PRINT';                 // print
    case T_DECLARE = 'T_DECLARE';             // declare
    case T_ENDDECLARE = 'T_ENDDECLARE';       // enddeclare
    case T_REQUIRE = 'T_REQUIRE';             // require
    case T_REQUIRE_ONCE = 'T_REQUIRE_ONCE';   // require_once
    case T_INCLUDE = 'T_INCLUDE';             // include
    case T_INCLUDE_ONCE = 'T_INCLUDE_ONCE';   // include_once
    case T_EVAL = 'T_EVAL';                   // eval
    case T_ISSET = 'T_ISSET';                 // isset
    case T_EMPTY = 'T_EMPTY';                 // empty
    case T_UNSET = 'T_UNSET';                 // unset
    case T_GLOBAL = 'T_GLOBAL';               // global
    case T_YIELD = 'T_YIELD';                 // yield
    case T_YIELD_FROM = 'T_YIELD_FROM';       // yield from
    case T_HALT_COMPILER = 'T_HALT_COMPILER'; // __halt_compiler()

        // ========================================
        // Magic Constants
        // ========================================
    case T_CLASS_C = 'T_CLASS_C';             // __CLASS__
    case T_TRAIT_C = 'T_TRAIT_C';             // __TRAIT__
    case T_FUNC_C = 'T_FUNC_C';               // __FUNCTION__
    case T_METHOD_C = 'T_METHOD_C';           // __METHOD__
    case T_LINE = 'T_LINE';                   // __LINE__
    case T_FILE = 'T_FILE';                   // __FILE__
    case T_DIR = 'T_DIR';                     // __DIR__
    case T_NS_C = 'T_NS_C';                   // __NAMESPACE__
    case T_PROPERTY_C = 'T_PROPERTY_C';       // __PROPERTY__ (PHP 8.4+)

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
    case T_COALESCE_EQUAL = 'T_COALESCE_EQUAL'; // ??= (PHP 7.4+)

        // ========================================
        // Operators - Comparison
        // ========================================
    case T_IS_EQUAL = 'T_IS_EQUAL';           // ==
    case T_IS_IDENTICAL = 'T_IS_IDENTICAL';   // ===
    case T_IS_NOT_EQUAL = 'T_IS_NOT_EQUAL';   // !=
    case T_IS_NOT_IDENTICAL = 'T_IS_NOT_IDENTICAL'; // !==
    case T_IS_SMALLER = 'T_IS_SMALLER';       // 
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
    case T_SL = 'T_SL';                       // 
    case T_SR = 'T_SR';                       // >>

        // ========================================
        // Operators - String/Object/Array
        // ========================================
    case T_CONCAT = 'T_CONCAT';               // .
    case T_OBJECT_OPERATOR = 'T_OBJECT_OPERATOR'; // ->
    case T_NULLSAFE_OBJECT_OPERATOR = 'T_NULLSAFE_OBJECT_OPERATOR'; // ?-> (PHP 8.0+)
    case T_DOUBLE_COLON = 'T_DOUBLE_COLON';   // ::
    case T_PAAMAYIM_NEKUDOTAYIM = 'T_PAAMAYIM_NEKUDOTAYIM'; // :: (historical name)
    case T_DOUBLE_ARROW = 'T_DOUBLE_ARROW';   // =>

        // ========================================
        // Operators - Other
        // ========================================
    case T_QUESTION = 'T_QUESTION';           // ?
    case T_COLON = 'T_COLON';                 // :
    case T_SEMICOLON = 'T_SEMICOLON';         // ;
    case T_COMMA = 'T_COMMA';                 // ,
    case T_ELLIPSIS = 'T_ELLIPSIS';           // ... (PHP 5.6+)
    case T_COALESCE = 'T_COALESCE';           // ?? (PHP 7.0+)
    case T_ATTRIBUTE = 'T_ATTRIBUTE';         // #[ (PHP 8.0+)
    case T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG = 'T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG'; // &$ or &...
    case T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG = 'T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG'; // & (other contexts)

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
    case T_NAME_FULLY_QUALIFIED = 'T_NAME_FULLY_QUALIFIED'; // \Fully\Qualified (PHP 8.0+)
    case T_NAME_QUALIFIED = 'T_NAME_QUALIFIED'; // Qualified\Name (PHP 8.0+)
    case T_NAME_RELATIVE = 'T_NAME_RELATIVE'; // namespace\Relative (PHP 8.0+)
    case T_NS_SEPARATOR = 'T_NS_SEPARATOR';   // \ (namespace separator)

        // ========================================
        // Literals - Numbers
        // ========================================
    case T_LNUMBER = 'T_LNUMBER';             // 123, 0xFF, 0b1010, 0o777
    case T_DNUMBER = 'T_DNUMBER';             // 123.45, 1.2e3
    case T_NUM_STRING = 'T_NUM_STRING';       // Numeric string in double quotes

        // ========================================
        // Literals - Strings
        // ========================================
    case T_CONSTANT_ENCAPSED_STRING = 'T_CONSTANT_ENCAPSED_STRING'; // "string" or 'string'
    case T_ENCAPSED_AND_WHITESPACE = 'T_ENCAPSED_AND_WHITESPACE';   // Part of "string $var"
    case T_STRING_VARNAME = 'T_STRING_VARNAME'; // Variable name in "{$name}"
    case T_START_HEREDOC = 'T_START_HEREDOC'; // <<<EOD or <<<'EOD'
    case T_END_HEREDOC = 'T_END_HEREDOC';     // EOD
    case T_DOLLAR_OPEN_CURLY_BRACES = 'T_DOLLAR_OPEN_CURLY_BRACES'; // ${
    case T_CURLY_OPEN = 'T_CURLY_OPEN';       // {$ in strings

        // ========================================
        // Comments
        // ========================================
    case T_COMMENT = 'T_COMMENT';             // // or /* */ or #
    case T_DOC_COMMENT = 'T_DOC_COMMENT';     // /** */

        // ========================================
        // Whitespace
        // ========================================
    case T_WHITESPACE = 'T_WHITESPACE';       // Spaces, tabs, newlines
    case T_INLINE_HTML = 'T_INLINE_HTML';     // HTML outside <?php ?\> (wwithout "\") 
    case T_BAD_CHARACTER = 'T_BAD_CHARACTER'; // Invalid character

        // ========================================
        // Special
        // ========================================
    case T_EOF = 'T_EOF';                     // End of file marker
    case T_ERROR = 'T_ERROR';                 // Lexing error
    case T_UNTERMINATED_STRING = 'T_UNTERMINATED_STRING'; // Unterminated string literal
    case T_UNKNOWN = 'T_UNKNOWN';             // Unknown token

        // ========================================
        // Casts
        // ========================================
    case T_INT_CAST = 'T_INT_CAST';
    case T_DOUBLE_CAST = 'T_DOUBLE_CAST';
    case T_STRING_CAST = 'T_STRING_CAST';
    case T_ARRAY_CAST = 'T_ARRAY_CAST';
    case T_OBJECT_CAST = 'T_OBJECT_CAST';
    case T_BOOL_CAST = 'T_BOOL_CAST';
    case T_UNSET_CAST = 'T_UNSET_CAST';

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
            // Control flow
            self::T_IF, self::T_ELSE, self::T_ELSEIF, self::T_ENDIF,
            self::T_SWITCH, self::T_CASE, self::T_DEFAULT, self::T_ENDSWITCH, self::T_MATCH,
            self::T_GOTO,
            // Loops
            self::T_FOR, self::T_ENDFOR, self::T_FOREACH, self::T_ENDFOREACH,
            self::T_WHILE, self::T_ENDWHILE, self::T_DO, self::T_BREAK, self::T_CONTINUE,
            // OOP
            self::T_FUNCTION, self::T_FN, self::T_CLASS, self::T_INTERFACE, self::T_TRAIT, self::T_ENUM,
            self::T_EXTENDS, self::T_IMPLEMENTS, self::T_ABSTRACT, self::T_FINAL, self::T_READONLY,
            self::T_INSTANCEOF,
            // Visibility
            self::T_PUBLIC, self::T_PROTECTED, self::T_PRIVATE,
            // Static/const
            self::T_STATIC, self::T_CONST, self::T_VAR,
            // Namespace
            self::T_NAMESPACE, self::T_USE, self::T_AS, self::T_INSTEADOF,
            // Exception handling
            self::T_RETURN, self::T_THROW, self::T_TRY, self::T_CATCH, self::T_FINALLY,
            // Literals
            self::T_TRUE, self::T_FALSE, self::T_NULL,
            // Types
            self::T_PARENT, self::T_SELF,
            // Array/list
            self::T_ARRAY, self::T_LIST,
            // Other
            self::T_NEW, self::T_CLONE, self::T_ECHO, self::T_PRINT, self::T_EXIT,
            self::T_DECLARE, self::T_ENDDECLARE,
            self::T_REQUIRE, self::T_REQUIRE_ONCE, self::T_INCLUDE, self::T_INCLUDE_ONCE,
            self::T_EVAL, self::T_ISSET, self::T_EMPTY, self::T_UNSET, self::T_GLOBAL,
            self::T_YIELD, self::T_YIELD_FROM, self::T_HALT_COMPILER => true,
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
            // Arithmetic
            self::T_PLUS, self::T_MINUS, self::T_MUL, self::T_DIV, self::T_MOD, self::T_POW,
            self::T_INC, self::T_DEC,
            // Assignment
            self::T_EQUAL, self::T_PLUS_EQUAL, self::T_MINUS_EQUAL, self::T_MUL_EQUAL,
            self::T_DIV_EQUAL, self::T_MOD_EQUAL, self::T_POW_EQUAL, self::T_CONCAT_EQUAL,
            self::T_AND_EQUAL, self::T_OR_EQUAL, self::T_XOR_EQUAL, self::T_SL_EQUAL, self::T_SR_EQUAL,
            self::T_COALESCE_EQUAL,
            // Comparison
            self::T_IS_EQUAL, self::T_IS_IDENTICAL, self::T_IS_NOT_EQUAL, self::T_IS_NOT_IDENTICAL,
            self::T_IS_SMALLER, self::T_IS_SMALLER_OR_EQUAL, self::T_IS_GREATER, self::T_IS_GREATER_OR_EQUAL,
            self::T_SPACESHIP,
            // Logical
            self::T_BOOLEAN_AND, self::T_BOOLEAN_OR, self::T_LOGICAL_AND, self::T_LOGICAL_OR,
            self::T_LOGICAL_XOR, self::T_BOOLEAN_NOT,
            // Bitwise
            self::T_AMPERSAND, self::T_PIPE, self::T_CARET, self::T_TILDE, self::T_SL, self::T_SR,
            // String/Object/Array
            self::T_CONCAT, self::T_OBJECT_OPERATOR, self::T_NULLSAFE_OBJECT_OPERATOR,
            self::T_DOUBLE_COLON, self::T_PAAMAYIM_NEKUDOTAYIM, self::T_DOUBLE_ARROW,
            // Other
            self::T_QUESTION, self::T_COALESCE, self::T_INSTANCEOF => true,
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
            self::T_NUM_STRING,
            self::T_TRUE, self::T_FALSE, self::T_NULL => true,
            default => false,
        };
    }

    /**
     * Checks if this token is a magic constant.
     *
     * @return bool True if token is a magic constant
     */
    public function isMagicConstant(): bool
    {
        return match ($this) {
            self::T_CLASS_C, self::T_TRAIT_C, self::T_FUNC_C, self::T_METHOD_C,
            self::T_LINE, self::T_FILE, self::T_DIR, self::T_NS_C, self::T_PROPERTY_C => true,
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
     * Checks if this token should be ignored during parsing (trivia).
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

    /**
     * Checks if this token represents an error.
     *
     * @return bool True if token is an error
     */
    public function isError(): bool
    {
        return match ($this) {
            self::T_ERROR, self::T_UNTERMINATED_STRING, self::T_BAD_CHARACTER => true,
            default => false,
        };
    }

    /**
     * Checks if this token is a type hint keyword.
     *
     * @return bool True if token is a type hint
     */
    public function isTypeHint(): bool
    {
        return match ($this) {
            self::T_STRING_TYPE, self::T_INT_TYPE, self::T_FLOAT_TYPE, self::T_BOOL_TYPE,
            self::T_ARRAY_TYPE, self::T_OBJECT_TYPE, self::T_CALLABLE_TYPE, self::T_ITERABLE_TYPE,
            self::T_VOID_TYPE, self::T_MIXED_TYPE, self::T_NEVER_TYPE,
            self::T_PARENT, self::T_SELF => true,
            default => false,
        };
    }

    /**
     * Checks if this token is a visibility modifier.
     *
     * @return bool True if token is a visibility modifier
     */
    public function isVisibilityModifier(): bool
    {
        return match ($this) {
            self::T_PUBLIC, self::T_PROTECTED, self::T_PRIVATE,
            self::T_PUBLIC_SET, self::T_PROTECTED_SET, self::T_PRIVATE_SET => true,
            default => false,
        };
    }

    /**
     * Returns the operator precedence level (higher = higher precedence).
     * Returns null for non-operators.
     *
     * Based on PHP operator precedence table:
     * @see https://www.php.net/manual/en/language.operators.precedence.php
     *
     * @return int|null Precedence level (1-18) or null
     */
    public function getPrecedence(): ?int
    {
        return match ($this) {
            // 18: clone, new
            self::T_CLONE, self::T_NEW => 18,
            // 17: **
            self::T_POW => 17,
            // 16: ++, --, ~ (unary), (type casts)
            self::T_INC, self::T_DEC, self::T_TILDE => 16,
            // 16: casts
            self::T_INT_CAST, self::T_DOUBLE_CAST, self::T_STRING_CAST,
            self::T_ARRAY_CAST, self::T_OBJECT_CAST, self::T_BOOL_CAST,
            self::T_UNSET_CAST => 16,
            // 15: instanceof
            self::T_INSTANCEOF => 15,
            // 14: ! (logical not)
            self::T_BOOLEAN_NOT => 14,
            // 13: *, /, %
            self::T_MUL, self::T_DIV, self::T_MOD => 13,
            // 12: +, -, .
            self::T_PLUS, self::T_MINUS, self::T_CONCAT => 12,
            // 11: <<, >>
            self::T_SL, self::T_SR => 11,
            // 10: <, <=, >, >=
            self::T_IS_SMALLER, self::T_IS_SMALLER_OR_EQUAL,
            self::T_IS_GREATER, self::T_IS_GREATER_OR_EQUAL => 10,
            // 9: ==, !=, ===, !==, <>, <=>
            self::T_IS_EQUAL, self::T_IS_NOT_EQUAL, self::T_IS_IDENTICAL,
            self::T_IS_NOT_IDENTICAL, self::T_SPACESHIP => 9,
            // 8: &
            self::T_AMPERSAND => 8,
            // 7: ^
            self::T_CARET => 7,
            // 6: |
            self::T_PIPE => 6,
            // 5: &&
            self::T_BOOLEAN_AND => 5,
            // 4: ||
            self::T_BOOLEAN_OR => 4,
            // 3: ??
            self::T_COALESCE => 3,
            // 2: ? : (ternary)
            self::T_QUESTION, self::T_COLON => 2,
            // 1: =, +=, -=, etc., =>
            self::T_EQUAL, self::T_PLUS_EQUAL, self::T_MINUS_EQUAL,
            self::T_MUL_EQUAL, self::T_DIV_EQUAL, self::T_MOD_EQUAL,
            self::T_POW_EQUAL, self::T_CONCAT_EQUAL, self::T_AND_EQUAL,
            self::T_OR_EQUAL, self::T_XOR_EQUAL, self::T_SL_EQUAL,
            self::T_SR_EQUAL, self::T_COALESCE_EQUAL, self::T_DOUBLE_ARROW => 1,
            // 0: and, or, xor (lowest precedence)
            self::T_LOGICAL_AND, self::T_LOGICAL_OR, self::T_LOGICAL_XOR => 0,
            default => null,
        };
    }

    /**
     * Checks if this token is an assignment operator.
     *
     * @return bool True if token is an assignment operator
     */
    public function isAssignment(): bool
    {
        return match ($this) {
            self::T_EQUAL, self::T_PLUS_EQUAL, self::T_MINUS_EQUAL,
            self::T_MUL_EQUAL, self::T_DIV_EQUAL, self::T_MOD_EQUAL,
            self::T_POW_EQUAL, self::T_CONCAT_EQUAL, self::T_AND_EQUAL,
            self::T_OR_EQUAL, self::T_XOR_EQUAL, self::T_SL_EQUAL,
            self::T_SR_EQUAL, self::T_COALESCE_EQUAL => true,
            default => false,
        };
    }

    /**
     * Checks if this token is a comparison operator.
     *
     * @return bool True if token is a comparison operator
     */
    public function isComparison(): bool
    {
        return match ($this) {
            self::T_IS_EQUAL, self::T_IS_IDENTICAL, self::T_IS_NOT_EQUAL,
            self::T_IS_NOT_IDENTICAL, self::T_IS_SMALLER, self::T_IS_SMALLER_OR_EQUAL,
            self::T_IS_GREATER, self::T_IS_GREATER_OR_EQUAL, self::T_SPACESHIP => true,
            default => false,
        };
    }

    /**
     * Checks if this token is a logical operator.
     *
     * @return bool True if token is a logical operator
     */
    public function isLogical(): bool
    {
        return match ($this) {
            self::T_BOOLEAN_AND, self::T_BOOLEAN_OR, self::T_LOGICAL_AND,
            self::T_LOGICAL_OR, self::T_LOGICAL_XOR, self::T_BOOLEAN_NOT => true,
            default => false,
        };
    }

    /**
     * Checks if this token is an arithmetic operator.
     *
     * @return bool True if token is an arithmetic operator
     */
    public function isArithmetic(): bool
    {
        return match ($this) {
            self::T_PLUS, self::T_MINUS, self::T_MUL, self::T_DIV,
            self::T_MOD, self::T_POW, self::T_INC, self::T_DEC => true,
            default => false,
        };
    }

    /**
     * Checks if this token is a bitwise operator.
     *
     * @return bool True if token is a bitwise operator
     */
    public function isBitwise(): bool
    {
        return match ($this) {
            self::T_AMPERSAND, self::T_PIPE, self::T_CARET,
            self::T_TILDE, self::T_SL, self::T_SR => true,
            default => false,
        };
    }

    /**
     * Checks if this token is a control flow keyword.
     *
     * @return bool True if token is a control flow keyword
     */
    public function isControlFlow(): bool
    {
        return match ($this) {
            self::T_IF, self::T_ELSE, self::T_ELSEIF, self::T_ENDIF,
            self::T_SWITCH, self::T_CASE, self::T_DEFAULT, self::T_ENDSWITCH,
            self::T_MATCH, self::T_GOTO, self::T_RETURN, self::T_BREAK,
            self::T_CONTINUE => true,
            default => false,
        };
    }

    /**
     * Checks if this token is a loop keyword.
     *
     * @return bool True if token is a loop keyword
     */
    public function isLoop(): bool
    {
        return match ($this) {
            self::T_FOR, self::T_ENDFOR, self::T_FOREACH, self::T_ENDFOREACH,
            self::T_WHILE, self::T_ENDWHILE, self::T_DO => true,
            default => false,
        };
    }

    /**
     * Checks if this token is an OOP-related keyword.
     *
     * @return bool True if token is OOP-related
     */
    public function isOOP(): bool
    {
        return match ($this) {
            self::T_CLASS, self::T_INTERFACE, self::T_TRAIT, self::T_ENUM,
            self::T_EXTENDS, self::T_IMPLEMENTS, self::T_ABSTRACT, self::T_FINAL,
            self::T_READONLY, self::T_INSTANCEOF, self::T_NEW, self::T_CLONE,
            self::T_PARENT, self::T_SELF, self::T_STATIC => true,
            default => false,
        };
    }

    /**
     * Checks if this token is a namespace-related keyword or operator.
     *
     * @return bool True if token is namespace-related
     */
    public function isNamespaceRelated(): bool
    {
        return match ($this) {
            self::T_NAMESPACE, self::T_USE, self::T_AS, self::T_INSTEADOF,
            self::T_NS_SEPARATOR, self::T_NAME_FULLY_QUALIFIED,
            self::T_NAME_QUALIFIED, self::T_NAME_RELATIVE => true,
            default => false,
        };
    }

    /**
     * Checks if this token represents a symbol/delimiter.
     *
     * @return bool True if token is a symbol
     */
    public function isSymbol(): bool
    {
        return match ($this) {
            self::T_LPAREN, self::T_RPAREN, self::T_LBRACE, self::T_RBRACE,
            self::T_LBRACKET, self::T_RBRACKET, self::T_SEMICOLON,
            self::T_COMMA, self::T_COLON => true,
            default => false,
        };
    }

    /**
     * Checks if this token type requires an associated value.
     *
     * Tokens like T_STRING, T_VARIABLE, T_LNUMBER carry actual values,
     * while keywords like T_IF, T_CLASS don't.
     *
     * @return bool True if token requires a value
     */
    public function requiresValue(): bool
    {
        return match ($this) {
            self::T_STRING, self::T_VARIABLE, self::T_LNUMBER, self::T_DNUMBER,
            self::T_CONSTANT_ENCAPSED_STRING, self::T_ENCAPSED_AND_WHITESPACE,
            self::T_NUM_STRING, self::T_STRING_VARNAME, self::T_COMMENT,
            self::T_DOC_COMMENT, self::T_WHITESPACE, self::T_INLINE_HTML,
            self::T_NAME_FULLY_QUALIFIED, self::T_NAME_QUALIFIED,
            self::T_NAME_RELATIVE => true,
            default => false,
        };
    }

    /**
     * Returns a human-readable description of the token.
     *
     * @return string Token description
     */
    public function getDescription(): string
    {
        return match ($this) {
            self::T_OPEN_TAG => 'PHP opening tag',
            self::T_CLOSE_TAG => 'PHP closing tag',
            self::T_VARIABLE => 'Variable',
            self::T_STRING => 'Identifier',
            self::T_LNUMBER => 'Integer literal',
            self::T_DNUMBER => 'Float literal',
            self::T_CONSTANT_ENCAPSED_STRING => 'String literal',
            self::T_IF => 'if keyword',
            self::T_ELSE => 'else keyword',
            self::T_FUNCTION => 'function keyword',
            self::T_CLASS => 'class keyword',
            self::T_EQUAL => 'Assignment operator',
            self::T_PLUS => 'Addition operator',
            self::T_OBJECT_OPERATOR => 'Object operator (->)',
            self::T_DOUBLE_COLON => 'Scope resolution operator (::)',
            self::T_WHITESPACE => 'Whitespace',
            self::T_COMMENT => 'Comment',
            self::T_DOC_COMMENT => 'Doc comment',
            default => "Token: {$this->value}",
        };
    }

    /**
     * Converts PHP native token ID to TokenType enum.
     *
     * @param int $phpTokenId Native PHP token constant (e.g., T_IF from token_get_all())
     * @return self|null TokenType enum case or null if not found
     */
    public static function fromPhpToken(int $phpTokenId): ?self
    {
        $name = token_name($phpTokenId);
        return self::tryFrom($name);
    }

    /**
     * Returns whether this token can appear at the start of an expression.
     *
     * @return bool True if token can start an expression
     */
    public function canStartExpression(): bool
    {
        return match ($this) {
            // Literals
            self::T_LNUMBER, self::T_DNUMBER, self::T_CONSTANT_ENCAPSED_STRING,
            self::T_TRUE, self::T_FALSE, self::T_NULL,
            // Variables and identifiers
            self::T_VARIABLE, self::T_STRING,
            // Unary operators
            self::T_PLUS, self::T_MINUS, self::T_INC, self::T_DEC,
            self::T_BOOLEAN_NOT, self::T_TILDE,
            // Special constructs
            self::T_NEW, self::T_CLONE, self::T_ARRAY, self::T_LIST,
            self::T_ISSET, self::T_EMPTY, self::T_EVAL, self::T_EXIT,
            // Magic constants
            self::T_CLASS_C, self::T_TRAIT_C, self::T_FUNC_C, self::T_METHOD_C,
            self::T_LINE, self::T_FILE, self::T_DIR, self::T_NS_C, self::T_PROPERTY_C,
            // Symbols
            self::T_LPAREN, self::T_LBRACKET,
            // Type casts
            self::T_INT_CAST, self::T_DOUBLE_CAST, self::T_STRING_CAST,
            self::T_ARRAY_CAST, self::T_OBJECT_CAST, self::T_BOOL_CAST,
            self::T_UNSET_CAST => true,
            default => false,
        };
    }

    /**
     * Returns the token category as a string.
     *
     * @return string Category name
     */
    public function getCategory(): string
    {
        return match (true) {
            $this->isKeyword() => 'keyword',
            $this->isOperator() => 'operator',
            $this->isLiteral() => 'literal',
            $this->isMagicConstant() => 'magic_constant',
            $this->isComment() => 'comment',
            $this->isSymbol() => 'symbol',
            $this->isCast() => 'cast',
            $this->isTypeHint() => 'type_hint',
            $this->isVisibilityModifier() => 'visibility',
            $this === self::T_VARIABLE => 'variable',
            $this === self::T_STRING => 'identifier',
            $this === self::T_WHITESPACE => 'whitespace',
            $this->isError() => 'error',
            default => 'special',
        };
    }

    /**
     * Checks if this token is a cast operator.
     *
     * @return bool True if token is a cast
     */
    public function isCast(): bool
    {
        return match ($this) {
            self::T_INT_CAST, self::T_DOUBLE_CAST, self::T_STRING_CAST,
            self::T_ARRAY_CAST, self::T_OBJECT_CAST, self::T_BOOL_CAST, self::T_UNSET_CAST => true,
            default => false,
        };
    }
}
