<?php

declare(strict_types=1);

require_once __DIR__ . '/j73-prepend.php';

use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\ValueObject\Token;

/** Immutable request-local packed records; no external binary path. */
final class J82Buffer
{
    private static ?array $kinds = null;

    private function __construct(
        private readonly string $source,
        private readonly string $packed,
        public readonly int $count,
    ) {}

    public static function scan(string $source, int $cap = 16384): ?self
    {
        if (!extension_loaded('kc_buffer_research') || !function_exists('kc_research_buffer')
            || strlen($source) > 65535 || $cap < 1 || $cap > 16384) {
            return null;
        }
        $packed = kc_research_buffer($source, $cap);
        if ($packed === null) {
            return null;
        }
        if (strlen($packed) === 0 || strlen($packed) % 14 !== 0) {
            throw new LogicException('Invalid record buffer');
        }
        if (self::$kinds === null) {
            $kinds = TokenKind::cases();
            $expected = json_decode(file_get_contents(__DIR__ . '/../../build/j72/kinds.json'), true, flags: JSON_THROW_ON_ERROR);
            if (array_map(static fn (TokenKind $kind): string => $kind->name, $kinds) !== $expected) {
                return null;
            }
            self::$kinds = $kinds;
        }

        return new self($source, $packed, intdiv(strlen($packed), 14));
    }

    public function kindAt(int $index): TokenKind
    {
        if ($index < 0 || $index >= $this->count) {
            return TokenKind::Eof;
        }
        $offset = $index * 14;
        $id = ord($this->packed[$offset]) | (ord($this->packed[$offset + 1]) << 8);

        return self::$kinds[$id] ?? throw new LogicException('Unknown native token kind');
    }

    public function tokenAt(int $index): Token
    {
        $kind = $this->kindAt($index);
        $token = kc_research_token_at($this->source, $this->packed, $index, $kind);

        return $token ?? throw new LogicException('Invalid native token materialization');
    }

    public function all(): array
    {
        $tokens = [];
        for ($i = 0; $i < $this->count; ++$i) {
            $tokens[] = $this->tokenAt($i);
        }

        return $tokens;
    }
}
