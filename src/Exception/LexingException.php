<?php

declare(strict_types=1);

namespace KaririCode\Parser\Exception;

final class LexingException extends \RuntimeException
{
    public function __construct(
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
