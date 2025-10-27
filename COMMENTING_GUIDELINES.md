# 📝 Commenting Guidelines - KaririCode\Parser

## Premium Documentation Philosophy

KaririCode\Parser follows a **premium documentation philosophy**, where comments are not merely descriptive annotations, but rather **integral components of the quality architecture**.

Our documentation approach is inspired by enterprise-grade standards found in critical systems, research papers, and high-quality open-source projects that prioritize maintainability, knowledge transfer, and long-term sustainability.

---

## Table of Contents

- [Premium Documentation Characteristics](#premium-documentation-characteristics)
- [Documentation Standards](#documentation-standards)
- [PHPDoc Structure](#phpdoc-structure)
- [Code Examples](#code-examples)
- [Performance Documentation](#performance-documentation)
- [Technical References](#technical-references)
- [Automatic Preservation](#automatic-preservation)
- [When to Comment](#when-to-comment)
- [When NOT to Comment](#when-not-to-comment)
- [Custom Tags](#custom-tags)
- [Tools & Commands](#tools--commands)
- [Premium Documentation Examples](#premium-documentation-examples)
- [Quality Standards](#quality-standards)

---

## Premium Documentation Characteristics

### 1. Extensive PHPDoc (800-1200 lines)

Major files contain dense PHPDoc with the following sections:

#### **Brief Description** (1-2 lines)
Concise summary of the class/method purpose.
```php
/**
 * Parser for PHP 8.0+ match expressions.
 */
```

#### **Detailed Description** (2-3 paragraphs)
Comprehensive explanation including:
- Concept and architectural context
- Problem being solved
- Design decisions and trade-offs
- Integration with ecosystem
```php
/**
 * Match expressions provide a more powerful and type-safe alternative to switch
 * statements. Unlike switch, match expressions:
 * - Return a value (are expressions, not statements)
 * - Use strict comparison (===)
 * - Don't fall through (no break needed)
 * - Must be exhaustive (or have default)
 * - Can match multiple conditions per arm
 */
```

#### **Performance Metrics** (4+ metrics)
Concrete performance data:
- Parse speed (nanoseconds/microseconds)
- Memory consumption
- Throughput (operations/second)
- Overhead percentages
- Comparison with alternatives
```php
/**
 * ## Performance Characteristics
 * 
 * - **Parse Speed**: ~800ns-1.5μs per match expression
 * - **Memory**: ~600 bytes + O(n) for arms
 * - **Arms Overhead**: ~200 bytes per arm
 * - **Comparison**: Same performance as switch at runtime
 */
```

#### **Algorithm Details**
Step-by-step explanation of implementation:
- Detection phase
- Parsing phase
- Validation phase
- Optimization strategies
```php
/**
 * ## Algorithm Details
 * 
 * **Phase 1: Match Header**
 * 1. Consume `match` keyword
 * 2. Parse subject expression in parentheses
 * 3. Expect opening brace
 * 
 * **Phase 2: Arms Collection**
 * 1. Loop until closing brace
 * 2. For each arm:
 *    - Parse conditions (comma-separated)
 *    - Parse `=>` operator
 *    - Parse body expression
 *    - Optional trailing comma
 * 3. Track default arm presence
 */
```

#### **Integration Examples**
How to integrate with other components:
```php
/**
 * ## Integration with RecursiveDescentParser
 * 
 * ```php
 * // In RecursiveDescentParser::parsePrimaryExpression()
 * if ($this->tokens->match(TokenType::T_MATCH)) {
 *     $parser = new MatchExpressionParser($this->tokens, $this);
 *     return $parser->parseMatch();
 * }
 * ```
 */
```

#### **Limitations & Trade-offs**
Honest documentation of constraints:
```php
/**
 * ## Limitations
 * 
 * - Does NOT validate exhaustiveness (runtime check)
 * - Does NOT optimize conditions (runtime optimization)
 * - Does NOT detect unreachable arms
 * - Maximum arms: unlimited (practical limit ~1000)
 * - Maximum nesting: 10 levels (practical)
 */
```

#### **References**
Links to authoritative sources:
```php
/**
 * ## References
 * 
 * - PHP RFC: Match Expression v2
 *   https://wiki.php.net/rfc/match_expression_v2
 * - PHP Manual: Match Expression
 *   https://www.php.net/manual/en/control-structures.match.php
 * - php-langspec: Match Expression (Section 11.4.4)
 */
```

---

## Documentation Standards

### Class Documentation Template
```php
<?php

declare(strict_types=1);

namespace KaririCode\Parser\Parser;

/**
 * [Brief description - 1-2 lines]
 *
 * [Detailed description - 2-3 paragraphs explaining:
 *  - What it does
 *  - Why it exists
 *  - How it fits into the ecosystem
 *  - Key design decisions]
 *
 * ## [Feature Name] Specification
 *
 * [Specification details with code examples]
 *
 * ## Supported Patterns
 *
 * ### 1. [Pattern Name]
 * ```php
 * [Example code]
 * ```
 *
 * ### 2. [Another Pattern]
 * ```php
 * [Example code]
 * ```
 *
 * [Continue with 8-10 examples total]
 *
 * ## Performance Characteristics
 *
 * - **Parse Speed**: [metric]
 * - **Memory**: [metric]
 * - **Overhead**: [metric]
 * - **Throughput**: [metric]
 *
 * ## Integration with [Component]
 *
 * [How this integrates with other components]
 *
 * ```php
 * [Integration example]
 * ```
 *
 * ## Algorithm Details
 *
 * **Phase 1: [Name]**
 * [Steps]
 *
 * **Phase 2: [Name]**
 * [Steps]
 *
 * ## Error Handling
 *
 * Throws [ExceptionType] for:
 * - [Condition 1]
 * - [Condition 2]
 *
 * ## Limitations
 *
 * - [Limitation 1]
 * - [Limitation 2]
 *
 * ## References
 *
 * - [Source 1 with link]
 * - [Source 2 with link]
 *
 * @package KaririCode\Parser\[Namespace]
 * @author  Walmir Silva <walmir.silva@kariricode.org>
 * @see     [RelatedClass] For [context]
 * @link    [URL to specification]
 * @since   1.0.0
 */
final class ExampleParser
{
    // Implementation
}
```

### Method Documentation Template
```php
/**
 * [Brief description of what method does]
 *
 * [Optional detailed explanation if method is complex]
 *
 * **Example 1: [Use Case Name]**
 * ```php
 * [Example code]
 * // [Expected output/behavior as comment]
 * ```
 *
 * **Example 2: [Another Use Case]**
 * ```php
 * [Example code]
 * // [Expected output/behavior]
 * ```
 *
 * [Continue with 3-5 examples for public methods]
 *
 * **Performance**: [If relevant: ~XXXns per operation]
 *
 * @param Type $param Description
 * @param Type $param2 Description
 * 
 * @return ReturnType Description
 *
 * @throws ExceptionType If [condition]
 *
 * @see RelatedMethod For [related functionality]
 */
public function exampleMethod($param, $param2): ReturnType
{
    // Implementation
}
```

---

## PHPDoc Structure

### Required Elements

#### For Public Classes
- ✅ Brief description (1-2 lines)
- ✅ Detailed description (2-3 paragraphs)
- ✅ Specification section
- ✅ Examples section (8-10 examples)
- ✅ Performance section
- ✅ Integration section
- ✅ Algorithm section
- ✅ Error handling section
- ✅ Limitations section
- ✅ References section
- ✅ Standard tags (@package, @author, @see, @link, @since)

#### For Public Methods
- ✅ Brief description
- ✅ Examples (3-5 for important methods)
- ✅ @param tags with descriptions
- ✅ @return tag with description
- ✅ @throws tags for exceptions
- ✅ Performance notes (when relevant)

#### For Protected/Private Methods
- ✅ Brief description
- ✅ @param and @return tags
- ✅ @throws if applicable
- ⚠️  Examples optional (use judgment)

---

## Code Examples

### Example Structure

Each example should include:

1. **Title**: Clear use case description
2. **Code**: Working, runnable PHP code
3. **Comments**: Expected output or behavior
4. **Context**: When to use this pattern

### Example Format
```php
/**
 * **Example 3: Complex Expressions**
 * ```php
 * $config = match ($env) {
 *     'dev' => ['debug' => true, 'cache' => false],
 *     'prod' => ['debug' => false, 'cache' => true],
 * };
 * // Returns configuration array based on environment
 * ```
 */
```

### Number of Examples

- **Classes**: 8-10 examples covering main use cases
- **Public Methods**: 3-5 examples for important methods
- **Simple Methods**: 1-2 examples or none if trivial
- **Complex Methods**: 5+ examples covering edge cases

---

## Performance Documentation

### When to Include Performance Metrics

Include performance documentation for:
- ✅ Core parsing methods
- ✅ Hot path operations
- ✅ Methods called frequently
- ✅ Resource-intensive operations
- ✅ Methods with performance trade-offs

### Performance Metrics Format
```php
/**
 * ## Performance Characteristics
 * 
 * - **Parse Speed**: ~200-400ns per character
 * - **Memory**: O(n) where n = string length
 * - **Interpolation Overhead**: ~1-2μs per embedded variable
 * - **Complex Expression**: ~5-10μs per expression
 * - **Throughput**: 10,000-15,000 tokens/second
 */
```

### Benchmark Documentation
```php
/**
 * **Performance**: ~800ns-1.5μs per expression
 * 
 * Benchmarked on:
 * - PHP 8.4.0
 * - Intel i7-12700K @ 3.6GHz
 * - 32GB RAM
 * - Ubuntu 22.04
 * 
 * Measured using PHPBench with 1000 iterations.
 */
```

---

## Technical References

### Required References

Include references for:
- ✅ PHP RFCs that introduced the feature
- ✅ php-langspec sections
- ✅ PHP Manual pages
- ✅ Academic papers (if applicable)
- ✅ Related specifications

### Reference Format
```php
/**
 * ## References
 * 
 * - PHP RFC: Asymmetric Visibility
 *   https://wiki.php.net/rfc/asymmetric-visibility-v2
 * - PHP Manual: Property Visibility
 *   https://www.php.net/manual/en/language.oop5.visibility.php
 * - php-langspec: Property Declarations (Section 14.4.1)
 *   https://github.com/php/php-langspec/blob/master/spec/14-classes.md
 * - Research: Type Systems in Dynamic Languages
 *   [Academic paper if relevant]
 * 
 * @see RelatedClass For additional context
 * @link https://wiki.php.net/rfc/feature-name
 */
```

---

## Automatic Preservation

### Configured Linters

All linters are configured to **PRESERVE** premium comments:

#### PHP-CS-Fixer Configuration
```php
// .php-cs-fixer.php
'no_superfluous_phpdoc_tags' => false,      // CRITICAL!
'phpdoc_no_useless_inheritdoc' => false,    // Preserve @inheritdoc
'phpdoc_to_comment' => false,               // Don't convert PHPDoc to comments
'no_empty_phpdoc' => false,                 // Allow detailed PHPDoc
'phpdoc_summary' => false,                  // Don't force periods
'phpdoc_order' => false,                    // Don't reorder tags
'phpdoc_separation' => false,               // Don't separate tags
```

#### PHPStan Configuration
```neon
# phpstan.neon
parameters:
    checkMissingIterableValueType: false
    reportMaybesInMethodSignatures: false
    
    # Allow detailed PHPDoc even when types are in signature
    ignoreErrors:
        - '#PHPDoc tag @param for parameter .* contains unresolvable type#'
        - '#Unused @[a-zA-Z]+ tag#'
```

#### Psalm Configuration
```xml
<!-- psalm.xml -->
<issueHandlers>
    <!-- Don't report "redundant" PHPDoc -->
    <MismatchingDocblockReturnType errorLevel="suppress" />
    <UnusedDocblockParam errorLevel="suppress" />
    
    <!-- Allow custom tags -->
    <InvalidDocblock errorLevel="suppress" />
</issueHandlers>
```

---

## When to Comment

### Always Comment

#### 1. Public Classes
Every public class must have complete PHPDoc:
- Brief and detailed description
- Specification details
- Multiple examples
- Performance metrics
- Integration examples
- References

#### 2. Public Methods
Every public method must have PHPDoc:
- Description
- @param tags with explanations
- @return tag with explanation
- @throws tags for exceptions
- Examples (3-5 for important methods)

#### 3. Complex Algorithms
Any non-trivial algorithm needs:
- Algorithm explanation
- Complexity analysis (Big-O)
- Step-by-step breakdown
- Edge cases

#### 4. Performance-Critical Code
Document performance considerations:
- Benchmarks
- Trade-offs
- Optimization decisions
- Known bottlenecks

#### 5. Design Decisions
Explain architectural choices:
- Why this approach was chosen
- What alternatives were considered
- Trade-offs made
- Future considerations

#### 6. Integration Points
Document how components integrate:
- How to use the component
- What it expects
- What it provides
- Example usage

#### 7. Limitations & Constraints
Be honest about:
- What the code cannot do
- Known issues
- Maximum limits
- Workarounds

---

## When NOT to Comment

### Avoid Comments For

#### 1. Self-Explanatory Code
```php
// ❌ BAD: Obvious comment
// Increment counter
$counter++;

// ✅ GOOD: No comment needed
$counter++;
```

#### 2. Trivial Getters/Setters
```php
// ❌ BAD: Redundant PHPDoc
/**
 * Get the name.
 * 
 * @return string The name
 */
public function getName(): string
{
    return $this->name;
}

// ✅ GOOD: Minimal PHPDoc (or none if property is well-documented)
public function getName(): string
{
    return $this->name;
}
```

#### 3. Obvious Constants
```php
// ❌ BAD
/** @var int Maximum timeout in seconds */
private const MAX_TIMEOUT = 30;

// ✅ GOOD: Name is self-documenting
private const MAX_TIMEOUT_SECONDS = 30;
```

#### 4. Test Methods
```php
// ❌ BAD: Test name already describes what it tests
/**
 * Test that user creation works.
 */
public function testUserCreation(): void
{
    // ...
}

// ✅ GOOD: Descriptive test name, no PHPDoc needed
public function test_creates_user_with_valid_data(): void
{
    // Arrange, Act, Assert
}
```

---

## Custom Tags

### Allowed Custom Tags

KaririCode\Parser recognizes these custom tags:
```php
/**
 * @algorithm Recursive descent with backtracking
 * @benchmark 1-5ms per 1000 lines of code
 * @complexity O(n) where n = number of tokens
 * @performance 10,000+ tokens/second throughput
 * @integration Integrates with RecursiveDescentParser
 * @limitations Maximum nesting depth: 100 levels
 * @detailed [Extended explanation in separate section]
 * @brief [One-line summary]
 */
```

### Tag Descriptions

| Tag | Purpose | Example |
|-----|---------|---------|
| `@algorithm` | Algorithm name/type | `@algorithm Recursive descent` |
| `@benchmark` | Performance benchmark | `@benchmark ~500ns per operation` |
| `@complexity` | Time/space complexity | `@complexity O(n log n)` |
| `@performance` | Performance metrics | `@performance 15K ops/sec` |
| `@integration` | How it integrates | `@integration Works with Parser` |
| `@limitations` | Known limitations | `@limitations Max depth: 100` |
| `@detailed` | Link to detailed docs | `@detailed See section 3.2` |
| `@brief` | One-line summary | `@brief Parses match expressions` |

---

## Tools & Commands

### Verify Formatting (Preserves Comments)
```bash
# Check formatting without modifying
make format-dry

# Apply formatting (safe for premium comments)
make format
```

### Run Static Analysis (Ignores Premium PHPDoc)
```bash
# Run all analysis tools
make analyse

# Individual tools
make phpstan
make psalm
make cs-check
```

### Check Quality Without Breaking Documentation
```bash
# Run complete quality check
make check

# Run CI pipeline (safe for comments)
make ci
```

### All Commands Preserve Premium Comments

The following commands are **SAFE** and will **NOT** remove or modify documentation:
```bash
make test              # Tests don't touch comments
make coverage          # Coverage doesn't modify files
make lint              # Linting checks syntax only
make cs-check          # Checks style, doesn't modify
make format            # Configured to preserve PHPDoc
make analyse           # Configured to allow detailed docs
make ci                # All CI checks preserve comments
```

---

## Premium Documentation Examples

### Reference Files

Study these files for premium documentation examples:

#### **StreamingLexer.php**
- **Total Lines**: ~1,850
- **Documentation**: ~1,100 lines (60%)
- **Code**: ~750 lines (40%)
- **Examples**: 12 practical examples
- **Performance Metrics**: 6 benchmark sections

**Location**: `src/Lexer/StreamingLexer.php`

#### **MatchExpressionParser.php**
- **Total Lines**: ~900
- **Documentation**: ~630 lines (70%)
- **Code**: ~270 lines (30%)
- **Examples**: 10 match expression examples
- **Performance Metrics**: 4 sections

**Location**: `src/Parser/MatchExpressionParser.php`

#### **EnumParser.php**
- **Total Lines**: ~1,100
- **Documentation**: ~715 lines (65%)
- **Code**: ~385 lines (35%)
- **Examples**: 8 enum pattern examples
- **Integration Examples**: 5 sections

**Location**: `src/Parser/EnumParser.php`

#### **StringInterpolationParser.php**
- **Total Lines**: ~1,200
- **Documentation**: ~840 lines (70%)
- **Code**: ~360 lines (30%)
- **Examples**: 15 interpolation examples
- **Algorithm Details**: 3 phases documented

**Location**: `src/Lexer/StringInterpolationParser.php`

### Common Patterns in Premium Documentation

#### Pattern 1: Specification Section
```php
/**
 * ## PHP 8.2 DNF Type Specification
 *
 * DNF (Disjunctive Normal Form) is a standardized way to write boolean logic:
 * - **Disjunction**: OR operation (|)
 * - **Conjunction**: AND operation (&)
 * - **DNF**: OR of ANDs = (A & B) | (C & D)
 *
 * In type declarations:
 * ```php
 * (Type1 & Type2) | (Type3 & Type4)
 * ```
 */
```

#### Pattern 2: Examples Section
```php
/**
 * ## Supported Patterns
 *
 * ### 1. Simple Value Matching
 * ```php
 * $message = match ($status) {
 *     'draft' => 'Draft',
 *     'published' => 'Published',
 * };
 * ```
 *
 * ### 2. Multiple Conditions
 * ```php
 * $category = match ($code) {
 *     200, 201, 204 => 'success',
 *     400, 401, 403 => 'client_error',
 * };
 * ```
 */
```

#### Pattern 3: Performance Section
```php
/**
 * ## Performance Characteristics
 *
 * - **Parse Speed**: ~300-500ns per DNF type
 * - **Memory**: ~400 bytes per DNF node
 * - **Validation Overhead**: O(n) where n = number of types
 * - **Runtime Check**: Same as union/intersection
 */
```

#### Pattern 4: Integration Section
```php
/**
 * ## Integration with RecursiveDescentParser
 *
 * ```php
 * // In RecursiveDescentParser::parseType()
 * if ($this->isDnfType()) {
 *     $parser = new DnfTypeParser($this->tokens);
 *     return $parser->parseDnfType();
 * }
 * ```
 */
```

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
