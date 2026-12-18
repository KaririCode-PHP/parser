<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic\Inheritance;

/**
 * The verdict of one inheritance check, as Zend's inheritance_status: it
 * holds, it does not, it does not but only a tentative return type is at
 * stake (a deprecation), or it needs a class that is not known yet, in
 * which case Zend links the class at run time instead.
 *
 * Preconditions: none.
 * Thread-safety: enum.
 * Side effects: none.
 * Example: InheritanceStatus::Unresolved
 * References: Zend/zend_inheritance.c, inheritance_status (php-src 8.4–8.6).
 *
 * @internal
 */
enum InheritanceStatus
{
    case Success;
    case Error;
    case Warning;
    case Unresolved;
}
