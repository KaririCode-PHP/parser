<?php

declare(strict_types=1);

// Membership in small sets: in_array, isset on a constant keyed by name, and
// match. isset on a constant neither allocates nor scans.
require __DIR__ . '/bench.php';

const MODIFIERS = ['KwPublic' => true, 'KwProtected' => true, 'KwPrivate' => true, 'KwStatic' => true,
    'KwAbstract' => true, 'KwFinal' => true, 'KwReadonly' => true, 'KwVar' => true];
const MODIFIER_LIST = ['KwPublic', 'KwProtected', 'KwPrivate', 'KwStatic', 'KwAbstract', 'KwFinal', 'KwReadonly', 'KwVar'];

$names = [];
mt_srand(3);
$pool = [...MODIFIER_LIST, 'Variable', 'Identifier', 'KwFunction', 'KwConst', 'Semicolon', 'LeftParen'];
for ($i = 0; $i < 1000; ++$i) { $names[] = $pool[mt_rand(0, count($pool) - 1)]; }

environment();
compare([
    'in_array(strict)' => static function () use ($names): void { foreach ($names as $n) { in_array($n, MODIFIER_LIST, true); } },
    'isset(CONST[$name])' => static function () use ($names): void { foreach ($names as $n) { isset(MODIFIERS[$n]); } },
    'match ($name)' => static function () use ($names): void {
        foreach ($names as $n) {
            match ($n) { 'KwPublic', 'KwProtected', 'KwPrivate', 'KwStatic', 'KwAbstract', 'KwFinal', 'KwReadonly', 'KwVar' => true, default => false };
        }
    },
], operationsPerCall: 1000);
