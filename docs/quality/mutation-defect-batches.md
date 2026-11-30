# P0 defect-oriented implementation batches 1–6

Baseline inventory: PR #88, 1,282 escapes, 69 operators; subsequent PR #89
run 46515350237 reports 89.82% MSI, 1,168 escaped, 1,040 mutations requiring
more time than configured and 69 process timeouts. The count change is
not equivalent to proven test kills.

| Batch | Delivered regression contracts | Remaining verification |
|---|---|---|
| P0.1 boolean decisions | Independent whitespace categories; callable admission; yield/from near misses | Remaining per-file heap and parser guard inventory |
| P0.2 limits and arithmetic | N-1/N/N+1 for source, tokens, AST size/depth and recursion; byte spans; exact EOF tags | All remaining offsets, cache limits, LSP conversions |
| P0.3 dispatch and nullability | All six initializer carrier branches; three call forms; empty and ordinary arguments | Remaining dispatch alternatives across AST and semantic passes |
| P0.4 effects | Compatibility checkpoints; cascade reset; node identity and recursion lifecycle | Remaining semantic/lexer phase effect contracts |
| P0.5 canonical representation | Native yield-from token/lexeme comparison; nullable and parenthesized types | Remaining encoding, naming and canonicalization mutations |
| P0.6 structural collections | Optional statement children, yield/array order and omissions, multiple elseif branches and reprint | All-node structural corpus |

## Confirmed lexer defect

The old compound-token recognition only matched one literal space and the
four letters "from", without a following identifier boundary; it also
constructed the lexeme using a lowercase suffix. Native PHP 8.4 tokenization
demonstrates that `yield fromage` is ordinary yield and a name, while
`YIELD FROM`, whitespace and comment variants retain their complete raw
compound token. The lexer now performs bounded cooperative trivia lookahead,
preserves raw bytes and rolls back on a near miss. Regression fixtures use
token_get_all and independent byte-position checks; no snippet is executed.

This is a targeted production fix plus six batches of initial regression
contracts, not a claim that all 1,282 historical survivors are eliminated.
No mutation selections, thresholds or timeout criteria changed. CI must
validate each candidate; classify and remeasure the residuals individually.

## Follow-up review of PR #93

First CI run 46520174960: PHPStan reported missing value type on the
lexer tag data-provider parameter; lowest-dependency job failed downloading
kcode (HTTP 618). Isolated fuzzing, security and SBOM passed; the mutation
stage was not reached. The follow-up adds the missing list annotation and
bounded retries to the checksum-verified downloads (same pinned version,
SHA-256 and fail-closed behavior).

PrettyPrinter previously applied the parenthesized attribute inside type()
and again in expr(). Remove the inner wrapping; expr() remains the single
owner of source parentheses. Add a DNF signature regression with native
TOKEN_PARSE syntax validation and parser/printer round trip. Extend the
compound yield-from fixtures for a qualified operand and close-tag text
inside a line comment. All new checks remain subject to CI.

## Heap decision follow-up

CI run 46520586950 passed 1,643 of 1,644 PHP 8.5 tests (89,905 assertions);
the sole failure was the ARFA named-argument rule at five new lexer call
sites. PHPStan passed; Psalm rejected constant-haystack str_contains. Repair
all five calls, use strict character membership instead of str_contains,
and retain the existing conformance and Psalm configuration.

The completed #90 mutation run 46516593081 reported MSI 89.79%, 1,229
escapes and 485 mutations requiring more time than configured. Its escaped
diffs motivate targeted heap contracts: independent receiver failures,
reference eligibility, the 128-property registration boundary, known
points-to vs array-typed writes, either-side reference rebinding,
refinement and copy target guards, explicit literal source admission.
Positive controls assert preservation/synchronization, not merely that the
operation returns. Full CI is required; no individual kill is claimed yet.

## Reference lifecycle and aggregate saturation

PR #93 revision fd5db68 passed PHP 8.5 (1,652 tests, 90,087 assertions)
and dependency review in run 46521661362. Its PHP 8.4 mutation run remains
in progress at cutoff. This follow-up is on a descendant branch so that
publishing it does not cancel the parent PR's ongoing CI.

New public-operation regressions target escaped diffs from PR #90:
- prepareReferenceCopy: a dead flat slot must not stop iteration before a live slot;
- release/retire and bindReference: pending physical sharing prevents unsupported
  alias changes; exact value writes separate backing before synchronizing slots;
