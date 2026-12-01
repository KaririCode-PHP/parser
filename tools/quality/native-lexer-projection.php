<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Lexer\KeywordMap;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;

// Research prototype only: native tokenization is eager and host-version
// specific. Never select it in the production parser based on this experiment.
const NATIVE_OPERATORS = [
    '===' => TokenKind::Identical,
    '!==' => TokenKind::NotIdentical,
    '<=>' => TokenKind::Spaceship,
    '**=' => TokenKind::PowAssign,
    '<<=' => TokenKind::ShiftLeftAssign,
    '>>=' => TokenKind::ShiftRightAssign,
    '??=' => TokenKind::CoalesceAssign,
    '...' => TokenKind::Ellipsis,
    '?->' => TokenKind::NullsafeArrow,
    '==' => TokenKind::Equal,
    '!=' => TokenKind::NotEqual,
    '<>' => TokenKind::NotEqual,
    '<=' => TokenKind::LessEqual,
    '>=' => TokenKind::GreaterEqual,
    '+=' => TokenKind::PlusAssign,
    '-=' => TokenKind::MinusAssign,
    '*=' => TokenKind::MulAssign,
    '/=' => TokenKind::DivAssign,
    '%=' => TokenKind::ModAssign,
    '.=' => TokenKind::ConcatAssign,
    '&=' => TokenKind::AndAssign,
    '|=' => TokenKind::OrAssign,
    '|>' => TokenKind::PipeForward,
    '^=' => TokenKind::XorAssign,
    '**' => TokenKind::Power,
    '<<' => TokenKind::ShiftLeft,
    '>>' => TokenKind::ShiftRight,
    '&&' => TokenKind::BoolAnd,
    '||' => TokenKind::BoolOr,
    '??' => TokenKind::Coalesce,
    '++' => TokenKind::Increment,
    '--' => TokenKind::Decrement,
    '->' => TokenKind::Arrow,
    '=>' => TokenKind::DoubleArrow,
    '::' => TokenKind::DoubleColon,
    '+' => TokenKind::Plus,
    '-' => TokenKind::Minus,
    '*' => TokenKind::Asterisk,
    '/' => TokenKind::Slash,
    '%' => TokenKind::Percent,
    '.' => TokenKind::Concat,
    '&' => TokenKind::Ampersand,
    '|' => TokenKind::Pipe,
    '^' => TokenKind::Caret,
    '~' => TokenKind::Tilde,
    '!' => TokenKind::BoolNot,
    '=' => TokenKind::Assign,
    '<' => TokenKind::Less,
    '>' => TokenKind::Greater,
    '@' => TokenKind::At,
    '?' => TokenKind::Question,
    '(' => TokenKind::LeftParen,
    ')' => TokenKind::RightParen,
    '[' => TokenKind::LeftBracket,
    ']' => TokenKind::RightBracket,
    '{' => TokenKind::LeftBrace,
    '}' => TokenKind::RightBrace,
    ';' => TokenKind::Semicolon,
    ',' => TokenKind::Comma,
    ':' => TokenKind::Colon,
    '\\' => TokenKind::Backslash,
    '#[' => TokenKind::AttributeStart,
    'private(set)' => TokenKind::KwPrivateSet,
    'protected(set)' => TokenKind::KwProtectedSet,
    'public(set)' => TokenKind::KwPublicSet,
];

