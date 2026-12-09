# Architectural Trade-Offs & The PHP 8.4 Tracing JIT Pareto Frontier

This analysis explains why KaririCode Parser achieves a decisive advantage in non-JIT execution and PHP 8.6 tracing JIT while retaining a modest residual gap (~4–8%) against `nikic/php-parser` specifically under PHP 8.4.28 tracing JIT.

---

## 1. Fundamental Engine Asymmetry

| Architectural Property | KaririCode Parser | `nikic/php-parser` | Impact Under PHP 8.4 Tracing JIT |
|---|---|---|---|
| **Parsing algorithm** | Hand-written recursive descent + Pratt expressions (~60 grammar methods) | Generated LALR(1) state-machine loop (`ParserAbstract::doParse()`) | `nikic` concentrates 25.1% of all retired instructions into one integer-table super-trace (`0` exit-counter exhaustions); KaririCode spreads execution across many call frames (`314` exit-counter exhaustions at the 8,192 cap). |
| **AST base type** | Strict `abstract class Node` on parameters, returns, and typed properties | Untyped or loose docblock/mixed signatures in core parser internals | Zend JIT's monomorphic class check `Z_OBJCE_P(val) == Node_ce` fails 100% of the time on concrete subclasses, triggering `34.70 M Ir` (`9.4%`) in `type_checks` vs `6.23 M Ir` (`1.5%`) in `nikic` (**+28.47 M Ir**). |
| **AST immutability & Spans** | Immutable value-object `Node`s + packed/lazy `Span` objects (`36,225` clones/pass) | Mutable AST nodes with array `$attributes` | `object_lifecycle` + `property_access_and_verify` cost `74.47 M Ir` (`20.2%`) vs `50.90 M Ir` (`12.3%`) in `nikic` (**+23.57 M Ir**). |
| **PHP 8.4+ language features** | Typed `enum TokenKind`, `readonly`, `public private(set)` asymmetric visibility, property hooks | PHP 7.4-compatible class constants and untyped public properties | Adds `class_constants_enums` (`2.73 M` vs `0.50 M`) and `zend_asymmetric_property_has_set_access` (`2.55 M` vs `0` on 8.6), though E1–E7 cut enum and named-arg overhead by 29%–41%. |
| **Total retired work** | **367.95 M Ir** (tracing) / **507.01 M Ir** (OPcache) | **413.82 M Ir** (tracing) / **752.08 M Ir** (OPcache) | KaririCode does **32.6% less total work** without JIT and **11.1% less total work** under tracing JIT, but on PHP 8.4 a higher fraction of that work sits inside lower-IPC C runtime helpers (`type_checks`, object cloning, property verification). |

---

## 2. Why PHP 8.5 and PHP 8.6 Resolve the Trade-Off Without Compromising Architecture

Because the remaining ~4–8% gap on PHP 8.4.28 is caused by Zend VM / OPcache JIT code generation for modern PHP 8.4 constructs (union types, abstract class verification, private recursive calls, interpreter transitions), runtime improvements in PHP 8.5 and PHP 8.6 erase the deficit automatically without touching KaririCode's architecture:

- **PHP 8.4.28 tracing JIT:** KaririCode trails `nikic` by `2.0%–7.8%` on paired medians (`1.020–1.078`), down from `5.1%–9.4%` before this closure.
- **PHP 8.5.13 tracing JIT:** KaririCode **leads** on `symfony` (`0.973`, 8/10 wins) and `own` (`0.986`, 7/10 wins), trailing only `3.9%` on `nikic` (`1.039`).
- **PHP 8.6.0 tracing JIT:** KaririCode **leads across all three corpora** (`0.933` `symfony`, `0.989` `own`, `0.992` `nikic` on paired medians; **9 of 9** wins across plain/OPcache/tracing).

---

## 3. Options Rejected at the Pareto Frontier

To force PHP 8.4.28 tracing JIT strictly below `1.000` on `nikic` and `own` today, an implementation would need to adopt one or more of the following unacceptable regressions:

1. **Drop `Node` parameter/return/property type declarations** — would recover ~20–28 M Ir (`type_checks`), but destroys native PHP type safety, PHPStan/Psalm guarantees, and ARFA 1.3 compliance. **Rejected.**
2. **Replace `Span` objects with raw integer arrays inside AST nodes** — would cut `object_lifecycle` and `zend_objects_clone_members`, but breaks the public immutable `Span` API and ADR-020. **Rejected.**
3. **Maintain a duplicate LALR or untyped fast-path parser engine** — violates the single-engine architectural constraint and doubles maintenance/conformance surface. **Rejected.**
4. **Require users to raise `opcache.jit_max_exit_counters`** — deployment tuning workaround, not a library fix (and previously shown insufficient alone in SPEC-004 §5.16). **Rejected.**
5. **Store `TokenCursor` in a parser-local property (`ExpressionParser::$cursor`, Experiment E3a)** — empirically **regressed** both OPcache Ir (`+0.71 M`) and tracing JIT latency (`+4.5%` on 8.5) because `final class TokenCursor` parameter checks are already faster than repeated property loads with refcount churn. **Rejected.**

Retaining clean native types, AST immutability, and single-engine maintainability while accepting the narrow PHP 8.4.28 tracing JIT residual (`2%–7.8%`) is the strictly superior engineering choice on the Pareto frontier.
