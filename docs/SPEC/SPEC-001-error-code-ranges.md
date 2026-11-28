# SPEC-001: Error Code Ranges

**Version:** 4.0  
**Status:** Active  
**ARFA revision:** 1.3  
**Date:** 2026-03-07

---

## 1. Purpose

Every diagnostic emitted by `KaririCode\Parser` carries a numeric error code.
This SPEC defines:

- The allocation of the 9000–9999 range to this component
- The sub-range assignments per pipeline pass
- All currently assigned codes with their semantics
- Governance rules for adding new codes
- Enforcement mechanisms

The numeric code is the stable, language-neutral identifier for a diagnostic.
The human-readable message is localised; the code is not. IDE integrations,
CI annotations, and `@suppress` directives reference codes, not messages.

---

## 2. Range allocation in the KaririCode ecosystem

Each KaririCode component owns a non-overlapping error code range. The
assignment is recorded in `composer.json` under `extra.kariricode.error-code-range`
and in the `KaririCode\Contract\ErrorCodeRegistry` (contract package).

| Component | Range | Package |
|-----------|-------|---------|
| ProcessorPipeline | 1000–1999 | kariricode/processor-pipeline |
| EventDispatcher | 2000–2099 | kariricode/event-dispatcher |
| CircuitBreaker | 2100–2199 | kariricode/circuit-breaker |
| AsyncHelper | 2200–2299 | kariricode/async-helper |
| EventLoop | 2300–2399 | kariricode/event-loop |
| Async | 2400–2499 | kariricode/async |
| Queue | 2500–2599 | kariricode/queue |
| Cache | 3000–3499 | kariricode/cache |
| Configurator | 3500–3999 | kariricode/configurator |
| Logging | 4000–4099 | kariricode/logging |
| Validator | 5000–5999 | kariricode/validator |
| Sanitizer | 6000–6999 | kariricode/sanitizer |
| Transformer | 7000–7499 | kariricode/transformer |
| Normalizer | 7500–7999 | kariricode/normalizer |
| Serializer | 8000–8099 | kariricode/serializer |
| Mapper | 8100–8199 | kariricode/mapper |
| RateLimiter | 8300–8399 | kariricode/rate-limiter |
| DependencyInjection | 8400–8499 | kariricode/dependency-injection |
| DataFlow | 8500–8599 | kariricode/data-flow |
| **Parser** | **9000–9999** | kariricode/parser |

`KaririCode\Parser` is allocated the 9000–9999 range (1 000 codes).
This range is intentionally large — it must accommodate the full taxonomy of
lexical, syntactic, semantic, and type-checking diagnostics for a
general-purpose PHP parser.

---

## 3. Sub-range assignments by pass

| Sub-range | Pass | Rationale |
|-----------|------|-----------|
| 9000–9099 | Lexer | Lexical errors: invalid characters, unterminated literals; 100 codes covers all expected lexeme-level anomalies |
| 9100–9199 | Parser / Syntax | Syntax errors including CPCT+ repair hints; 100 codes for all production-level failures |
| 9200–9299 | Binder / Name resolution | Undefined symbols, duplicate declarations, scope violations |
| 9300–9399 | TypeChecker | Type mismatch, readonly/hook violations, variance errors |
| 9400–9499 | Grammar / Plugin | Custom grammar registration errors; reserved for `GrammarRegistry` consumers |
| 9500–9999 | Reserved | Future passes: flow analysis, constant folding, inter-file type inference |

---

## 4. Assigned codes

### 4.1 Lexer (9000–9099)

| Code | Severity | Trigger | Message template |
|------|----------|---------|-----------------|
| 9001 | Error | Unterminated string literal (closing `"` or `'` not found before EOF) | `Unterminated string literal starting at line {line}` |
| 9002 | Error | Unterminated heredoc/nowdoc (closing label not found) | `Unterminated heredoc '{label}' starting at line {line}` |
| 9003 | Error | Invalid character in source (not valid UTF-8, not a valid PHP token) | `Invalid character U+{hex} at {line}:{col}` |
| 9004 | Error | Unterminated block comment (`/*` without `*/`) | `Unterminated block comment starting at {line}:{col}` |
| 9005 | Warning | Invalid escape sequence in string (e.g., `\q`) | `Invalid escape sequence '{seq}' in string at {line}:{col}` |
| 9006 | Info | Non-breaking space (U+00A0) used as whitespace | `Non-breaking space at {line}:{col} may cause unexpected behaviour` |
| 9050 | Error | Heredoc identifier contains invalid characters | `Invalid heredoc identifier '{label}' at {line}:{col}` |

