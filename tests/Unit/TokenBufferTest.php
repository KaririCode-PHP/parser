<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Token\TokenBuffer;
use KaririCode\Parser\ValueObject\Position;
use KaririCode\Parser\ValueObject\Span;
use KaririCode\Parser\ValueObject\Token;
use PHPUnit\Framework\TestCase;

final class TokenBufferTest extends TestCase
{
    private function makeToken(string $lexeme): Token
    {
        $pos = new Position(1, 0, 0);
        return new Token(TokenKind::Identifier, $lexeme, new Span($pos, $pos));
    }

    public function testPushAndGet(): void
    {
        $buffer = new TokenBuffer(3);
        $buffer->push($this->makeToken('a'));
        $buffer->push($this->makeToken('b'));

        $this->assertSame('a', $buffer->get(0)?->lexeme);
        $this->assertSame('b', $buffer->get(1)?->lexeme);
        $this->assertSame(2, $buffer->count());
    }

    public function testCircularOverflow(): void
    {
        $buffer = new TokenBuffer(3);
        $buffer->push($this->makeToken('a'));
        $buffer->push($this->makeToken('b'));
        $buffer->push($this->makeToken('c'));
        $buffer->push($this->makeToken('d')); // evicts 'a'

        $this->assertSame(3, $buffer->count());
        $this->assertSame('b', $buffer->get(0)?->lexeme);
        $this->assertSame('d', $buffer->get(2)?->lexeme);
    }

    public function testClear(): void
    {
        $buffer = new TokenBuffer(3);
        $buffer->push($this->makeToken('a'));
        $buffer->clear();

        $this->assertSame(0, $buffer->count());
        $this->assertNull($buffer->get(0));
    }

    public function testLast(): void
    {
        $buffer = new TokenBuffer(5);
        $buffer->push($this->makeToken('x'));
        $buffer->push($this->makeToken('y'));

        $this->assertSame('y', $buffer->last()?->lexeme);
    }
}
