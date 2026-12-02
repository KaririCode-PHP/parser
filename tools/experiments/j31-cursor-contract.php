<?php

declare(strict_types=1);

require __DIR__ . '/../quality/bootstrap.php';
require $argv[1];

use KaririCode\Parser\Diagnostic\DiagnosticBag;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Lexer\PhpLexer;
use KaririCode\Parser\Parser\ResourceBudget;
use KaririCode\Parser\Parser\ResourceExhausted;
use KaririCode\Parser\Token\ReferenceCursor;
use KaririCode\Parser\Token\TokenCursor;
use KaririCode\Parser\ValueObject\ResourceLimits;

$tokens = iterator_to_array((new PhpLexer())->tokens('<?php ' . str_repeat('$x = f(1, 2); ', 16)), false);
$hash = hash_init('sha256');
$operations = 0;
foreach ([false, true] as $indexed) {
    foreach ([false, true] as $retain) {
        foreach ([false, true] as $limited) {
            for ($seed = 0; $seed < 16; ++$seed) {
                mt_srand(19341 + $seed);
                $bags = [new DiagnosticBag(), new DiagnosticBag()];
                $pulls = [0, 0];
                $checks = [0, 0];
                $cursors = [];
                foreach ([ReferenceCursor::class, TokenCursor::class] as $i => $class) {
                    $limits = new ResourceLimits(isCancelled: static function () use (&$checks, $i): bool {
                        ++$checks[$i];

                        return false;
                    });
                    $budget = $limited ? new ResourceBudget($limits, $bags[$i]) : null;
                    $gen = (static function () use ($tokens, &$pulls, $i): Generator {
                        foreach ($tokens as $token) {
                            ++$pulls[$i];
                            yield $token;
                        }
                    })();
                    $cursors[] = $indexed ? $class::fromTokens($tokens, $bags[$i], $budget, $retain) : new $class($gen, $bags[$i], $budget, $retain);
                }
                $marks = [];
                for ($n = 0; $n < 1200; ++$n) {
                    $op = mt_rand(0, 9);
                    $offset = mt_rand(-8, 24);
                    $kind = [TokenKind::Variable, TokenKind::Assign, TokenKind::Eof, TokenKind::Semicolon][mt_rand(0, 3)];
                    if (($op === 7 || $op === 8) && $marks === []) {
                        $op = 6;
                    }
                    if ($op === 6 && count($marks) >= 8) {
                        $op = 7;
                    }
                    $mark = $marks === [] ? 0 : $marks[array_key_last($marks)];
                    $out = [];
                    foreach ($cursors as $i => $cursor) {
                        $value = match ($op) {
                            0 => $cursor->peek($offset),
                            1 => $cursor->consume(),
                            2 => $cursor->expect($kind),
                            3 => $cursor->match($kind),
                            4 => $cursor->check($kind),
                            5 => $cursor->current(),
                            6 => $cursor->mark(),
                            7 => $cursor->restore($mark),
                            8 => $cursor->commit(),
                            9 => $cursor->previous(),
                        };
                        $out[] = serialize([$value, $cursor->position(), $cursor->bufferedCount(), $bags[$i]->all(), $bags[$i]->isTruncated(), $pulls[$i], $checks[$i]]);
                    }
                    if ($out[0] !== $out[1]) {
                        throw new RuntimeException("Cursor divergence at $indexed/$retain/$limited/$seed/$n/$op");
                    }
                    if ($op === 6) {
                        $marks[] = $cursors[0]->position();
                    } elseif ($op === 7 || $op === 8) {
                        array_pop($marks);
                    }
                    hash_update($hash, $out[0]);
                    ++$operations;
                }
            }
        }
    }
}
foreach ([ReferenceCursor::class, TokenCursor::class] as $class) {
    $bag = new DiagnosticBag();
    $checks = 0;
    $budget = new ResourceBudget(new ResourceLimits(isCancelled: static function () use (&$checks): bool {
        ++$checks;

        return $checks === 1;
    }), $bag);
    $cursor = $class::fromTokens(array_fill(0, 600, $tokens[1]), $bag, $budget, false);
    try {
        for ($i = 0; $i < 512; ++$i) {
            $cursor->match($tokens[1]->kind);
        }
        throw new RuntimeException('Budgeted double-read checkpoint lost');
    } catch (ResourceExhausted) {
        if ($cursor->position() !== 511 || $checks !== 1 || $bag->count() !== 1) {
            throw new RuntimeException('Checkpoint location changed');
        }
    }
}
echo json_encode(['operations' => $operations, 'digest' => hash_final($hash), 'checkpoint' => 'exact'], JSON_THROW_ON_ERROR), PHP_EOL;
