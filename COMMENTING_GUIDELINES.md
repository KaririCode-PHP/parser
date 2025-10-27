---

## Quality Standards

### Code-to-Documentation Ratio

**Target Ratio**: 1:1 to 1:2

- For every 1 line of code, aim for 1-2 lines of documentation
- Major classes should be 60-70% documentation
- Complex algorithms should be heavily documented
- Simple utilities can have less documentation

### Documentation Density by File Type

| File Type | Documentation % | Example |
|-----------|----------------|---------|
| Core Parsers | 60-70% | MatchExpressionParser |
| Lexers | 55-65% | StreamingLexer |
| AST Nodes | 30-40% | Match_, MatchArm |
| Utilities | 20-30% | Helper classes |
| Tests | 5-10% | Test methods |

### Quality Checklist

Before committing code, verify:

- [ ] Public class has complete PHPDoc (800-1200 lines for major classes)
- [ ] Public methods have examples (3-5 for important methods)
- [ ] Performance metrics documented (when relevant)
- [ ] Algorithm explained (for non-trivial code)
- [ ] Integration examples provided
- [ ] Limitations documented honestly
- [ ] References to specifications included
- [ ] All custom tags used appropriately
- [ ] No redundant comments on obvious code
- [ ] Test names are self-documenting

---

## Conclusion

Premium documentation is not about quantity—it's about **quality**, **depth**, and **usefulness**. Every comment should:

1. **Teach**: Help developers understand concepts
2. **Guide**: Show how to use the code correctly
3. **Warn**: Highlight limitations and gotchas
4. **Reference**: Link to authoritative sources
5. **Perform**: Document performance characteristics

**Goal**: Create code that is as valuable to read as it is to execute.

**Philosophy**: "Code that self-documents AND documentation that teaches."

---

## Additional Resources

- [PHP-FIG PSR-5 PHPDoc Standard](https://github.com/php-fig/fig-standards/blob/master/proposed/phpdoc.md)
- [PHP Manual: Documentation Standards](https://www.php.net/manual/en/about.phpDocumentor.php)
- [Clean Code by Robert C. Martin](https://www.oreilly.com/library/view/clean-code-a/9780136083238/)
- [The Art of Readable Code](https://www.oreilly.com/library/view/the-art-of/9781449318482/)

---

**Last Updated**: 2025-01-27  
**Version**: 1.0.0  
**Maintainer**: Walmir Silva <walmir.silva@kariricode.org>
