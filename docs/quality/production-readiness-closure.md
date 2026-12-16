# Production readiness closure

Release baseline: `e3fa6e1ec14956ddd04f81db37ff72388254216c` (4.15.0, cut by #234, published as [`v4.15.0`](https://github.com/KaririCode-PHP/parser/releases/tag/v4.15.0) on 2026-12-11). Previous release: `v4.14.0`
(`7ce2af819791fed0ba1e40edd6650e242af13c55`). This is a scoped
release-readiness register, not a certification. The stable parser and
experimental analyses have distinct contracts (ADR-019). No new feature
or performance target is a release prerequisite.

| Obligation | Acceptance and evidence | State |
|---|---|---|
| PR governance | Always-scheduled Integration quality verdict, documentation-only route, dependency review; administrator enables required check on main | Implementation candidate; ruleset change pending |
| Stable API | Independent installed v4.14.0 versus candidate reflection snapshot, explicit review of flagged contract changes | Passed on `e3fa6e1` ([run 48779173031](https://github.com/KaririCode-PHP/parser/actions/runs/48779173031)): 146 types before and after, nothing to review; 27 additions, the `DiagnosticCode` constants 9821–9829 |
| Distribution | Exported source archive installed as an isolated Composer consumer without dev dependencies, parse/recovery/round-trip smoke on Linux 8.4–8.6, Windows and macOS 8.4 | Passed on `e3fa6e1` ([run 48779173031](https://github.com/KaririCode-PHP/parser/actions/runs/48779173031)): Linux PHP 8.4.28, 8.5.13 and 8.6.0, Windows 8.4.28, macOS 8.4.28 |
| Zend conformance | Run pinned corpus for all targets, with and without semantic passes; classify differences against scope and documented safety limits | The parser alone on `e3fa6e1` ([run 48779578626](https://github.com/KaririCode-PHP/parser/actions/runs/48779578626)): php-src agreement 97.63, 97.64 and 97.67 %, packages 99.99 %, the figures of the report the release carries ([run 48814986465](https://github.com/KaririCode-PHP/parser/actions/runs/48814986465)); the semantic runs and the classification of the 643, 639 and 631 invalid sources accepted stay open (P0-PHP85) |
| Mutation | Full distributed gate, residual classification, same-revision strict evidence; no threshold reductions | Full gate passed on `e3fa6e1` ([run 48782728193](https://github.com/KaririCode-PHP/parser/actions/runs/48782728193)): MSI 96.34 %, strict 96.26 %, 790 escaped of 21,825; again on the tag ([run 48814986493](https://github.com/KaririCode-PHP/parser/actions/runs/48814986493)): MSI 96.38 %, strict 96.27 %, 785 escaped of 21,829, the two gates reconciled mutant by mutant in the ledger; residual classification open (P0-MUTATION: 572 open of run 48563087304) |
| Resource safety | Fuzz isolated, census, limits, cancellation, retained memory and cache contracts; hard process limits remain host responsibility | Pending exact revision |
| Certification | Refresh QD and P0 acceptance ledger, independent G3 review, upstream code registry claim, release approval | Pending |

Existing baseline evidence: [CI 48297435762](https://github.com/KaririCode-PHP/parser/actions/runs/48297435762) (3595 tests, 168741 assertions, 23 skipped on PHP 8.4), [full mutation 47661046159](https://github.com/KaririCode-PHP/parser/actions/runs/47661046159) (older revision: 19808 mutants, 94.0132% MSI, 93.7894% strict), [release corpus 47823070926](https://github.com/KaririCode-PHP/parser/actions/runs/47823070926) (v4.14.0), [release corpus 48814986465](https://github.com/KaririCode-PHP/parser/actions/runs/48814986465) (v4.15.0). Do not infer current full certification.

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

## Consumer contract for the next candidate

The readiness workflow compares the candidate against the independently
installed v4.15.0 baseline. Its exported, no-dev Composer consumer reads the
[ProductController](https://github.com/KaririCode-PHP/examples/blob/b59a43304c18761f7fa31c3b8627b8aaf8146f7a/classdiscovery-example/src/Controller/ProductController.php)
fixture as source text, without loading or invoking the controller. It
checks its namespace, route attribute arguments, PHPDoc and exact class
attribute span, then prints and re-parses it to check the same route
inventory. Separate inputs check UTF-16 diagnostics with partial recovery,
and parser reuse after the source-size limit. The fixture's SHA-256 is
`e2de172df5510a5d983e6eb7d37f89e5e8eeea60ae63e45df04fe9c30f16a87d`.
These checks cover the installed parser API, not the Router runtime,
byte-preserving refactoring, or arbitrary Zend parity.

The [PS code block in Exception v2.0.4](https://github.com/KaririCode-PHP/exception/blob/v2.0.4/CODE-BLOCKS.md)
is already released. The candidate requires that version or a compatible
later version. A passing smoke check is not an integral P0 verdict.

## G3 review packet: candidate `43cf4a2`

Candidate source is pinned at [`43cf4a200c8ea56d5c8e40b2ecc6d887c29d0d85`](https://github.com/KaririCode-PHP/parser/commit/43cf4a200c8ea56d5c8e40b2ecc6d887c29d0d85), after #267 and #269. The [candidate ref](https://github.com/KaririCode-PHP/parser/tree/release-candidate/g3-43cf4a2) is not a tag or a published release. This packet concerns that exact source revision, not the commit adding this record.

| Evidence | What is established | What remains |
|---|---|---|
| [Main CI](https://github.com/KaririCode-PHP/parser/actions/runs/49890395454) | Integration verdict, PHP 8.4 gates, PHP 8.5 lowest dependencies, experimental 8.6 differential, documentation examples and selective mutation passed on the candidate. | The full distributed mutation gate was skipped on this run. The ten-shard [#267 result](https://github.com/KaririCode-PHP/parser/actions/runs/49882925741) is useful history, not exact-candidate proof. |
| [Main performance](https://github.com/KaririCode-PHP/parser/actions/runs/49890395247) | The PHP 8.4 Valgrind instruction gate passed on the candidate. | The competition lane was skipped; this is not a comparative ranking. |
| [Candidate readiness](https://github.com/KaririCode-PHP/parser/actions/runs/49892152156) | Stable API versus v4.15.0 and all five installed-consumer jobs passed on the exact candidate (Linux 8.4–8.6, Windows 8.4, macOS 8.4). | This verifies those installed-consumer cases, not semantic compatibility or independent certification. |
| Zend and resource safety | The prior tagged report and PR regression tests are controls. An [isolated resource diagnostic and PHP 8.6 oracle](https://github.com/KaririCode-PHP/parser/actions/runs/49894572481) were started at the same SHA. | Record the diagnostic outcome, then run and classify the pinned Zend corpus, including semantic-mode evidence; collect exact-revision isolated resource, cancellation and retained-memory evidence. Do not inherit a closed verdict from an older SHA. |
| Governance and registry | The [Protect main ruleset](https://github.com/KaririCode-PHP/parser/rules/28357120) observed during assembly required zero approvals and did not advertise a required status-check rule. The PS block is published in Exception v2.0.4. | A repository administrator must verify every applicable rule and enforce the required verdict. Match the upstream code registry claim and its scope separately from the minimum dependency. |
| G3 | No independent approval or release approval recorded. | A reviewer independent of implementation must inspect the ledger, reproduce or verify the exact-SHA artifacts, and sign off or record blockers. |

From an authenticated maintainer shell, these commands dispatch the existing workflows on the pinned ref, without creating a tag or release:

```bash
repo=KaririCode-PHP/parser
ref=release-candidate/g3-43cf4a2
sha=43cf4a200c8ea56d5c8e40b2ecc6d887c29d0d85
test "$(gh api "repos/$repo/git/ref/heads/$ref" --jq .object.sha)" = "$sha" || exit 1
gh workflow run ci.yml --repo "$repo" --ref "$ref" -f mutation_scope=full
gh workflow run conformance.yml --repo "$repo" --ref "$ref"
```

Before recording a verdict, reconcile skipped, timed-out, equivalent and surviving mutants against the reviewed scope; retain the source SHA, profile, run links, raw artifacts and residual classification. The conformance workflow result alone does not substitute for separately verifying all required semantic and resource lanes.
