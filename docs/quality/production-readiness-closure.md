# Production readiness closure

Candidate baseline: `3393007c69e8210fe258e271a782744f0489d1fc`. Latest published release: `v4.14.0`
(`7ce2af819791fed0ba1e40edd6650e242af13c55`). This is a scoped
release-readiness register, not a certification. The stable parser and
experimental analyses have distinct contracts (ADR-019). No new feature
or performance target is a release prerequisite.

| Obligation | Acceptance and evidence | State |
|---|---|---|
| PR governance | Always-scheduled Integration quality verdict, documentation-only route, dependency review; administrator enables required check on main | Implementation candidate; ruleset change pending |
| Stable API | Independent installed v4.14.0 versus candidate reflection snapshot, explicit review of flagged contract changes | Gate added; execution pending |
| Distribution | Exported source archive installed as an isolated Composer consumer without dev dependencies, parse/recovery/round-trip smoke on Linux 8.4–8.6, Windows and macOS 8.4 | Gate added; execution pending |
| Zend conformance | Run pinned corpus for all targets, with and without semantic passes; classify differences against scope and documented safety limits | Pending exact revision |
| Mutation | Full distributed gate, residual classification, same-revision strict evidence; no threshold reductions | Pending exact revision |
| Resource safety | Fuzz isolated, census, limits, cancellation, retained memory and cache contracts; hard process limits remain host responsibility | Pending exact revision |
| Certification | Refresh QD and P0 acceptance ledger, independent G3 review, upstream code registry claim, release approval | Pending |

Existing baseline evidence: [CI 48297435762](https://github.com/KaririCode-PHP/parser/actions/runs/48297435762) (3595 tests, 168741 assertions, 23 skipped on PHP 8.4), [full mutation 47661046159](https://github.com/KaririCode-PHP/parser/actions/runs/47661046159) (older revision: 19808 mutants, 94.0132% MSI, 93.7894% strict), [release corpus 47823070926](https://github.com/KaririCode-PHP/parser/actions/runs/47823070926) (v4.14.0). Do not infer current full certification.

## Administrator action

After both documentation-only and full PR routes pass, configure the
existing [Protect main ruleset](https://github.com/KaririCode-PHP/parser/rules/28357120)
to require the exact check **Integration quality verdict** from GitHub
Actions. Require review and resolved discussions if organizational policy
supports an independent reviewer. The current ruleset has no required
status checks and zero required approving reviews. The connector cannot
change this administrative setting; do not claim enforcement until verified.
Performance locks and the local pre-push hook remain unchanged.

## Release candidate

Run the Release candidate readiness workflow for the exact candidate
(push a `release-candidate/*` ref or dispatch manually). Run existing
CI with full mutation scope and the conformance workflow on that same
revision; classify residual findings before release. The API comparison is
conservative (exact signature matching plus optional trailing parameters);
safe widenings and intentionally changed contracts require review, not
silent exemptions. The check does not prove semantic BC or diagnostic
meaning; existing tests and ADR-019 still apply. Do not tag a release
before the acceptance decision.

<!-- Temporary documentation-route verification; not intended for merge. -->
