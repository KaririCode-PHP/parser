<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\AST\Node;
use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Semantic\SymbolTable;

interface Binder
{
    public function bind(Node $ast, DiagnosticBag $bag): SymbolTable;
}
