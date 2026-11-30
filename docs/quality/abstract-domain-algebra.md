# P0 — Abstract-domain algebraic verification

## Scope and acceptance

The integration tests exercise finite representative sets through public
operations: type lattice identities, order and monotonicity; may/must aliases;
type environments; points-to sets and allocation multiplicity; heap and escape
states; bounded closed array shapes; and a cyclic fixed-point graph with
reversed successor order. These are regression checks, not exhaustive proofs.
The normal and strict Infection configurations remain unchanged.

## Corrected counterexample: open array shape join

Source: `src/Semantic/ArraySnapshot.php`, methods `join`,
`joinShapeKeys`, `joinRest` and `additionalCell`. Static counterexample
derived from the current implementation:

- A = empty shape with an unknown integer-key write of integer.
- B = empty shape with an unknown integer/string-key write of string.
- C = closed shape with required string key x and float value.
- (A join B) join C can include integer in the optional x cell because
  the combined tail loses the key-category correlation.
- A join (B join C) retains string|float at x, because A cannot
  contribute a string key.

Both old results overapproximated the inputs, but their precision differed.
The correction splits the integer and string tails, joins each independently,
and propagates both through writes, projection, refinement, equivalence and
escape collection. Both groupings must now retain string|float at x.
The regression and finite-key projection oracle test join laws within their
bounded sample. This is not a proof for all shapes: nested cells, reference
layouts and widening on resource exhaustion remain distinct verification work.
Both tail summaries count towards the tree-cell budget.

Other residuals: partial joins that return null for incompatible reference
layouts or exceeded shape budgets, composite heap reduction, transfer
monotonicity under aliasing and budget saturation, and exhaustive finite-key
oracles. Document any observed counterexample separately; do not assert laws
outside their supported preconditions.

Run via `composer test-unit` and `composer check`. A passing finite matrix
does not certify P0 without the complete CI and mutation evidence.
