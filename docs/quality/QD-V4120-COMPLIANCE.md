# Quality decision record — Specification 4.12.0

**Status: pending admission.** Unreleased dependency transition. The PHP component declares ARFA 1.3/Core and ASVS 5.0 level 2. The previous release's record is [QD-V4110-COMPLIANCE](QD-V4110-COMPLIANCE.md); it is historical, not admission of this revision.

## Candidate scope

Require Contract ^3.0 and Exception ^3.0. The Composer lock resolves the published Contract 3.0.0 and Exception 3.1.0. This transition does not edit `src/`, toolchain locks, benchmarks, workflows or thresholds. The existing issue #276 remains separate.

## Current verification

The preliminary local test of the dependency transition on base `1cb7fe8e4066c2dedffc15bfa68425dce943c635` used PHP 8.4.29 and the pinned DevKit 1.15.0 PHAR. PHPUnit reported 4,638 tests, 194,548 assertions and 77 skips, no failures, with a 1 GiB runner memory limit. The initial 128 MiB run exhausted memory. PHPStan, Psalm, documentation lint, 298 executable examples (nine illustrative), complexity with its existing baseline and the then-declared Specification 4.11.0 check passed. These preliminary results preceded the Specification 4.12.0 metadata and this record; they are not final evidence for the new tree.

| Gate | Decision |
| --- | --- |
| G1 | Pending exact-revision CI, coverage, mutation, and formal performance evidence. |
| G2 | Pending independent documentation review and exact-revision examples. |
| G3 | Pending independent review. |
| G4 | ARFA and ASVS declared; acceptance pending. |
| G5 | Pending full conformance review. |
| G6 | Pending independent receipt and verification under §24.7; the release will publish the receipt for its exact revision. |

The release remains blocked until the applicable checks and independent decisions are complete. No previous receipt is reused for changed content.
