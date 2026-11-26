<?php

declare(strict_types=1);

namespace KaririCode\Parser\Exception;

use RuntimeException;
use Throwable;

/**
 * Exception thrown when an error occurs during AST serialization or deserialization.
 *
 * This exception indicates issues such as:
 * - Invalid data format for deserialization
 * - Missing required fields during deserialization
 * - Unserializable data types during serialization
 * - Version mismatches in serialized data
 *
 * It extends `\RuntimeException` as it represents an error that typically
 * cannot be recovered from programmatically without changing the serialization
 * or deserialization logic or the data itself.
 *
 * @package KaririCode\Parser\Exception
 * @author  Walmir Silva <walmir.silva@kariricode.org>
 * @link    https://kariricode.org/parser
 * @since   1.0.0
 */
class SerializationException extends RuntimeException
{
    /**
     * Creates a new serialization exception.
     *
     * @param string $message The exception message.
     * @param int $code The exception code.
     * @param Throwable|null $previous The previous throwable used for the exception chaining.
     */
    public function __construct(
        string $message = 'Serialization error occurred',
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
