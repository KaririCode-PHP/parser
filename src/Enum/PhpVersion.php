<?php

declare(strict_types=1);

namespace KaririCode\Parser\Enum;

/**
 * Selects the target-language feature set, including the experimental PHP 8.6 target.
 *
 * Preconditions: select independently of the host runtime; PHP 8.6 support is partial.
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
