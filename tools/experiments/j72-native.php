<?php

declare(strict_types=1);

use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;

/** Trusted local research library only; not a public API or release artifact. */
final class J72NativeLexer
{
    private static ?FFI $ffi = null;
    private static ?FFI\CData $buffer = null;
    private static ?array $kinds = null;
    private static bool $disabled = false;
    private static int $width = 28;
    private static string $format = 'V7';
    private static int $sourceMax = 65536;
    public static int $hits = 0;
    public static int $misses = 0;

    public static function collect(string $source, int $cap = 16384): ?array
    {
        if (strlen($source) > self::$sourceMax || $cap < 1 || $cap > 16384 || self::$disabled) {
            ++self::$misses;
            return null;
        }
        if (self::$ffi === null) {
            try {
                if (pack('L', 1) !== pack('V', 1)) {
                    throw new RuntimeException('Unsupported byte order');
                }
                $compact = getenv('J72_RECORD_MODE') === 'compact';
                $word = $compact ? 'uint16_t' : 'uint32_t';
                $library = $compact ? 'liblexer-compact.so' : 'liblexer.so';
                self::$width = $compact ? 14 : 28;
                self::$format = $compact ? 'v7' : 'V7';
                self::$sourceMax = $compact ? 65535 : 65536;
                self::$ffi = FFI::cdef("uint32_t kc_lexer_abi(void); int32_t kc_lex(const char *, uint32_t, {$word} *, uint32_t);", dirname(__DIR__, 2) . '/build/j72/' . $library);
                if (self::$ffi->kc_lexer_abi() !== ($compact ? 0x4b430702 : 0x4b430701)) {
                    throw new RuntimeException('ABI mismatch');
                }
                self::$buffer = FFI::new($word . '[114688]');
                self::$kinds = TokenKind::cases();
                $manifest = json_decode(file_get_contents(dirname(__DIR__, 2) . '/build/j72/kinds.json'), true, flags: JSON_THROW_ON_ERROR);
                if ($manifest !== array_map(static fn(TokenKind $k): string => $k->name, self::$kinds)) {
                    throw new RuntimeException('Kind table drift');
                }
            } catch (Throwable) {
                self::$disabled = true;
                ++self::$misses;
                return null;
            }
        }
        if (strlen($source) > self::$sourceMax) {
            ++self::$misses;

            return null;
        }
        $n = self::$ffi->kc_lex($source, strlen($source), self::$buffer, $cap);
        if ($n <= 0 || $n > $cap) {
            ++self::$misses;
            return null;
        }
        $data = FFI::string(FFI::cast('char *', FFI::addr(self::$buffer[0])), $n * self::$width);
        $result = [];
        $last = 0;
        for ($i = 0; $i < $n; ++$i) {
            $r = unpack(self::$format, $data, $i * self::$width);
            if ($r === false || !isset(self::$kinds[$r[1]]) || $r[2] < $last || $r[3] < $r[2] || $r[3] > strlen($source)) {
                throw new RuntimeException('Invalid native record');
            }
            $kind = self::$kinds[$r[1]];
            if (($i === $n - 1) !== ($kind === TokenKind::Eof)) {
                throw new RuntimeException('Invalid EOF record');
            }
            $result[] = new Token($kind, substr($source, $r[2], $r[3] - $r[2]), new Span(
                new Position($r[4], $r[5], $r[2]),
                new Position($r[6], $r[7], $r[3]),
            ));
            $last = $r[3];
        }
        if ($last !== strlen($source)) {
            throw new RuntimeException('Incomplete native stream');
        }
        ++self::$hits;
        return $result;
    }
}
