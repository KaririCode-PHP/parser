<?php

declare(strict_types=1);

namespace KaririCode\Parser\Semantic\Symbol;

use KaririCode\Parser\Enum\SymbolKind;

/**
 * Tells whether a name is a PHP built-in: a curated list of core
 * functions, classes and constants that holds on every runtime, and, when
 * asked, any function, class or constant the running PHP reports as
 * internal.
 *
 * Preconditions: names may carry a leading backslash; functions, classes
 * and the curated constants match case-insensitively, runtime constants
 * case-sensitively.
 *
 * Thread-safety: stateless; the curated lists are class constants.
 *
 * Side effects: reflection of the running PHP's symbols when
 * `$includeRuntime` is true.
 *
 * Example:
 *
 *     $builtin = BuiltinRegistry::has('array_find');
 *
 * References: ADR-004; tools/quality/builtin-coverage.php. ARFA 1.3 P1:
 * constant data, no lazy state.
 */
final class BuiltinRegistry
{
    /** @var array<string, SymbolKind> */
    private static array $symbols = [];

    private static bool $initialised = false;

    public static function register(): void
    {
        if (self::$initialised) {
            return;
        }

        self::$initialised = true;
        self::registerCoreFunctions();
        self::registerCoreClasses();
        self::registerCoreConstants();
    }

    /**
     * True for curated Tier-1 symbols (portable across runtimes) and, when
     * $includeRuntime, for any function/class/constant that the running
     * PHP reports as INTERNAL via reflection (user symbols never count).
     * Measured coverage: see ADR-004 §6 and tools/quality/builtin-coverage.php.
     */
    public static function has(string $name, bool $includeRuntime = true): bool
    {
        self::register(); // lazy: callers must not depend on NameBinder's constructor

        $name = ltrim($name, '\\');

        if (isset(self::$symbols[strtolower($name)])) {
            return true;
        }

        return $includeRuntime && (self::$runtime[$name] ??= self::isInternalAtRuntime($name));
    }

    /** @var array<string, bool> memoised runtime lookups */
    private static array $runtime = [];

    /** @var array<string, true>|null internal constants of the running PHP */
    private static ?array $internalConstants = null;

    private static function isInternalAtRuntime(string $name): bool
    {
        if (\function_exists($name) && (new \ReflectionFunction($name))->isInternal()) {
            return true;
        }

        if (class_exists($name, false) || interface_exists($name, false) || trait_exists($name, false) || enum_exists($name, false)) {
            return (new \ReflectionClass($name))->isInternal();
        }

        if (self::$internalConstants === null) {
            self::$internalConstants = [];

            foreach (get_defined_constants(true) as $extension => $values) {
                if ($extension !== 'user') {
                    self::$internalConstants += array_fill_keys(array_keys($values), true);
                }
            }
        }

        return isset(self::$internalConstants[$name]);
    }

    public static function kind(string $name): ?SymbolKind
    {
        self::register();

        return self::$symbols[strtolower(ltrim($name, '\\'))] ?? null;
    }

    // ── T1: Core functions (ext-standard, ext-spl) ───────────────────────

