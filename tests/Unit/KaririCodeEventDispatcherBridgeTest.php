<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\PassKind;
use KaririCode\Parser\Event\PassCompleted;
use KaririCode\Parser\Integration\KaririCodeEventDispatcherBridge;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Core\Semantic\NameBinder;
use KaririCode\Parser\Core\Semantic\PhpTypeChecker;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class KaririCodeEventDispatcherBridgeTest extends TestCase
{
    #[Test]
    public function aResultBecomesOneNamedEventPerTimedPass(): void
    {
        $dispatcher = self::dispatcher();
        $result     = (new PhpParser(new NameBinder(), new PhpTypeChecker()))->parse('<?php $x = ;', new ParseConfig(optimize: true));

        (new KaririCodeEventDispatcherBridge($dispatcher))->emitResult($result);

        $passes = array_map(static fn(PassCompleted $event): PassKind => $event->pass, $dispatcher->events);
        self::assertSame([PassKind::Lex, PassKind::Parse, PassKind::Bind, PassKind::TypeCheck, PassKind::Optimize], $passes);

        foreach ($dispatcher->events as $event) {
            self::assertSame($result->timing($event->pass), $event->durationMs);
            self::assertSame(\count($result->diagnostics->forPass($event->pass)), $event->diagnosticCount);
        }

        self::assertGreaterThan(0, $dispatcher->events[1]->diagnosticCount, 'the parse error counts for Parse');
    }

    #[Test]
    public function onePassCanBeReportedDirectly(): void
    {
        $dispatcher = self::dispatcher();

        (new KaririCodeEventDispatcherBridge($dispatcher))->emitPassCompleted(PassKind::Parse, 1.5, 2);

        self::assertEquals([new PassCompleted(pass: PassKind::Parse, durationMs: 1.5, diagnosticCount: 2)], $dispatcher->events);
    }

    #[Test]
    public function withoutADispatcherNothingHappens(): void
    {
        (new KaririCodeEventDispatcherBridge())->emitPassCompleted(PassKind::Lex, 0.1, 0);
        (new KaririCodeEventDispatcherBridge(new \stdClass()))->emitPassCompleted(PassKind::Lex, 0.1, 0);

        $this->addToAssertionCount(1);
    }

    /** @return object{events: list<PassCompleted>} */
    private static function dispatcher(): object
    {
        return new class {
            /** @var list<PassCompleted> */
            public array $events = [];

            public function dispatch(object $event): object
            {
                if ($event instanceof PassCompleted) {
                    $this->events[] = $event;
                }

                return $event;
            }
        };
    }
}