### 4.2 Parser / Syntax (9100–9199)

| Code | Severity | Trigger | Message template |
|------|----------|---------|-----------------|
| 9100 | Hint | Single-token repair applied by ErrorRecovery (ADR-002) | `Repair: delete '{lexeme}'` / `Repair: insert {Kind} before '{lexeme}'` |
| 9101 | Error | Unexpected token (no repair found) | `Unexpected '{lexeme}' ({kind}), expected {expected} at {line}:{col}` |
| 9102 | Error | Unrecoverable syntax error (parser reached EOF unexpectedly) | `Unexpected end of file; expected {expected}` |
| 9103 | Error | Cascade-suppressed secondary error (demoted from Error) | `(cascade) {original_message}` |
| 9110 | Error | Missing semicolon at statement boundary | `Missing ';' after statement at {line}:{col}` |
| 9111 | Error | Unexpected closing delimiter | `Unexpected '{delimiter}' at {line}:{col}` |
| 9120 | Error | Unparenthesized nested full ternary (PHP 8 compile error) | ``Unparenthesized `a ? b : c ? d : e` is not supported`` |
| 9121 | — | *Reserved, never emitted.* Chained `instanceof` is valid PHP (verified with `php -l` 8.4.12) | — |
| 9122 | Error | Chained non-associative operator (`1 < 2 > 1`, `$a == $b == $c`) | `Operator '{op}' is non-associative and cannot be chained` |
| 9123 | Error | Empty array element outside a destructuring target (`['a', , 'b']`) | `Cannot use empty array elements in arrays` |
| 9124 | Error | Assignment to a non-assignable expression (constant, literal, parenthesised variable, `array()`) | `Cannot assign to this expression` |
| 9130 | Warning | Deprecated syntax (e.g., `{$var}` string interpolation PHP 8.2) | `Deprecated: {description} at {line}:{col}` |

### 4.3 Binder / Name resolution (9200–9299)

| Code | Severity | Trigger | Message template |
|------|----------|---------|-----------------|
| 9200 | — | *Reserved, not emitted by `NameBinder`*: reporting undefined symbols needs the host's class map (see `NameBinder::isKnownSymbol()`) | — |
| 9201 | Error | Duplicate declaration in same scope | `Duplicate {kind} declaration '{name}' at {line}:{col}; first defined at {firstLine}:{firstCol}` |
| 9202 | Error | `use` import conflicts with existing name in scope | `Import '{alias}' conflicts with existing {kind} '{name}' at {line}:{col}` |
| 9210 | Warning | `use` import never referenced | `Unused import '{fqn}' at {line}:{col}` |
| 9220 | Error | `$this` used outside instance method | `'$this' is not available in this context at {line}:{col}` |
| 9221 | Error | `self`, `parent`, `static` used outside class body | `'{keyword}' is not available outside a class body at {line}:{col}` |

### 4.4 TypeChecker (9300–9399)

| Code | Severity | Trigger | Message template |
|------|----------|---------|-----------------|
| 9300 | Error | Generic type mismatch | `Type mismatch: expected {expected}, got {actual} at {line}:{col}` |
| 9310 | Error | `&get` + `set` on backed property (PHP 8.4) | `Property '{name}': '&get' and 'set' cannot coexist on a backed property at {line}:{col}` |
| 9311 | Error | `readonly` + any hook (PHP 8.4) | `Property '{name}': 'readonly' properties cannot have hooks at {line}:{col}` |
| 9312 | Error | `set` hook `$value` type not contravariant | `Hook 'set' parameter type '{actual}' must be contravariant with property type '{declared}' at {line}:{col}` |
| 9313 | Error | `__PROPERTY__` outside hook body | `'__PROPERTY__' is only valid inside a property hook body at {line}:{col}` |
| 9314 | Error | Abstract hook in non-abstract class | `Abstract hook on property '{name}' requires class to be abstract at {line}:{col}` |
| 9320 | Warning | Property assigned in constructor but not declared (PHP 8.2 dynamic properties) | `Dynamic property '{name}' is deprecated (PHP 8.2+) at {line}:{col}` |