- eligibleCopyGroup: may/must disagreement cannot be treated as definite;
- synchronizeReferenceArrays: count all owners, not the last owner; 128 live
  element slots are admissible, 129 invalidate the full reduced product,
  retiring a slot frees capacity;
- synchronization: unknown points and array-valued reference assignment are
  independent fail-closed conditions.

No production behavior, mutation exclusions, thresholds or timeouts are changed.
The finite public-operation tests do not prove every guard independently
reachable. No mutant is classified as killed or equivalent without measurement.

## Cache boundaries and Unicode position contracts

PR #94 revision aad603a passed 1,658 tests and 90,370 assertions on PHP 8.5
and Dependency Review (run 46522098841). Both #93 and #94 mutation runs
remain in progress at cutoff. This descendant branch preserves those runs.

The new tests target observed default-capacity +/-1, capacity <=0, eviction
and external cache key/fallback cases. The parser-level regression verifies
that an AST cache hit cannot bypass target-version validation or resource
limits and does not contaminate diagnostics. Unicode fixtures independently
specify byte/UTF-16/UTF-32 columns for every UTF-8 sequence width, boundary
code points, combining marks, ZWJ sequences, CRLF empty lines and trailing
newline EOF. They exercise valid UTF-8 and lexer-produced position conventions.

The LSP bridge currently documents valid source/offset preconditions. Mutants
that modify defensive behavior only for inconsistent positions or remove
casts from successful preg_match_all arithmetic need individual equivalence
review; do not manufacture invalid input requirements just to raise MSI.
Lone-CR handling and malformed UTF-8 policy remain separate contract reviews.
No production changes, thresholds, exclusions or timing adjustments.

## Semantic dispatch and nested control flow

PR #95 revision 9c0b604 passed 1,669 tests and 90,523 assertions on PHP 8.5
and Dependency Review (run 46522733361). Parent mutation runs remain in
progress. This descendant branch adds distinct contracts for scalar dispatch
across type and heap transfers, portable decimal limits, normalized and
unsupported array offsets, trusted class resolution, dynamic/ambient local
rejection and all current flow-edge kinds under representative inputs.
CFG tests assert actual node identities, source-order clauses and nested
foreach-to-for break/continue routing, plus rejection of unsupported levels.
The tests target observed logical/dispatch/collection mutants and do not
claim exhaustive language semantics. No production changes or gate changes.

## Nested reference backing verification

PR #96 revision d58a88d passed PHP 8.5 (1,698 tests, 90,814 assertions)
and Dependency Review in run 46523236728. Mutation gates for #93–#96
remain in progress at cutoff. The descendant candidate preserves those runs.

Five regression contracts target historical #90 escaped diffs for backing
path normalization, multi-component rebasing, proper ancestor separation,
transitive sharing and the inclusive 1,024-pair budget. Tests distinguish
physical sharing from logical reference identity: separating backing
must preserve live reference aliases and leave unrelated owners intact.
The aggregate budget test joins independent 512-pair states, requires
acceptance at 1,024, rejection at 1,025, and capacity reuse after separation.
No production changes, exclusions, threshold changes or measured kill claims.

## Nested backing and saturation follow-up

PR #96 d58a88d passed 1,698 tests and 90,814 assertions on PHP 8.5
(run 46523236728). PHPStan rejected a nullable closure return type that
never returns null; the follow-up narrows it to string without suppressions.
New contracts distinguish strict ancestors from the written value and sibling
backings, preserve sharing among remaining owners, distinguish may-sharing
joins from definite copy groups, normalize numeric path keys and verify the
1,024-pair and 128-owner budgets. The pair-limit fixture uses small cliques
and disjoint edges to produce an exact independent count, avoiding thousands
of incremental normalizations. No production changes or mutation exclusions.
Prior mutation runs remain pending. Full CI is required.

## Reconciliation after PR #97

The main branch contains the five rebasing and backing contracts from #97.
Preserve them unchanged and retain the six distinct #98 contracts in
NestedBackingBoundaryTest, rather than replacing either test suite. The
nullable closure return type correction from #98 is retained. Both original
histories are retained by merge commits; no gates are relaxed.

## Identifier canonicalization

PR #98 revision 2030bd7 passed 1,704 PHP 8.5 tests and 90,999 assertions
and Dependency Review in run 46523770557. Parent mutation jobs are pending.
New contracts verify independent class/function import maps, explicit and
implicit aliases, qualified multi-component names, absolute and namespace-
relative names, ASCII class normalization, case-sensitive local/property
identity, distinct private declaring owners and runtime constant spelling.
They target observed UnwrapStrToLower, UnwrapLtrim, path split and guard
mutants without assuming that every canonicalization mutant is non-equivalent.

