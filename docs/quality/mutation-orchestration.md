# Distributed mutation pilot — nonblocking aggregation

The mandatory CI continues running the exact full-population Infection command.
The diagnostic workflow is called from CI on the pilot PR or when the CI manual
dispatch input mutation_pilot is enabled. It does not run another two-worker
baseline. Four independent two-worker runners consume one immutable plan and
aggregate immediately; a separate comparison job uses the existing mandatory
CI report from the same workflow run and revision, with config, toolchain,
source and report-digest checks. The aggregate explicitly reports not_compared
until that reference is available. A failed or unavailable mandatory gate
cannot be certified by the diagnostic.

The plan uses deterministic file-byte weights until measured runtime tracing is independently homologated.

The optional benchmark_workers input enables a separate full four-worker
diagnostic; it is off by default and does not block shard aggregation.
All normal mutators, timeouts, coverage, test selection and MSI thresholds
remain unchanged. The released DevKit v1.3.0 PHAR supplies both runtime and evidence adapter.
The workflow reports elapsed execution times, not queue or provisioning time.

Adoption requires complete reported population parity, review of outcome
differences and skipped identities, repeatable performance gains, and a
reviewed fail-closed global gate. No substitution for mandatory CI or P0
certification is authorized by this diagnostic. Historical artifacts may
contain sensitive source and process output; keep them within repository
access controls.

## Preflight

Push candidate commits to a `preflight/**` staging branch and require both PHP jobs to pass before promoting that exact SHA to a PR branch. The preflight verifies syntax, style, PHPStan, Psalm, complexity, all PHPUnit suites and security; it does not run Infection and does not replace mandatory CI. The distributed diagnostic also depends on this fast preflight so known-broken code cannot consume four mutation runners. Local developers can run `composer cs-check`, `composer phpstan`, `composer psalm`, `composer complexity`, `composer test`, and `composer security` with the same pinned kcode toolchain before pushing.
