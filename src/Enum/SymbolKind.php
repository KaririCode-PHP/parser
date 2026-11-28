<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

enum SymbolKind
{
    case Function_;
    case Class_;
    case Interface_;
    case Trait_;
    case Enum_;
    case Constant;
}
