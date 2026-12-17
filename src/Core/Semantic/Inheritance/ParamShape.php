<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic\Inheritance;

/**
 * One parameter of a method as Zend checks and prints it: the name, the
 * type, how it is passed (by value, by reference, or "prefer reference"
 * as some internal functions declare), whether it is variadic, and the
 * default value as zend_get_function_declaration() prints it.
 *
 * Preconditions: $default is the printed form, or prints it when called
 * (user parameters print theirs only for a message); null when the
 * parameter declares none (an internal optional one prints `<default>`).
 * Thread-safety: immutable.
 * Side effects: none.
 * Example: new ParamShape(name: 'offset', type: TypeShape::parse('int'), mode: ParamShape::BY_VALUE, variadic: false, default: null)
 * References: Zend/zend_compile.h, ZEND_ARG_SEND_MODE(); Zend/zend_inheritance.c,
 * zend_get_function_declaration() (php-src 8.4–8.6).
 *
 * @internal
 */
final readonly class ParamShape
{
    public const int BY_VALUE = 0;

    public const int BY_REFERENCE = 1;

    public const int PREFER_REFERENCE = 2;

    /** @param string|(\Closure(): string)|null $default */
    public function __construct(
        public string $name,
        public ?TypeShape $type,
        public int $mode,
        public bool $variadic,
        private string|\Closure|null $default,
    ) {}

    /** The default as Zend prints it, `<default>` when there is none to print. */
    public function printedDefault(): string
    {
        $default = $this->default;

        return match (true) {
            $default instanceof \Closure => $default(),
            $default === null            => '<default>',
            default                      => $default,
        };
    }
}
