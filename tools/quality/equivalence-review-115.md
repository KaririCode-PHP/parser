# P0.10.6.1 — Source-bound equivalence review

## Evidence scope

- Infection 0.35.5, PR #115, workflow run 46556241110, attempt 1.
- Evidence revision (tested merge revision): `dc35192688cc8cd6d2bf00387deaf8a3edd132d3`.
- Infection reports artifact 15444327656; mutation evidence artifact 15443584473.
- SHA-256 of the uncompressed `mutations.json`:
  `a6d8cede3e6c8c1bc7d4c86b351f1df64351eb23388cbcb0daebb39bcdeeca54`.
- Every entry below uniquely matches the original inventory by fingerprint and
  has observed status `escaped`. The original source bytes match the
  corresponding Git blob at the review revision of the integration branch.

This review establishes contract-level equivalence for the exact variants
listed below, not equivalence of mutator classes. Timing, memory consumption
and implementation instrumentation are not claimed identical. The evidence is
historical, not a waiver, exclusion, kill, or change to the acceptance score.
Any new source or mutation must be reviewed anew.

## Proof A — stack values, not keys

File: `src/Core/Semantic/EscapeState.php`.
Original Git blob: `a3d80154aab858b5b86e0b26262313d0ddf63778`.
Dependency: `HeapRegion::key()` at blob
`dc2514da6a6d0049bfe02e765080307a763a60c8`.

In `escapedRegions()`, replacing `array_values($visited)` with `$visited`
does not alter the ordered sequence of initial stack values. Roots are
bounded and keyed by region identity strings; PHP array assignment preserves
their order. The stack is only popped by value and appended to. Appending
and popping preserve the same sequence of values, independently of keys.
Membership checks and final sorting use the separate visited map. PHP
copy-on-write prevents pending-stack operations from modifying that map.
By induction on pop/push operations, visited membership, traversal order
and returned sorted regions are unchanged.

## Proof B — singleton array key normalization

File: `src/Core/Semantic/ReferenceSlot.php`.
Original Git blob: `fdee4ca37bb20243c081a54551fc352e857eccb5`.

The singleton array literal has exactly one key of type int|string.
PHP normalizes that key independently of the associated boolean value.
Replacing true with false therefore leaves `array_key_first()` unchanged
for all allowed keys, including numeric strings, empty strings, negative
integers and binary strings. The value is never observed. For the path and
backing functions the same pointwise argument applies to each key, and
array_map retains the input shape. Serialization and the final storage
identifier receive identical inputs. This proves the three variants,
without constraining future changes to this representation.

## Proof C — extra absent scope indices

File: `src/Core/Semantic/SymbolTable.php`.
Original Git blob: `01d4e397a06c19b164e3226ce335c57115cbb532`.

The private scopes list starts empty; its only mutations are array_pop and
append. Thus for n scopes the valid indices are 0 through n-1.
Each mutated loop starts at n or n+1 instead of n-1. The additional indices
do not exist. Nested isset on an absent array index is false and produces no
undefined-index warning. The body cannot return for those indices. After at
most two extra iterations, the identical descending search visits every
existing scope in the same order and uses the same global fallback. The
argument covers both legacy and typed lookups and the empty list. No state
is changed by the lookup.

## Exact reviewed variants

The table binds each proof to the mutant ID and inventory fingerprint, rather
than relying on an operator name or line number alone.

| Proof | Line | Operator | Mutant ID | Fingerprint |
|---|---:|---|---|---|
| A | 94 | UnwrapArrayValues | 453604cecc827e58011b8baf954b6f14 | 1087252bdfeffeac7ae306bbad9b8e65b73d73014e6b49f88c17452fad64a9ac |
| B | 50 | TrueValue | 26b546de3f78950d84edd5ca4a7570f7 | 4e3994c717624fbfd03acfe5e1ec0816e904da71dc0741e285ff542bae8b0a81 |
| B | 62 | TrueValue | 551bff63345f780a0a219bd919906ffe | c2f7fcf88ea881f5c10b33372bdc160bfa839e2569b6c6c1ffcc4dac29dd69e8 |
| B | 72 | TrueValue | 67dd38d76c1467144e91572f2b52cac7 | 11907ce09df9837c0b50a77bf81bb8211c3906ac7cd185feed0db4830eb1ef3d |
| C | 85 | DecrementInteger | 86057a284f781642c4f06ee4d92810ba | cad1b9610b327484090523c549c63d95d3a7903f8a9dfae0176f8da26a313f32 |
| C | 85 | Minus | 58266b33eb5a29bbcb0cf37bf60ef9b0 | 33c976e636c4a7d564a160992ab3afe765bd49b8df636cacf3d0ddaf5cd453ac |
| C | 105 | DecrementInteger | d11f9daaa70ad412327c1df9e80c9f21 | a6584f89afbb23877cc984e3c8eb3fbec76780a96e994fb2227e8014a2794a48 |
| C | 105 | Minus | f180d3935eeddc15648c795070f9092a | 748a07495fbe8e905e3018251204ea3f2e36a95f33df3bf0324fc508d8d77af0 |

## Counterexamples and open reviews

`SymbolIdentityCertificationTest` tests nested case-insensitive legacy
lookup, distinct typed function/namespace/import names, and constant
namespace and name boundaries. With the exact recovered SymbolTable source
and verified dependencies, the three tests passed in an isolated PHP 8.4.24
assertion harness. Of 25 historical escaped SymbolTable variants, six
failed assertions and 19 survived the new contracts. Four of those 19 are
covered by proof C; the remaining 15 are not classified by this review.
The local harness is not a PHPUnit or Infection acceptance run.

ReferenceSlot prefix-concatenation variants remain open: changing internal
identity encodings may preserve some equality relations but changes public
aliasKey output and requires a separate contract review. No general
equivalence assumption is made for concatenation or boolean mutators.
