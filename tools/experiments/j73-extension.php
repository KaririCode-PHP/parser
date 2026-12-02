<?php

declare(strict_types=1);

use KaririCode\Parser\Enum\TokenKind;

/** Experimental adapter; no implicit load or user-supplied library path. */
final class J73ExtensionLexer
{
    private static ?array $kinds = null;
    private static bool $disabled = false;

    public static function collect(string $source, int $cap = 16384): ?array
    {
        if (self::$disabled || strlen($source) > 65535 || $cap < 1 || $cap > 16384) {
            return null;
        }
        if (self::$kinds === null) {
            if (!extension_loaded('kc_lexer_research') || !function_exists('kc_research_collect')) {
                self::$disabled = true;

                return null;
            }
            self::$kinds = TokenKind::cases();
        }

        return kc_research_collect($source, $cap, self::$kinds);
    }
}