    private static function registerCoreFunctions(): void
    {
        $fns = [
            'strlen', 'strpos', 'str_replace', 'str_contains', 'str_starts_with', 'str_ends_with',
            'substr', 'strtolower', 'strtoupper', 'trim', 'ltrim', 'rtrim', 'ucfirst', 'lcfirst',
            'str_pad', 'str_repeat', 'str_split', 'str_word_count', 'nl2br', 'wordwrap',
            'explode', 'implode', 'sprintf', 'printf', 'sscanf', 'number_format',
            'array_map', 'array_filter', 'array_reduce', 'array_walk', 'array_values', 'array_keys',
            'array_merge', 'array_unique', 'array_slice', 'array_splice', 'array_pop', 'array_push',
            'array_shift', 'array_unshift', 'array_reverse', 'array_flip', 'array_search',
            'array_key_exists', 'array_fill', 'array_chunk', 'array_combine', 'array_diff',
            'array_intersect', 'array_column', 'array_sum', 'array_count_values',
            'array_find', 'array_find_key', 'array_any', 'array_all', // PHP 8.4
            'in_array', 'count', 'sizeof', 'sort', 'rsort', 'asort', 'arsort', 'ksort', 'krsort',
            'usort', 'uasort', 'uksort', 'array_multisort', 'compact', 'extract', 'range',
            'isset', 'empty', 'unset', 'var_dump', 'print_r', 'var_export', 'debug_zval_refs',
            'intval', 'floatval', 'strval', 'boolval', 'settype', 'gettype',
            'is_null', 'is_bool', 'is_int', 'is_float', 'is_string', 'is_array', 'is_object',
            'is_numeric', 'is_callable', 'is_resource', 'is_a', 'is_subclass_of',
            'file_get_contents', 'file_put_contents', 'file_exists', 'is_file', 'is_dir',
            'mkdir', 'rmdir', 'unlink', 'rename', 'copy', 'glob', 'realpath', 'dirname',
            'basename', 'pathinfo', 'fopen', 'fclose', 'fread', 'fwrite', 'fgets', 'feof',
            'class_exists', 'interface_exists', 'trait_exists', 'function_exists',
            'method_exists', 'property_exists', 'get_class', 'get_parent_class',
            'time', 'date', 'mktime', 'strtotime', 'microtime', 'hrtime', 'sleep', 'usleep',
            'json_encode', 'json_decode', 'json_last_error', 'json_last_error_msg',
            'preg_match', 'preg_match_all', 'preg_replace', 'preg_split', 'preg_quote',
            'abs', 'ceil', 'floor', 'round', 'max', 'min', 'rand', 'mt_rand', 'random_int',
            'md5', 'sha1', 'hash', 'hash_hmac', 'base64_encode', 'base64_decode',
            'urlencode', 'urldecode', 'rawurlencode', 'rawurldecode', 'http_build_query',
            'header', 'setcookie', 'session_start', 'session_destroy', 'session_id',
            'trigger_error', 'set_error_handler', 'set_exception_handler',
            'define', 'constant', 'defined', 'get_defined_functions',
            'array_key_first', 'array_key_last', 'array_is_list',
            'str_getcsv', 'parse_str', 'parse_url', 'http_response_code',
            'password_hash', 'password_verify', 'password_needs_rehash',
            'ctype_alpha', 'ctype_digit', 'ctype_alnum',
        ];

        foreach ($fns as $fn) {
            self::$symbols[$fn] = SymbolKind::Function_;
        }
    }

    // ── T1: Core classes + exceptions ────────────────────────────────────

    private static function registerCoreClasses(): void
    {
        $classes = [
            'stdclass', 'exception', 'error', 'runtimeexception', 'logicexception',
            'invalidargumentexception', 'outofrangeexception', 'overflowexception',
            'underflowexception', 'unexpectedvalueexception', 'domainexception',
            'lengthexception', 'badmethodcallexception', 'badfunctioncallexception',
            'typeerror', 'valueerror', 'arithmeticerror', 'divisionbyzeroerror',
            'arrayobject', 'arrayiterator', 'splstack', 'splqueue', 'splheap',
            'splpriorityqueue', 'splfixedarray', 'splobjectstorage',
            'splfileinfo', 'splfileobject', 'globiterator', 'recursivedirectoryiterator',
            'datetime', 'datetimeimmutable', 'datetimezone', 'dateinterval', 'dateperiod',
            'generator', 'closure', 'fiber', 'weakreference', 'weakmap',
            'reflectionclass', 'reflectionmethod', 'reflectionfunction', 'reflectionproperty',
            'pdo', 'pdostatement', 'pdoexception',
            'iterator', 'iteratoraggregate', 'countable', 'arrayaccess', 'serializable',
            'traversable', 'throwable', 'stringable', 'jsonserializable',
            'sensitiveparameter', 'override', 'deprecated', // PHP 8 attributes
            'backedenum', 'unitenum',
        ];

        foreach ($classes as $class) {
            self::$symbols[$class] = SymbolKind::Class_;
        }
    }

    // ── T1: Core constants ───────────────────────────────────────────────

    private static function registerCoreConstants(): void
    {
        $consts = [
            'php_eol', 'php_int_max', 'php_int_min', 'php_int_size', 'php_float_max',
            'php_float_min', 'php_float_epsilon', 'php_maxpathlen', 'php_os', 'php_os_family',
            'php_sapi', 'php_major_version', 'php_minor_version', 'php_release_version',
            'php_version', 'php_version_id', 'directory_separator', 'path_separator',
            'null', 'true', 'false', 'stdin', 'stdout', 'stderr',
            'e_all', 'e_error', 'e_warning', 'e_notice', 'e_strict', 'e_deprecated',
            'sort_regular', 'sort_numeric', 'sort_string', 'sort_locale_string',
            'array_filter_use_both', 'array_filter_use_key',
            'json_throw_on_error', 'json_pretty_print', 'json_unescaped_unicode',
            'preg_split_no_empty', 'preg_set_order',
            'str_pad_left', 'str_pad_right', 'str_pad_both',
        ];

        foreach ($consts as $const) {
            self::$symbols[$const] = SymbolKind::Constant;
        }
    }
}
