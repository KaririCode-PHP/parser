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
 * ```php
 * use KaririCode\Parser\Attribute\ParseWith;
 *
 * #[ParseWith(grammar: 'php', phpVersion: '8.5')]
 * final class TemplateCompiler {}
 *
 * $attribute = (new ReflectionClass(TemplateCompiler::class))->getAttributes(ParseWith::class)[0];
 * $declared = $attribute->newInstance();
 * assert($declared->grammar === 'php' && $declared->phpVersion === '8.5');
 * ```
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
