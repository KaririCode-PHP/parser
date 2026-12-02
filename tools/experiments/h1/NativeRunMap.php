<?php

declare(strict_types=1);

namespace KaririCode\Parser\Lexer;

/** Research-only, optional local FFI bridge. No library runtime dependency. */
final class NativeRunMap
{
    public static function build(string $source): ?string
    {
        $size = strlen($source);
        $path = getenv('KC_RUNS_LIBRARY');
        if ($size === 0 || $size > 1048576 || $path === false || !class_exists(\FFI::class)) {
            return null;
        }
        try {
            static $ffi = null;
            $ffi ??= \FFI::cdef('uint32_t kc_runs_abi(void); int kc_runs(const char *, size_t, unsigned char *, size_t);', $path);
            if ($ffi->kc_runs_abi() !== 1) {
                return null;
            }
            $out = $ffi->new('unsigned char[' . $size . ']');
            if ($ffi->kc_runs($source, $size, $out, $size) !== 0) {
                return null;
            }

            return \FFI::string($out, $size);
        } catch (\Throwable) {
            return null;
        }
    }
}