### 4.5 Grammar / Plugin (9400–9499)

| Code | Severity | Trigger | Message template |
|------|----------|---------|-----------------|
| 9400 | Error | Grammar registration failed (duplicate grammar ID) | `Grammar '{id}' is already registered in GrammarRegistry` |
| 9401 | Info | Unreachable statement detected by Optimizer pass | `Unreachable statement at {line}:{col}` |
| 9402 | Warning | Grammar conflict: two registered grammars claim the same token kind | `Grammar conflict for token '{kind}' between '{grammarA}' and '{grammarB}'` |

---

## 5. Severity levels

| Level | Code | Meaning | IDE rendering |
|-------|------|---------|--------------|
| `Error` | E | Prevents valid PHP execution | Red underline |
| `Warning` | W | Valid PHP but likely incorrect | Yellow underline |
| `Info` | I | Informational (style, deprecation hints) | Blue underline |
| `Hint` | H | CPCT+ repair applied silently; actionable suggestion | Faded annotation |

`Hint` does not appear in `DiagnosticBag::errors()` and does not trigger
early-exit logic. It is surfaced only in LSP code-action responses.

---

## 6. Code uniqueness — invariants and enforcement

### Invariant 1 (Cross-component uniqueness)
No code in range 9000–9999 appears in any other KaririCode component.
Enforced by `KaririCode\Contract\ErrorCodeRegistry::assertNoOverlap()`,
which is called in the ecosystem-level integration test suite.

### Invariant 2 (Intra-component uniqueness)
No two diagnostics within `KaririCode\Parser` share the same code.
Enforced by:

```php
// tests/Conformance/Arfa13ConformanceTest.php
public function testErrorCodeRangesAreDistinct(): void
{
    $codes = DiagnosticCodeCatalogue::all();
    $this->assertSame(count($codes), count(array_unique($codes)));
}
```

### Invariant 3 (Range containment)
All codes emitted at runtime fall within 9000–9999.
Enforced by `DiagnosticBag::add()`:

```php
assert($diagnostic->code >= 9000 && $diagnostic->code <= 9999,
    "Diagnostic code {$diagnostic->code} is outside the Parser range 9000–9999");
```

The `assert()` is compiled away in production (OPcache with `zend.assertions=-1`);
active in tests and development builds.

---

## 7. Governance

### Adding a new code

1. Choose the sub-range appropriate to the pass that emits the diagnostic.
2. Select the next unassigned code in that sub-range.
3. Add the entry to §4 of this SPEC with code, severity, trigger, and
   message template.
4. Add the code as a constant to `src/Diagnostic/DiagnosticCode.php`.
5. Run `Arfa13ConformanceTest::testErrorCodeRangesAreDistinct()` to confirm
   no collision.
6. Reference the new SPEC version in the `CHANGELOG.md` entry.

### Retiring a code

Codes are **never deleted** — they may be marked `@deprecated` in
`DiagnosticCode.php` with the version in which they were last emitted.
Retired codes retain their entries in this SPEC marked `[retired]`.
This preserves the meaning of codes in archived CI logs and user `.suppress`
files.

---

## 8. References

- `src/Diagnostic/DiagnosticCode.php` — compile-time constants for all codes
- `src/Diagnostic/DiagnosticBag.php` — runtime enforcement (ADR-007)
- `tests/Conformance/Arfa13ConformanceTest.php` — `testErrorCodeRangesAreDistinct()`
- `composer.json` — `extra.kariricode.error-code-range: "9000-9999"`
- SPEC-003 §P5 — Continuous Observability (pass-attributed diagnostics)
- ADR-002 — CPCT+ error recovery (codes 9100–9103)
- ADR-003 — PHP 8.4 property hooks (codes 9310–9314)
- ADR-007 — DiagnosticBag O(1) bucket architecture
