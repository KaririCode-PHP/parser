<?php

declare(strict_types=1);

namespace KaririCode\Parser\Core\Semantic\Symbol;

use KaririCode\Parser\Enum\PhpVersion;
use KaririCode\Parser\Enum\SymbolKind;

/**
 * Tells whether a name is a PHP built-in: a curated list of core
 * functions, classes and constants that holds on every runtime; for a
 * target version, the functions, class-likes and constants php-src added
 * or removed after PHP 8.4 (BuiltinVersions), whatever PHP runs the
 * analysis; and, when asked, any other function, class or constant the
 * running PHP reports as internal. deprecatedSince() tells which target
 * first deprecates a built-in function or constant.
 *
 * Preconditions: names may carry a leading backslash; functions, classes
 * and the curated constants match case-insensitively, the other constants
 * case-sensitively.
 *
 * Thread-safety: the curated lists are class constants; an instance reads
 * the internal constants of the running PHP once and keeps them, so one
 * instance serves a process.
 *
 * Side effects: reflection of the running PHP's symbols when
 * `$includeRuntime` is true.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Semantic\Symbol\BuiltinRegistry;
 * use KaririCode\Parser\Enum\PhpVersion;
 * use KaririCode\Parser\Enum\SymbolKind;
 *
 * $target = new BuiltinRegistry(PhpVersion::Php86);
 *
 * assert($target->has('clamp', includeRuntime: false));
 * assert(!(new BuiltinRegistry(PhpVersion::Php84))->has('clamp', includeRuntime: false));
 * assert(BuiltinRegistry::kind('strlen') === SymbolKind::Function_);
 * ```
 *
 * References: ADR-004 (and its amendment); tools/quality/builtin-coverage.php,
 * tools/quality/builtin-versions.php. ARFA 1.3 P1: constant data; the one
 * cache holds facts of the running PHP.
 *
 * @api
 */
final class BuiltinRegistry
{
    /** Orders the targets. */
    private const array RANK = ['Php84' => 84, 'Php85' => 85, 'Php86' => 86];

