<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Parser;

/**
 * How a construct writes its target, as PHP's compiler tells writes apart.
 *
 * Preconditions: none.
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: WriteTargets::verdict(target: $left, kind: WriteKind::Coalesce).
 * References: zend_compile.c in php-src; ADR-016.
 *
 * @internal
 */
enum WriteKind
{
    /** `=`, the target of `= &`, a foreach key or value. */
    case Assign;

    /** A compound assignment, `++` or `--`. */
    case Modify;

    /** `??=`, which reads its target first. */
    case Coalesce;

    case Unset;

    /** The source of `= &`. */
    case Reference;

    /** A `&` element of an array literal. */
    case Element;

    /** An element of a destructuring list. */
    case ListElement;
}
