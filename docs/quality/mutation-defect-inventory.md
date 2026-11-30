# P0 mutation defect inventory and remediation plan

## Evidence and limits

Baseline: PR #88 head `534ddcbf3ba48dc7eb9c60bb034a1b50f899109b`, [run 46513978589](https://github.com/KaririCode-PHP/parser/actions/runs/46513978589),
PHP 8.4 Gates job 142184481239, 2026-11-30. Infection 0.35.5, 2 workers,
5-second timeout. 12,519 generated; 11,055 killed by the test framework;
1,282 escaped; 31 errors; 1 syntax error; 150 process timeouts.
Reported covered MSI: 89.76% (90% mandatory threshold).
The 1,282 escaped-warning occurrences in the job log reconcile exactly with
the reported escaped count; 69 distinct operator names. No deduplication by
diff or guessed source location. These are simulated defects, not 1,282
confirmed production bugs. The source-file locations in the examples below
were inspected on main after #90; they are not inferred locations for every
individual mutant. #89–#91 may already detect some historical survivors;
remeasure them before assigning current status.

PR #87: same generated/escaped counts, 3 workers, 19m07s, 154 timeouts.
PR #88: 2 workers, 24m46s, 150 timeouts, same MSI. This one comparison
does not demonstrate that lower concurrency improves throughput or eliminates
test-oracle weaknesses.

Source artifacts: infection-reports (ID 15424519991, 63,654,563 bytes) in the
baseline run; the detailed mutation JSON is the authoritative source for
file/line/individual outcome. This census uses log annotations, which do
not reliably identify paths. Do not infer equivalence from survival.

## 1. Defect families

| Family | Escaped | Share | Principal oracle |
|---|---:|---:|---|
| boolean-guards | 404 | 31.51% | Independent condition truth tables; fail-closed behavior |
| bounds-and-arithmetic | 297 | 23.17% | Boundary-value tests; exact offsets and budgets |
| dispatch-and-nullability | 208 | 16.22% | Exhaustive semantic alternatives and null/non-null outcomes |
| control-and-effects | 168 | 13.10% | Observed state, diagnostics, progress, cleanup and cancellation |
| text-and-conversion | 117 | 9.13% | Exact output, case normalization, encoding and identity |
| collections-and-traversal | 88 | 6.86% | Cardinality, order, completeness, duplicate and alias preservation |

The family classification is a remediation taxonomy, not Infection's
official taxonomy. Operator counts are mutually exclusive. The first two
families contain 701 of 1,282 escapes (54.68%). Prioritize semantic soundness
over raw counts: one missed reference invalidation is more serious than
an equivalent formatting mutation.

The complete per-operator census is in
[mutation-operators-pr88.csv](mutation-operators-pr88.csv).

## 2. Concrete defect patterns and regression contracts

