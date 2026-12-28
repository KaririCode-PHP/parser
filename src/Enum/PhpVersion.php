<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

/**
 * Names the PHP version that the code under analysis is written for, which decides
 * the syntax accepted and the deprecations reported. PHP 8.6 is the default target.
 *
 * Preconditions: none; the target does not depend on the PHP that runs the parser.
 * Thread-safety: immutable enum.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Parser\PhpParser;
 * use KaririCode\Parser\Enum\PhpVersion;
 * use KaririCode\Parser\ValueObject\ParseConfig;
 *
 * $source = '<?php $total = $items |> array_sum(...);';
 * $parser = new PhpParser();
 *
 * $old = $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php84));
 * $new = $parser->parse($source, new ParseConfig(targetVersion: PhpVersion::Php85));
 *
 * assert($old->hasErrors() && !$new->hasErrors());
 * ```
 *
 * References: PHP 8.5 migration guide; ARFA 1.3.
 *
 * @api
 */
enum PhpVersion
{
    case Php84;
    case Php85;
    case Php86;
}
