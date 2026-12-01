# PHP 8.6 target readiness — initial normative inventory

Status: experimental Php86 target implemented in the consolidated candidate; Php85 remains the default. PFA, readonly initializers, Override and conservative signature diagnostics have revision-scoped differential evidence; full PHP 8.6 certification remains pending. PHP 8.6 reference release: 2026-11-19. Sources: [release](https://www.php.net/releases/8.6/en.php), [new features](https://www.php.net/manual/en/migration86.new-features.php), [incompatible changes](https://www.php.net/manual/en/migration86.incompatible.php), [PFA v2](https://wiki.php.net/rfc/partial_function_application_v2), [optional placeholders amendment](https://wiki.php.net/rfc/partial_function_application_optional_placeholder).

| ID | Language change | Required work |
|---|---|---|
| PHP86-PFA | Partial application, single and remaining-argument placeholders | Argument grammar, AST distinction from ordinary calls/FCC, printer, version gates, deferred invocation and effects; named/positional/variadic interactions and invalid contexts. Required single placeholders even for optional parameters; remaining-argument placeholder preserves optionality. |
| PHP86-READONLY | Readonly property initializers, including readonly classes | Target-specific declaration validation; default initializes property. Separate runtime second-write behavior from lint. |
| PHP86-ENUM | Enum __debugInfo | Method eligibility by target. |
| PHP86-OVERRIDE | Override on class constants and enum cases | Attribute applicability and inherited constant proof; unknown ancestry remains conservative. |
| PHP86-CONST-OBJECT | Direct writes to objects held in constants | Target-version write-context rules; no implied mutation of scalar constants. |
| PHP86-WEAKMAP | Reference assignment to missing WeakMap offset | Runtime effect modeling; ordinary syntax unchanged. |
| PHP86-COW | Foreach by-reference after array compaction | Runtime array/reference oracle; avoid assuming former iteration behavior. |
| PHP86-MAGIC | Coalesce/empty after __isset materializes a property | Effect ordering; conservative handling of magic access. |
| PHP86-BUILTINS | Duration, Poll, SortDirection, clamp and changed builtin behavior | Versioned metadata, no host reflection leakage, signatures/effects/deprecations. |

The initial fixed corpus checks selected compile-time cases against Zend 8.6 with lint only. Existing target Php85 is measured alongside the new oracle to expose gaps, not treated as Php86. Runtime-only changes need separate safe runtime oracles. Inventory is not exhaustive: review the entire migration guide, deprecations, grammar diff and tests from php-src before release. Add explicit Php86 only alongside actual feature contracts; retain 8.4/8.5 compatibility. No change to required CI or MSI.

## Order

- [ ] Verify pinned PHP 8.6 Zend oracle results and classify divergences.
- [ ] Implement PFA syntax, distinct representation and printer; test old targets.
- [ ] Implement versioned readonly, enum and attribute rules and constant-object write contexts.
- [ ] Audit runtime-only semantics and builtin metadata.
- [ ] Add 8.6 target and exact-version positive/negative regression suite after the applicable contracts exist.
- [ ] Verify full corpus and independent review before support declaration.