    /** T1 core functions (ext-standard, ext-spl), lower case. */
    private const array FUNCTIONS = [
        'strlen' => true, 'strpos' => true, 'str_replace' => true, 'str_contains' => true,
        'str_starts_with' => true, 'str_ends_with' => true, 'substr' => true, 'strtolower' => true,
        'strtoupper' => true, 'trim' => true, 'ltrim' => true, 'rtrim' => true,
        'ucfirst' => true, 'lcfirst' => true, 'str_pad' => true, 'str_repeat' => true,
        'str_split' => true, 'str_word_count' => true, 'nl2br' => true, 'wordwrap' => true,
        'explode' => true, 'implode' => true, 'sprintf' => true, 'printf' => true,
        'sscanf' => true, 'number_format' => true, 'array_map' => true, 'array_filter' => true,
        'array_reduce' => true, 'array_walk' => true, 'array_values' => true, 'array_keys' => true,
        'array_merge' => true, 'array_unique' => true, 'array_slice' => true, 'array_splice' => true,
        'array_pop' => true, 'array_push' => true, 'array_shift' => true, 'array_unshift' => true,
        'array_reverse' => true, 'array_flip' => true, 'array_search' => true, 'array_key_exists' => true,
        'array_fill' => true, 'array_chunk' => true, 'array_combine' => true, 'array_diff' => true,
        'array_intersect' => true, 'array_column' => true, 'array_sum' => true, 'array_count_values' => true,
        'array_find' => true, 'array_find_key' => true, 'array_any' => true, 'array_all' => true,
        'in_array' => true, 'count' => true, 'sizeof' => true, 'sort' => true,
        'rsort' => true, 'asort' => true, 'arsort' => true, 'ksort' => true,
        'krsort' => true, 'usort' => true, 'uasort' => true, 'uksort' => true,
        'array_multisort' => true, 'compact' => true, 'extract' => true, 'range' => true,
        'isset' => true, 'empty' => true, 'unset' => true, 'var_dump' => true,
        'print_r' => true, 'var_export' => true, 'debug_zval_refs' => true, 'intval' => true,
        'floatval' => true, 'strval' => true, 'boolval' => true, 'settype' => true,
        'gettype' => true, 'is_null' => true, 'is_bool' => true, 'is_int' => true,
        'is_float' => true, 'is_string' => true, 'is_array' => true, 'is_object' => true,
        'is_numeric' => true, 'is_callable' => true, 'is_resource' => true, 'is_a' => true,
        'is_subclass_of' => true, 'file_get_contents' => true, 'file_put_contents' => true, 'file_exists' => true,
        'is_file' => true, 'is_dir' => true, 'mkdir' => true, 'rmdir' => true,
        'unlink' => true, 'rename' => true, 'copy' => true, 'glob' => true,
        'realpath' => true, 'dirname' => true, 'basename' => true, 'pathinfo' => true,
        'fopen' => true, 'fclose' => true, 'fread' => true, 'fwrite' => true,
        'fgets' => true, 'feof' => true, 'class_exists' => true, 'interface_exists' => true,
        'trait_exists' => true, 'function_exists' => true, 'method_exists' => true, 'property_exists' => true,
        'get_class' => true, 'get_parent_class' => true, 'time' => true, 'date' => true,
        'mktime' => true, 'strtotime' => true, 'microtime' => true, 'hrtime' => true,
        'sleep' => true, 'usleep' => true, 'json_encode' => true, 'json_decode' => true,
        'json_last_error' => true, 'json_last_error_msg' => true, 'preg_match' => true, 'preg_match_all' => true,
        'preg_replace' => true, 'preg_split' => true, 'preg_quote' => true, 'abs' => true,
        'ceil' => true, 'floor' => true, 'round' => true, 'max' => true,
        'min' => true, 'rand' => true, 'mt_rand' => true, 'random_int' => true,
        'md5' => true, 'sha1' => true, 'hash' => true, 'hash_hmac' => true,
        'base64_encode' => true, 'base64_decode' => true, 'urlencode' => true, 'urldecode' => true,
        'rawurlencode' => true, 'rawurldecode' => true, 'http_build_query' => true, 'header' => true,
        'setcookie' => true, 'session_start' => true, 'session_destroy' => true, 'session_id' => true,
        'trigger_error' => true, 'set_error_handler' => true, 'set_exception_handler' => true, 'define' => true,
        'constant' => true, 'defined' => true, 'get_defined_functions' => true, 'array_key_first' => true,
        'array_key_last' => true, 'array_is_list' => true, 'str_getcsv' => true, 'parse_str' => true,
        'parse_url' => true, 'http_response_code' => true, 'password_hash' => true, 'password_verify' => true,
        'password_needs_rehash' => true, 'ctype_alpha' => true, 'ctype_digit' => true, 'ctype_alnum' => true,
    ];

    /** T1 core classes, interfaces, exceptions and attributes, lower case. */
    private const array CLASSES = [
        'stdclass' => true, 'exception' => true, 'error' => true,
        'runtimeexception' => true, 'logicexception' => true, 'invalidargumentexception' => true,
        'outofrangeexception' => true, 'overflowexception' => true, 'underflowexception' => true,
        'unexpectedvalueexception' => true, 'domainexception' => true, 'lengthexception' => true,
        'badmethodcallexception' => true, 'badfunctioncallexception' => true, 'typeerror' => true,
        'valueerror' => true, 'arithmeticerror' => true, 'divisionbyzeroerror' => true,
        'arrayobject' => true, 'arrayiterator' => true, 'splstack' => true,
        'splqueue' => true, 'splheap' => true, 'splpriorityqueue' => true,
        'splfixedarray' => true, 'splobjectstorage' => true, 'splfileinfo' => true,
        'splfileobject' => true, 'globiterator' => true, 'recursivedirectoryiterator' => true,
        'datetime' => true, 'datetimeimmutable' => true, 'datetimezone' => true,
        'dateinterval' => true, 'dateperiod' => true, 'generator' => true,
        'closure' => true, 'fiber' => true, 'weakreference' => true,
        'weakmap' => true, 'reflectionclass' => true, 'reflectionmethod' => true,
        'reflectionfunction' => true, 'reflectionproperty' => true, 'pdo' => true,
        'pdostatement' => true, 'pdoexception' => true, 'iterator' => true,
        'iteratoraggregate' => true, 'countable' => true, 'arrayaccess' => true,
        'serializable' => true, 'traversable' => true, 'throwable' => true,
        'stringable' => true, 'jsonserializable' => true, 'sensitiveparameter' => true,
        'override' => true, 'deprecated' => true, 'backedenum' => true,
        'unitenum' => true,
    ];