/** Return null for native constructs not yet mapped, never silently discard. */
function projectedKind(PhpToken $token): ?TokenKind
{
    $text = $token->text;

    return match ($token->id) {
        T_OPEN_TAG => TokenKind::OpenTag,
        T_OPEN_TAG_WITH_ECHO => TokenKind::OpenTagWithEcho,
        T_CLOSE_TAG => TokenKind::CloseTag,
        T_INLINE_HTML => str_contains($text, '<?') ? null : TokenKind::InlineHtml,
        T_VARIABLE => TokenKind::Variable,
        T_LNUMBER => TokenKind::LiteralInteger,
        T_DNUMBER => TokenKind::LiteralFloat,
        T_CONSTANT_ENCAPSED_STRING => TokenKind::LiteralString,
        T_NAME_QUALIFIED, T_NAME_RELATIVE => TokenKind::QualifiedName,
        T_NAME_FULLY_QUALIFIED => TokenKind::FullyQualifiedName,
        T_YIELD_FROM => TokenKind::KwYieldFrom,
        T_INT_CAST => TokenKind::CastInt,
        T_DOUBLE_CAST => TokenKind::CastFloat,
        T_STRING_CAST => TokenKind::CastString,
        T_BOOL_CAST => TokenKind::CastBool,
        T_ARRAY_CAST => TokenKind::CastArray,
        T_OBJECT_CAST => TokenKind::CastObject,
        T_UNSET_CAST => TokenKind::CastUnset,
        default => NATIVE_OPERATORS[$text] ?? KeywordMap::lookup($text)
            ?? ($token->id === T_STRING ? TokenKind::Identifier : null),
    };
}

/** @return array{int, int} Byte-oriented coordinates, matching the custom lexer. */
function advanceCoordinates(string $text, int $line, int $column): array
{
    $last = strrpos($text, "\n");
    if ($last === false) {
        return [$line, $column + strlen($text)];
    }

    return [$line + substr_count($text, "\n"), strlen($text) - $last - 1];
}

/** @return array{list<Token>|null, string|null} */
function projectNative(string $source): array
{
    $native = PhpToken::tokenize($source);
    $tokens = [];
    $offset = 0;
    $line = 1;
    $column = 0;
    foreach ($native as $raw) {
        if ($raw->pos !== $offset) {
            return [null, 'noncontiguous-native-offset'];
        }
        $text = $raw->text;
        $length = strlen($text);
        [$nextLine, $nextColumn] = advanceCoordinates($text, $line, $column);
        if (!in_array($raw->id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $kind = projectedKind($raw);
            if ($kind === null) {
                return [null, token_name($raw->id) . ':' . ($raw->id < 256 ? bin2hex($text) : '')];
            }
            if ($raw->id === T_OPEN_TAG && strtolower(substr($text, 0, 5)) !== '<?php') {
                return [null, 'short-open-tag'];
            }
            $lexeme = $raw->id === T_OPEN_TAG ? substr($text, 0, 5) : $text;
            [$endLine, $endColumn] = $raw->id === T_OPEN_TAG
                ? advanceCoordinates($lexeme, $line, $column) : [$nextLine, $nextColumn];
            $tokens[] = new Token($kind, $lexeme, new Span(
                new Position($line, $column, $offset),
                new Position($endLine, $endColumn, $offset + strlen($lexeme)),
            ));
        }
        $offset += $length;
        $line = $nextLine;
        $column = $nextColumn;
    }
    if ($offset !== strlen($source)) {
        return [null, 'incomplete-native-source'];
    }
    $tokens[] = new Token(TokenKind::Eof, '', new Span(
        new Position($line, $column, $offset), new Position($line, $column, $offset),
    ));

    return [$tokens, null];
}

/** @return array{list<Token>, array} */
function customTokens(string $source): array
{
    $bag = new DiagnosticBag();
    $tokens = iterator_to_array((new PhpLexer())->tokens($source, $bag), false);

    return [$tokens, $bag->all()];
}

function tokenDigest(array $tokens): string
{
    return hash('sha256', serialize($tokens));
}

function firstMismatch(array $custom, array $native): array
{
    for ($i = 0, $n = max(count($custom), count($native)); $i < $n; ++$i) {
        $a = $custom[$i] ?? null;
        $b = $native[$i] ?? null;
        if (serialize($a) !== serialize($b)) {
            $describe = static fn(?Token $t): ?array => $t === null ? null : [
                'kind' => $t->kind->name, 'offset' => $t->span->start->offset,
                'length' => strlen($t->lexeme), 'preview_hex' => bin2hex(substr($t->lexeme, 0, 32)),
            ];

            return ['index' => $i, 'custom' => $describe($a), 'native' => $describe($b)];
        }
    }

    return ['reason' => 'identity topology'];
}