| ID | Pattern (correct → simulated defect) | Observed evidence / source | Required oracle |
|---|---|---|---|
| M01 | Independent rejection guard OR → AND | Lexer whitespace; HeapFlowState saturation and reference guards | Exercise each predicate alone, all false, and relevant combinations; assert rejection reason or retained precision. |
| M02 | Admission guard AND → OR | PhpLexer heredoc opener and radix handling | Valid prefix, near miss, end-of-input and adjacent valid operators; exact tokens, lexemes, offsets. |
| M03 | Remove a match arm or instanceof branch | Lexer backslash token; Php84CompatibilityRules initializer dispatch | One discriminating case per alternative plus default; assert feature diagnostic, type, node or token, not only successful parsing. |
| M04 | Remove an early return, break or continue | PhpLexer::scanInlineHtml EOF; defensive HeapFlowState returns | Empty input/EOF, single element and next element; assert termination, exact output and absence of unintended effects. |
| M05 | Shift constants or comparison boundaries by one | ResourceBudget::depth, lexer tag detection, diagnostic cascade | N-1, N, N+1; exact allowed limit, first rejection and diagnostic, no partial result. |
| M06 | Remove checkpoint, reset or update | Php84CompatibilityRules::check/checkInitializer, PhpParser cascade reset | Deterministic cancellation probe for each phase, exact diagnostic code, cleanup and reuse after failure. |
| M07 | Flip a literal true/false or AST annotation | Alternative syntax and parenthesized attributes | Assert flag, AST children, exact print, reparsed semantic equivalence. |
| M08 | Remove a concatenated fragment or normalization | Php84CompatibilityRules::report, PhpLexer yield-from case normalization | Exact stable public message/token/identifier; mixed case, non-ASCII source, namespace separators; case-sensitive symbols remain distinct. |
| M09 | Remove one collection element or traversal | AST children() and initializer lists | Assert cardinality, identity and order of every expected child, including optional values; distinguish one from many. |
| M10 | Incorrect null/default/identity handling | NullSafeMethodCall, Coalesce, Identical survivors | Null, false, zero, empty string, distinct but equal values, exact class and mixed alternatives; distinguish absence from unknown. |
| M11 | Wrong strong/weak update, alias or escape barrier | HeapFlowState::assign, assignCell, registerReferenceProperty and writeReferencePath guards | Native PHP observable behavior for bounded safe snippets; abstract output must include every concrete outcome. Assert all synchronized representations. |
| M12 | Loss of precision or unstable join | Historical ArraySnapshot tail counterexample (corrected in #90, functional tests passed) | Permute predecessor order, compare join laws under documented preconditions, validate concrete containment separately. |

M01–M09 are backed by representative escaped diffs in the baseline log.
M10 groups the recorded operator types; M11 is a subsystem-specific
interpretation of observed guard mutations; M12 is a separately discovered
semantic regression, not a new count in the census.

### Worked examples: weak vs discriminating tests

- Whitespace: a single ordinary space does not distinguish removal of a
  tab or carriage-return branch. Use each independently between meaningful
  tokens and assert the complete token stream and byte positions.
- Guard: for a policy `invalid || escaped || unknown`, construct a valid
  baseline, then exactly one invalid condition at a time. A test with all
  invalid conditions true can miss replacement of OR by AND.
- Resource depth: exercise a tree exactly at the configured depth and a
  tree one level deeper; require acceptance and a resource-limit diagnostic
  respectively. A very large invalid tree alone cannot distinguish > from >=.
- Dispatch: verify each target kind's result, not merely that no exception
  occurred; use negative controls for the default path.
- Effects: after cancellation or scope reset, inspect the externally
  observable state and diagnostic bag; a passing return assertion alone
  cannot show whether cleanup ran.
- Heap: use concrete PHP fixtures for independent references, rebound aliases,
  copy-on-write arrays, unknown keys and exposed objects. Compare each
  observed value with the abstract type, presence and points-to result,
  not exact precision where the abstraction intentionally widens.

## 3. Coding improvements and review checklist

1. **Boolean policies:** make independent eligibility/rejection conditions
   explicit. Prefer named predicates where they clarify the invariant; do
   not mechanically rewrite operators solely to reduce generated mutants.
   Apply modified condition/decision coverage (MC/DC) where conditions are
   independently controllable. Mark coupled or infeasible combinations.
2. **Boundaries:** use named resource/size constants and one documented
   inclusive/exclusive convention. Assert token spans and LSP conversions
   against byte/UTF-16 oracles. Keep EOF and empty input explicit.
3. **Dispatch:** enumerate supported AST/token kinds and test every distinct
   arm and fallback. Unsupported semantics must fail closed, not silently
   claim facts.
4. **Effects and lifecycle:** isolate pure computations from state changes;
   enforce cancellation, cleanup, alias synchronization and conservative
   invalidation at public boundaries. Never remove a defensive guard because
   a mutant survived.
5. **Collections:** assert exact ordered children, key presence, reference
   identities and preserved non-target facts; count-only assertions miss
   substitutions and ordering bugs.
6. **Representations:** preserve PHP key normalization, case-sensitive vs
   insensitive identifiers, exact source spans, null/default distinctions and
   canonical domain representations. Compare with independent oracles.
7. **Proof obligations:** distinguish semantic equivalence, infeasible state,
   test gap, actual defect and infrastructure failure. Refactoring needs a
   behavior-preservation argument and independent regression coverage.

## 4. Execution backlog (do not count proposed tests as killed mutants)

| Batch | Scope | Exit condition |
|---|---|---|
| B1 | Boolean admission/rejection guards in lexer, resource budget and heap | Independent decisions with discriminating positive/negative cases, full CI. |
| B2 | Numeric limits, offsets, EOF, CR/LF and UTF position conversion | Boundary matrix and native tokenizer/lint/position comparison. |
| B3 | AST/semantic dispatch, null handling, feature versions | All supported alternatives observed and fallback tested, Zend parity for the declared corpus. |
| B4 | Effects, diagnostic reset and reference/array lifecycle | State-transition, cancellation, alias/escape and fail-closed contracts. |
| B5 | Collection/AST integrity and canonical text | Exact structure, identity/order and round-trip oracle. |
| B6 | Residual individual triage and certification | Normal/strict reports for identical revision, classify remaining survivors and full required gates. |

### Individual triage record

For each selected mutant record: baseline revision; file; line; operator;
exact original/replacement diff; observed status (escaped/killed/timeout/error);
public invariant; reproducer; expected outcome; risk; test identifier; final
result on the same toolchain. Record an equivalence argument and independent
reviewer before accepting an equivalent classification. A skipped or
unobservable path needs a contract decision, not a guessed exclusion.

Use `composer mutation` and `composer mutation-strict` for full runs; keep
the existing thresholds and pinned toolchain. A targeted run is useful for
fast reproduction, never evidence of whole-project acceptance. Use the JSON
report to select real file/line targets, verify the installed Infection CLI
options before invoking filtered runs, and archive reports separately.

### Acceptance

Maintain both mandatory MSI thresholds at 90%, target 95% as a subsequent
engineering objective (not a new gate). Do not optimize for a score by
excluding operators, counting artificial errors as true test kills, lowering
coverage, raising timeouts arbitrarily, or introducing tautological tests.
Require all functional, static, security, fuzzing and streaming gates, a
review of strict evidence and independent signoff. The inventory alone does
not close P0.

## 5. References

- Baseline [CI](https://github.com/KaririCode-PHP/parser/actions/runs/46513978589).
- [Mutation stability protocol](mutation-stability.md).
- [P0 acceptance ledger](p0-acceptance-ledger.md).
- [Infection command-line options](https://infection.github.io/guide/command-line-options.html).