    /** T1 core constants, lower case. */
    private const array CONSTANTS = [
        'php_eol' => true, 'php_int_max' => true, 'php_int_min' => true,
        'php_int_size' => true, 'php_float_max' => true, 'php_float_min' => true,
        'php_float_epsilon' => true, 'php_maxpathlen' => true, 'php_os' => true,
        'php_os_family' => true, 'php_sapi' => true, 'php_major_version' => true,
        'php_minor_version' => true, 'php_release_version' => true, 'php_version' => true,
        'php_version_id' => true, 'directory_separator' => true, 'path_separator' => true,
        'null' => true, 'true' => true, 'false' => true,
        'stdin' => true, 'stdout' => true, 'stderr' => true,
        'e_all' => true, 'e_error' => true, 'e_warning' => true,
        'e_notice' => true, 'e_strict' => true, 'e_deprecated' => true,
        'sort_regular' => true, 'sort_numeric' => true, 'sort_string' => true,
        'sort_locale_string' => true, 'array_filter_use_both' => true, 'array_filter_use_key' => true,
        'json_throw_on_error' => true, 'json_pretty_print' => true, 'json_unescaped_unicode' => true,
        'preg_split_no_empty' => true, 'preg_set_order' => true, 'str_pad_left' => true,
        'str_pad_right' => true, 'str_pad_both' => true,
    ];

    /** @var array<string, true>|null internal constants of the running PHP, read on first use */
    private ?array $internalConstants = null;

    /**
     * @param PhpVersion|null $target the version the answers are for: the built-ins
     *                                php-src added or removed after PHP 8.4 follow it,
     *                                not the running PHP; without one, the running PHP
     *                                decides them as it decides the rest
     */
    public function __construct(private readonly ?PhpVersion $target = null) {}

    /**
     * True for curated Tier-1 symbols (portable across runtimes), for the
     * built-ins php-src added after PHP 8.4 that the target has, and, when
     * $includeRuntime, for any other function, class or constant the running
     * PHP reports as internal; user symbols never count. Measured coverage:
     * ADR-004 §2 and tools/quality/builtin-coverage.php.
     */
    public function has(string $name, bool $includeRuntime = true): bool
    {
        $name = ltrim($name, '\\');

        if (self::kind($name) !== null) {
            return true;
        }

        return $this->onTarget($name) ?? ($includeRuntime && $this->isInternalAtRuntime($name));
    }

    public static function kind(string $name): ?SymbolKind
    {
        $key = strtolower(ltrim($name, '\\'));

        return match (true) {
            isset(self::FUNCTIONS[$key]) => SymbolKind::Function_,
            isset(self::CLASSES[$key])   => SymbolKind::Class_,
            isset(self::CONSTANTS[$key]) => SymbolKind::Constant,
            default                      => null,
        };
    }

    /**
     * Strict PHP spelling for portable symbols. Ordinary constants retain
     * case; true, false and null are case-insensitive language literals.
     * The historical kind() lookup remains available for compatibility.
     */
    public static function kindStrict(string $name): ?SymbolKind
    {
        $name = ltrim($name, '\\');
        $kind = self::kind($name);

        if ($kind !== SymbolKind::Constant) {
            return $kind;
        }

        return $name === strtoupper($name) || in_array(needle: strtolower($name), haystack: ['true', 'false', 'null'], strict: true)
            ? $kind : null;
    }

    public function hasStrict(string $name, bool $includeRuntime = true): bool
    {
        $name = ltrim($name, '\\');

        return self::kindStrict($name) !== null || ($this->onTarget($name) ?? ($includeRuntime && $this->isInternalAtRuntime($name)));
    }

    /**
     * The first target that deprecates a built-in function or constant:
     * Php84 for one deprecated at or before PHP 8.4; null for the others and
     * for class-likes. Whole symbols only: PHP also deprecates some ways of
     * calling a function (define() with three arguments, say), which no
     * symbol records.
     */
    public static function deprecatedSince(string $name, SymbolKind $kind): ?PhpVersion
    {
        $name = ltrim($name, '\\');

        return match ($kind) {
            SymbolKind::Function_ => BuiltinVersions::DEPRECATED_FUNCTIONS[strtolower($name)] ?? null,
            SymbolKind::Constant  => BuiltinVersions::DEPRECATED_CONSTANTS[$name] ?? null,
            default               => null,
        };
    }

