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
