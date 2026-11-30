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
