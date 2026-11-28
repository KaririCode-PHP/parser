<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

// Literal family of an interpolated string: "…", heredoc, or `…`.

enum InterpolationKind
{
    case DoubleQuoted;
    case Heredoc;
    case ShellExec;
}
