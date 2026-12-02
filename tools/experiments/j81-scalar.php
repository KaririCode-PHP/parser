<?php

declare(strict_types=1);

require_once __DIR__ . '/j73-prepend.php';

use KaririCode\Parser\Enum\TokenKind;

final class J81ScalarLexer
{
    private static ?array $kinds = null;
    private static bool $disabled = false;

    public static function collect(string $source, int $cap = 16384): ?array
    {
        if (self::$disabled || strlen($source) > 65535 || $cap < 1 || $cap > 16384) {
            return null;
        }
        if (self::$kinds === null) {
            if (!extension_loaded('kc_scalar_research') || !function_exists('kc_research_collect_scalar')) {
                self::$disabled = true;

                return null;
            }
            self::$kinds = TokenKind::cases();
        }

        return kc_research_collect_scalar($source, $cap, self::$kinds);
    }
}
