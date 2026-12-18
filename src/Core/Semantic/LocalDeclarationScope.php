<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic;

use KaririCode\Parser\Enum\PhpVersion;

/**
 * Where LocalDeclarationRules checks a declaration: the class-like it is
 * in, as Zend's messages print it, that class-like's flags and the target
 * version.
 *
 * Preconditions: $class is the name of the class-like being declared for
 * the class-like itself, of the one around the declaration for anything
 * in it, '' outside one; $flags are LocalDeclarationRules::IN_INTERFACE
 * and IN_READONLY_CLASS.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: new LocalDeclarationScope(class: 'N\C', flags: 0, version: PhpVersion::Php85).
 * References: Zend/zend_compile.c, the messages that print ce->name (php-src 8.4–8.6).
 *
 * @internal
 */
final readonly class LocalDeclarationScope
{
    public function __construct(
        public string $class,
        public int $flags,
        public PhpVersion $version,
    ) {}
}
