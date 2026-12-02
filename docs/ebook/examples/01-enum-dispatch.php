<?php

declare(strict_types=1);

// Strategy 3: dispatch on the case name instead of comparing enum cases.
// A match over enum cases compiles to a chain of comparisons; a match over
// string literals compiles to a jump table (ZEND_MATCH), and a switch over
// integers to ZEND_SWITCH_LONG.
require __DIR__ . '/bench.php';

enum Kind
{
    case Plus; case Minus; case Star; case Slash; case Percent; case Dot;
    case Less; case Greater; case Equal; case Identical; case AndAnd; case OrOr;
    case Coalesce; case Question; case Pipe; case Caret; case Ampersand; case Arrow;
    case LeftParen; case LeftBracket; case Variable; case Identifier; case Number; case Semicolon;
}

const POWERS = ['OrOr' => 2, 'AndAnd' => 3, 'Pipe' => 4, 'Caret' => 5, 'Ampersand' => 6,
    'Equal' => 7, 'Identical' => 7, 'Less' => 8, 'Greater' => 8, 'Plus' => 10, 'Minus' => 10,
    'Dot' => 10, 'Star' => 11, 'Slash' => 11, 'Percent' => 11, 'Coalesce' => 1, 'Question' => 1];

function byEnum(Kind $k): int
{
    return match ($k) {
        Kind::OrOr => 2, Kind::AndAnd => 3, Kind::Pipe => 4, Kind::Caret => 5, Kind::Ampersand => 6,
        Kind::Equal, Kind::Identical => 7, Kind::Less, Kind::Greater => 8,
        Kind::Plus, Kind::Minus, Kind::Dot => 10, Kind::Star, Kind::Slash, Kind::Percent => 11,
        Kind::Coalesce, Kind::Question => 1,
        default => 0,
    };
}

function byName(Kind $k): int
{
    return match ($k->name) {
        'OrOr' => 2, 'AndAnd' => 3, 'Pipe' => 4, 'Caret' => 5, 'Ampersand' => 6,
        'Equal', 'Identical' => 7, 'Less', 'Greater' => 8,
        'Plus', 'Minus', 'Dot' => 10, 'Star', 'Slash', 'Percent' => 11,
        'Coalesce', 'Question' => 1,
        default => 0,
    };
}

function byTable(Kind $k): int
{
    return POWERS[$k->name] ?? 0;
}

// A realistic stream: most tokens are not operators (variables, names, ';').
$stream = [];
mt_srand(42);
$cases = Kind::cases();
for ($i = 0; $i < 1000; ++$i) {
    $stream[] = mt_rand(0, 2) === 0 ? $cases[mt_rand(0, 17)] : $cases[mt_rand(18, 23)];
}

environment();
compare([
    'match over enum cases' => static function () use ($stream): void { foreach ($stream as $k) { byEnum($k); } },
    'match over ->name' => static function () use ($stream): void { foreach ($stream as $k) { byName($k); } },
    'table keyed by ->name (??)' => static function () use ($stream): void { foreach ($stream as $k) { byTable($k); } },
], operationsPerCall: 1000);
