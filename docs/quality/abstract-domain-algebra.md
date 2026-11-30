# P0 — Abstract-domain algebraic verification

## Scope and acceptance

The integration tests exercise finite representative sets through public
operations: type lattice identities, order and monotonicity; may/must aliases;
type environments; points-to sets and allocation multiplicity; heap and escape
states; bounded closed array shapes; and a cyclic fixed-point graph with
reversed successor order. These are regression checks, not exhaustive proofs.
The normal and strict Infection configurations remain unchanged.

## Residual: open array shape join is not associative in precision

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

Both overapproximate the inputs, but their precision differs. The open-shape
test verifies conservative containment for both orders, not associativity.
The solver's general associativity contract must not be claimed for arbitrary
open shapes until this is resolved. Proposed follow-up: separate integer and
string tail domains, define canonical absence/explicit-key representation,
verify joins with a concrete finite-key oracle and characterize bounded
widening separately. Do not add a mutation exclusion or bless the unequal
results as the required long-term contract.

Other residuals: partial joins that return null for incompatible reference
layouts or exceeded shape budgets, composite heap reduction, transfer
monotonicity under aliasing and budget saturation, and exhaustive finite-key
oracles. Document any observed counterexample separately; do not assert laws
outside their supported preconditions.

Run via `composer test-unit` and `composer check`. A passing finite matrix
does not certify P0 without the complete CI and mutation evidence.