    /**
     * Test membership of the requested PHP symbol namespace independently.
     * Class-like kinds share a namespace; this is not a proof that a name
     * denotes a concrete class rather than an interface, trait or enum.
     * Runtime checks never trigger autoloading.
     */
    public function hasOfKind(string $name, SymbolKind $kind, bool $includeRuntime = true): bool
    {
        $name = ltrim($name, '\\');
        $key = strtolower($name);

        return match ($kind) {
            SymbolKind::Function_ => isset(self::FUNCTIONS[$key])
                || ($this->kindOnTarget($name, $kind) ?? ($includeRuntime && \function_exists($name) && (new \ReflectionFunction($name))->isInternal())),
            SymbolKind::Constant => $this->hasConstant(name: $name, key: $key, includeRuntime: $includeRuntime),
            SymbolKind::Class_, SymbolKind::Interface_, SymbolKind::Trait_, SymbolKind::Enum_ => isset(self::CLASSES[$key])
                || ($this->kindOnTarget($name, SymbolKind::Class_) ?? ($includeRuntime && self::isInternalClassLike($name))),
        };
    }

    private function hasConstant(string $name, string $key, bool $includeRuntime): bool
    {
        $portable = isset(self::CONSTANTS[$key])
            && ($name === strtoupper($name) || in_array(needle: $key, haystack: ['true', 'false', 'null'], strict: true));

        return $portable || ($this->kindOnTarget($name, SymbolKind::Constant) ?? ($includeRuntime && \defined($name) && isset($this->internalConstants()[$name])));
    }

    /**
     * Whether the target has $name as a built-in of $kind (a class-like for
     * any class-like kind), when php-src added or removed it after PHP 8.4;
     * null for the other names, and without a target.
     */
    private function kindOnTarget(string $name, SymbolKind $kind): ?bool
    {
        if ($this->target === null) {
            return null;
        }

        $versions = match ($kind) {
            SymbolKind::Function_ => BuiltinVersions::FUNCTIONS[strtolower($name)] ?? null,
            SymbolKind::Constant  => BuiltinVersions::CONSTANTS[$name] ?? null,
            default               => BuiltinVersions::CLASSES[strtolower($name)] ?? null,
        };

        if ($versions === null) {
            return null;
        }

        $target = self::RANK[$this->target->name];

        return ($versions[0] === null || self::RANK[$versions[0]->name] <= $target)
            && ($versions[1] === null || $target < self::RANK[$versions[1]->name]);
    }

    /**
     * kindOnTarget() for a name of any kind: whether the target has it as
     * one of them; null when no kind of it changed after PHP 8.4, and
     * without a target.
     */
    private function onTarget(string $name): ?bool
    {
        $function = $this->kindOnTarget($name, SymbolKind::Function_);
        $class    = $this->kindOnTarget($name, SymbolKind::Class_);
        $constant = $this->kindOnTarget($name, SymbolKind::Constant);

        if ($function === null && $class === null && $constant === null) {
            return null;
        }

        return $function === true || $class === true || $constant === true;
    }

    private static function isInternalClassLike(string $name): bool
    {
        $exists = class_exists($name, false) || interface_exists($name, false) || trait_exists($name, false) || enum_exists($name, false);

        return $exists && (new \ReflectionClass($name))->isInternal();
    }

    private function isInternalAtRuntime(string $name): bool
    {
        if (\function_exists($name) && (new \ReflectionFunction($name))->isInternal()) {
            return true;
        }

        $type = class_exists($name, false) || interface_exists($name, false) || trait_exists($name, false) || enum_exists($name, false);

        if ($type && (new \ReflectionClass($name))->isInternal()) {
            return true;
        }

        return \defined($name) && isset($this->internalConstants()[$name]);
    }

    /** @return array<string, true> */
    private function internalConstants(): array
    {
        if ($this->internalConstants === null) {
            $this->internalConstants = [];

            foreach (get_defined_constants(true) as $extension => $values) {
                if ($extension !== 'user') {
                    $this->internalConstants += array_fill_keys(array_keys($values), true);
                }
            }
        }

        return $this->internalConstants;
    }
}
