<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

use KaririCode\Parser\AST\Node;

interface NodeVisitor
{
    public function enterNode(Node $node): ?Node;

    public function leaveNode(Node $node): ?Node;
}
