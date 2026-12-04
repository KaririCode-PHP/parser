<?php

declare(strict_types=1);

namespace KaririCode\Parser\Attribute;

/**
 * Marks a class or method with the grammar and PHP version its source is
 * written for, for tools that choose how to parse annotated code; the parser
 * itself does not read it.
 *
 * Preconditions: `$grammar` names a grammar registered in GrammarRegistry;
 * `$phpVersion` is a version such as "8.4".
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     #[ParseWith(grammar: 'php', phpVersion: '8.4')]
 *     final class TemplateCompiler { }
 *
 * References: SPEC-003 §P4. ARFA 1.3 P4: grammars behind one contract.
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final readonly class ParseWith
{
    public function __construct(
        public string $grammar = 'php',
        public string $phpVersion = '8.4',
    ) {}
}