Contract discrepancy requiring separate API review: SymbolTable is currently
an untyped case-insensitive lookup with one binding per normalized name;
BuiltinRegistry documents case-insensitive curated constants, and its
existing tests explicitly accept lowercase php_eol. PHP ordinary constants
are case-sensitive. Do not silently change these existing public contracts
or encode the discrepancy as a new acceptance assertion. A typed symbol
lookup with separate namespaces and an explicit strict constant policy,
including migration of existing consumers and ADR/spec updates, is a
remaining design task. This PR covers the strict semantic domains without
changing legacy behavior. No production changes or mutation exclusions.

## Typed lookup and callable AST contracts

After merging #97, PRs #98 and #99 conflicted on a test filename and appended
ledger sections. The reconciliation preserves both suites under separate
class names and both histories. The typed SymbolTable API is additive:
resolveTyped and hasTypedInCurrentScope separate class-like, function,
local/parameter, constant, namespace, label and generic import categories.
It is a scoped lookup, not a full lexical PHP resolver. Generic imports
remain generic and require lexical resolution. BuiltinRegistry adds strict
spelling methods without breaking existing compatibility methods. Existing
NameBinder clients are not silently migrated. PHP 8.4 native defined()
confirmed that a qualified constant's namespace is case-insensitive but
its final name is not. New callable AST tests verify syntax-group filtering,
ordered captures, optional return types and property-hook children. This
is incremental structural verification, not an all-node certification.
Full CI remains required; no thresholds or exclusions changed.

## Typed binder adoption and structural corpus

PRs #98 and #99 are merged. PHP 8.5 passed 1,723 tests and 91,192 assertions
on #99 (run 46526029265); full mutation gate remains pending. The binder
now records namespace-level constants in the typed scope index without
changing legacy lookup behavior, and exposes category-aware builtin/host
lookup. Builtin lookup tests each requested namespace independently; the
class-like category deliberately does not prove an exact declaration kind.
Host resolvers keep their existing single-kind contract and raw source
spelling. New contracts cover category separation, fallback and scope exit.
AST tests cover declaration and exception child order, plus source bounds
and immutable annotation checks throughout the existing constructs corpus.
The corpus walk is not proof of exhaustive NodeKind coverage or parent span
containment; deliberate shared node identities are visited once. No gate
changes or exclusions. Full CI is required.

## Concrete semantic oracle and conformance repair

PR #100 run 46526656601 executed 1,730 tests and 101,087 assertions on
PHP 8.5 with one ARFA failure: BuiltinRegistry::hasConstant call lacked
named arguments. The follow-up repairs that call without changing the
conformance gate. The native semantic oracle parses checked-in finite
fixture functions and analyses their exact bodies up to the final
observation return. Native execution uses the same functions on both
boolean inputs; only controlled repository fixtures are executed, not
user source. Compare concrete scalar kinds, non-heap possibility, array
key presence, nested values and exact order when tracked. Separate exact
branch-union and optional-key checks guard against vacuous top results;
unsupported pending-reference detach must fail closed. This is a bounded
regression oracle, not a proof of universal soundness. No mutation
thresholds, exclusions or resource limits are changed. Full CI required.

## Individual triage and static-analysis repair

The #100 update passed 1,740 PHP 8.5 tests and 101,674 assertions (run
46527156404). PHPStan identified assertSame(false, ...) instead of
assertFalse; corrected without suppression. Mutation was not reached in
that run. The original #94 artifact was downloaded and reconciled locally:
90.44% MSI (JSON), 2,259 records not killed by the test framework, including
1,105 escapes, 1,029 skips, 83 timeouts and 42 errors/syntax errors. See
[the individual triage report](mutation-triage-pr94.md). The reproducible
inventory script records actual diffs and statuses without presuming root
causes or equivalence. No quality gate change.

## Mutation performance and Psalm repair

PR #100 run 46527926472 passed 1,740 PHP 8.5 tests and 101,676 assertions; Psalm rejected direct indexed assignment to the scope list. Use the existing pop/update/push discipline in defineTyped and verify nested typed-only scope retention and exit. No suppression.
The pinned Infection 0.35.5 source confirms aggregate class timing as a pre-execution skip criterion. The new diagnostic profile compares strict 5s and 15s trials on the same runner with unchanged source, mutators and worker count, and records JUnit timings and raw reports. See [mutation performance investigation](mutation-performance.md). The mandatory gate and pinned toolchain are unchanged; no performance gain is claimed before the trials complete.

