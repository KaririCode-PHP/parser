<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

enum BindingKind
{
    case Variable;
    case Function_;
    case Class_;
    case Interface_;
    case Trait_;
    case Enum_;
    case Constant;
    case Namespace_;
    case Parameter;
    case UseImport;
    case Label;
}
