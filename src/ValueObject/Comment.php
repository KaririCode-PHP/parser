<?php

declare(strict_types=1);

namespace KaririCode\Parser\ValueObject;

/**
 * Holds one source comment: its text exactly as written and where it
 * starts. A doc comment is one PHP's scanner reads as T_DOC_COMMENT, the
 * kind reflection binds to a declaration.
 *
 * Preconditions: text is the comment as it appears in the source, from its
 * opening `//`, `#` or `/*` to its end; a line comment excludes the line
 * break or close tag that ends it. Line is 1-based; column and offset count
 * bytes from 0, as Position does.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Parser\Core\Parser\PhpParser;
 *
 * $doc = '/** Charges the order. *' . '/';   // split so it does not end this docblock
 * $source = "<?php\n{$doc}\nfunction charge() {}";
 * $function = (new PhpParser())->parse($source)->ast?->children()[0];
 *
 * $comment = $function?->docComment();
 *
 * assert($comment?->text === $doc);
 * assert($comment->isDoc() && $comment->span()->start->line === 2);
 * ```
 *
 * References: ADR-015 (comments in the AST); the Zend scanner opens
 * T_DOC_COMMENT on `/**` followed by whitespace. ARFA 1.3 P1: values.
 *
 * @api
 */
final readonly class Comment
{
    public function __construct(
        public string $text,
        public int $line,
        public int $column,
        public int $offset,
    ) {}

    /** The source range the comment covers, built on each call. */
    public function span(): Span
    {
        $length  = \strlen($this->text);
        $newline = \strrpos($this->text, "\n");
        $end     = $newline === false
            ? new Position(line: $this->line, column: $this->column + $length, offset: $this->offset + $length)
            : new Position(line: $this->line + \substr_count($this->text, "\n"), column: $length - $newline - 1, offset: $this->offset + $length);

        return new Span(new Position(line: $this->line, column: $this->column, offset: $this->offset), $end);
    }

    /** `/**` followed by a space, tab or line break, as PHP's scanner decides. */
    public function isDoc(): bool
    {
        return \str_starts_with($this->text, '/**') && \in_array(needle: $this->text[3] ?? '', haystack: [' ', "\t", "\n", "\r"], strict: true);
    }
}