## PrettyPrinter remediation and complexity repair

PR #100 run 46529162895 passed PHP 8.5 (1,741 tests, 101,693 assertions),
PHPStan and Psalm. Complexity rejected NameBinder::visit at 12 > 10.
Split the remaining non-class/function/namespace dispatch into visitOther,
with exactly one existing checkpoint per visited node. No baseline change.
The independent strict mutation performance run 46529163061 is in progress.
New PrettyPrinter tests cover transformed trees without source parentheses,
compound prefix operands, callable property versus static-method grouping,
atomic and compound callees, modified interpolation literal escaping, strict
failure recovery and round trips against nikic/php-parser for declaration,
import, call and control-flow cases. Some canonical formatting assertions
are deliberately stronger than semantic equality and must not be used as
proof of a real semantic defect. No blanket equivalence or mutant-kill claim;
full CI and measured mutation results are required.

## String interpolation numeric-string semantics

PR #100 run 46530269867 passed 1,772 PHP 8.5 tests and 101,769 assertions; dependency review passed. The PHP 8.4 mutation gate and diagnostic profiling have not been confirmed complete. Native PHP 8.4.24 independently demonstrated that simple interpolation offsets 01, 0x1, 0b1, -0, -01, overflowing decimals and digit-separated forms read string keys, not arithmetic numeric literals. Extend the simple numeric-string grammar (decimal, hex, binary, octal, separators and optional minus) and use native array-key canonicalization to distinguish the integer token from a quoted string token while retaining original source spans. Add native and AST boundary contracts plus escape/UTF-8 widths, byte spans, CRLF heredoc, dollar-brace, empty shell and error handling. This follows the Zend simple-offset rules; complex braced interpolation remains ordinary expression parsing. No mutation exclusions or gate changes. Full CI required.

## HeapFlowState residual contracts

PR #100 run 46532768654 passed 1,794 tests and 102,036 assertions on PHP
8.5 and Dependency Review. PHP 8.4 stopped at the multiline assertion
formatting rule in InterpolationBoundaryContractsTest; applied the exact
formatter diff. No style rule changed. The new heap tests cover independent
receiver narrowing and impossible/aliased/registered-slot rejection, key
candidate replacement and conservative alias writes, retirement of array
reference slots when allocating an object, pending backing rejection, missing
and ineligible insertion owners, and propagation through an inserted live
nested reference. These address observed logical guards and lifecycle paths
from the #94 residual inventory, not a claim that every historical survivor
is still present or killed. No production heap change, gate relaxation or
mutation exclusion. Full CI and mutation validation remain necessary.

## ArraySnapshot residual boundary contracts

PR #100 run 46536025183 passed 1,800 PHP 8.5 tests and 102,099 assertions. PHPStan rejected a statically deducible native interpolation assertion; preserve actual native execution using a typed parameterized helper rather than suppressing the check. PR #99's full gate (46526029265) passed with 12,668 generated, 11,180 test-killed, 1,201 escaped, 141 timeouts and 104 skipped mutants; console MSI 90%. This is not evidence about the current #100 revision.
Seven new ArraySnapshot contracts address the latest available escaped guards: eight versus nine finite candidates, exactly 512 tree cells and reuse after deletion, 128 absent facts and conservative forgetting, integer-only weak writes, recursively open shapes, optional-key identity, and canonical path retirement. Existing production semantics and mutation configuration remain unchanged. No claim of mutant elimination until same-revision evidence is available.

## PhpHeapTransfer residual guards and interpolation Psalm repair

PR #100 run 46537222266 passed 1,807 PHP 8.5 tests and 102,330 assertions, including all seven ArraySnapshot contracts. Style and PHPStan proceeded to Psalm, which models array_key_first on a string-keyed array as string even when PHP canonicalizes a decimal key to int. Use decimal cast round-trip equality in numericOffset; leading zeros, negative zero, base prefixes, separators and overflowing values remain textual. No suppression or change to the intended native key semantics.
Five new transfer contracts cover certified normal/exceptional call dispatch, finite-key updates and reads, open-key type guards, reference-bearing array unpacking with tracking enabled versus disabled, and unsupported operands failing closed. Tests use parsed statements and actual abstract-domain transfers; no arbitrary PHP execution. No production heap transfer changes or mutation gate relaxation. Same-revision CI and mutation evidence remain required.
