<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject {
    final class Position
    {
        public static int $live = 0;
        public static int $calls = 0;
        public static int $fail = -1;
        private bool $counted = false;

        public function __construct(public int $line, public int $column, public int $offset)
        {
            if (++self::$calls === self::$fail) {
                throw new \RuntimeException('position sentinel');
            }
            ++self::$live;
            $this->counted = true;
        }

        public function __destruct()
        {
            if ($this->counted) {
                --self::$live;
            }
        }
    }

    final class Span
    {
        public static int $live = 0;
        public static int $calls = 0;
        public static int $fail = -1;
        private bool $counted = false;

        public function __construct(public Position $start, public Position $end)
        {
            if (++self::$calls === self::$fail) {
                throw new \RuntimeException('span sentinel');
            }
            ++self::$live;
            $this->counted = true;
        }

        public function __destruct()
        {
            if ($this->counted) {
                --self::$live;
            }
        }
    }

    final class Token
    {
        public static int $live = 0;
        public static int $calls = 0;
        public static int $fail = -1;
        private bool $counted = false;

        public function __construct(public \KaririCode\Parser\Enum\TokenKind $kind, public string $lexeme, public Span $span)
        {
            if (++self::$calls === self::$fail) {
                throw new \RuntimeException('token sentinel');
            }
            ++self::$live;
            $this->counted = true;
        }

        public function __destruct()
        {
            if ($this->counted) {
                --self::$live;
            }
        }
    }
}

namespace {
    require __DIR__ . '/../../vendor/autoload.php';

    use KaririCode\Parser\Enum\TokenKind;
    use KaririCode\Parser\ValueObject\Position;
    use KaririCode\Parser\ValueObject\Span;
    use KaririCode\Parser\ValueObject\Token;

    $classes = [Position::class => 'position sentinel', Span::class => 'span sentinel', Token::class => 'token sentinel'];
    $kinds = TokenKind::cases();
    $source = '<?php $x = 42;';
    $normal = kc_research_collect($source, 16384, $kinds);
    if ($normal === null || count($normal) < 3) {
        throw new RuntimeException('No admitted normal result');
    }
    unset($normal);
    $normalCalls = [];
    foreach ($classes as $class => $_) {
        $normalCalls[$class] = $class::$calls;
    }
    foreach ($classes as $class => $message) {
        // Fail early, after a partial result, and on the final token.
        $max = $normalCalls[$class];
        foreach ([1, 2, $max] as $fail) {
            foreach ($classes as $reset => $_) {
                $reset::$calls = 0;
                $reset::$fail = -1;
            }
            $class::$fail = $fail;
            try {
                $unexpected = kc_research_collect($source, 16384, $kinds);
                throw new LogicException('Constructor failure escaped');
            } catch (RuntimeException $e) {
                if ($e->getMessage() !== $message) {
                    throw $e;
                }
                // The trace may legitimately own constructor arguments until
                // the exception is released (zend.exception_ignore_args=0).
                unset($e);
            }
            gc_collect_cycles();
            foreach ($classes as $check => $_) {
                if ($check::$live !== 0) {
                    throw new LogicException('Object ownership imbalance: ' . $class . ':' . $fail . ':' . $check . ':' . $check::$live);
                }
            }
            $class::$fail = -1;
            $normal = kc_research_collect($source, 16384, $kinds);
            if ($normal === null) {
                throw new LogicException('Recovery failed');
            }
            unset($normal);
        }
    }
    echo "Constructor exception cleanup: nine failure points passed\n";
}
