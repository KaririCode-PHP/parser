<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';

use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Parser\Pratt\BindingPower;

$rows = [];
foreach (TokenKind::cases() as $kind) {
    $rows[$kind->name] = [
        BindingPower::left($kind),
        BindingPower::right($kind),
        BindingPower::associativity($kind)->name,
        BindingPower::isAssignment($kind),
    ];
}
echo json_encode($rows, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
