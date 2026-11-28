<?php

declare(strict_types=1);

namespace KaririCode\Parser\Tests\Unit;

use KaririCode\Parser\AST\Stmt\BlockNode;
use KaririCode\Parser\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use PHPUnit\Framework\TestCase;

final class ParserTest extends TestCase
{
    private PhpParser $parser;

    protected function setUp(): void
    {
        $this->parser = new PhpParser();
    }

    public function testParsesEmptyFile(): void
    {
        $result = $this->parser->parse('<?php', new ParseConfig(bind: false, typeCheck: false));

        $this->assertFalse($result->hasErrors());
        $this->assertInstanceOf(BlockNode::class, $result->ast);
    }

    public function testParsesSimpleExpression(): void
    {
        $result = $this->parser->parse('<?php $x = 1 + 2;', new ParseConfig(bind: false, typeCheck: false));

        $this->assertFalse($result->hasErrors());
        $this->assertInstanceOf(BlockNode::class, $result->ast);
        $this->assertNotEmpty($result->ast->children());
    }

    public function testParsesIfStatement(): void
    {
        $result = $this->parser->parse('<?php if ($x) { echo 1; }', new ParseConfig(bind: false, typeCheck: false));

        $this->assertFalse($result->hasErrors());
    }

    public function testParsesReturnStatement(): void
    {
        $result = $this->parser->parse('<?php return 42;', new ParseConfig(bind: false, typeCheck: false));

        $this->assertFalse($result->hasErrors());
    }

    public function testPassTimingsRecorded(): void
    {
        $result = $this->parser->parse('<?php $x = 1;', new ParseConfig(bind: false, typeCheck: false));

        $this->assertArrayHasKey('Lex', $result->passTimings);
        $this->assertArrayHasKey('Parse', $result->passTimings);
    }
}
