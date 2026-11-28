<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Semantic\SymbolTable;

interface TypeChecker
{
    public function check(Node $ast, SymbolTable $symbols, DiagnosticBag $bag): void;
}
