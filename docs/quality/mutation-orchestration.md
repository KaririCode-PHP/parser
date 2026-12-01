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

The plan downloads the full four-worker report from run 46650411004 only for
historical scheduling weights, never as certification or comparison evidence.
Observed per-file mutation counts with a fixed 20x timeout penalty estimate
cost; unseen files use median mutation density by byte. If the artifact expires
or is unavailable, source-byte weights are used and a warning is emitted.
These are cost proxies, not measured per-file process times.

The optional benchmark_workers input enables a separate full four-worker
diagnostic; it is off by default and does not block shard aggregation.
All normal mutators, timeouts, coverage, test selection and MSI thresholds
remain unchanged. The candidate DevKit evidence adapter is pinned at
17f1e879287e70110914ecb63683d84900536dcc; runtime provisioning remains checksum-pinned v1.2.2.
The workflow reports elapsed execution times, not queue or provisioning time.

Adoption requires complete reported population parity, review of outcome
differences and skipped identities, repeatable performance gains, and a
reviewed fail-closed global gate. No substitution for mandatory CI or P0
certification is authorized by this diagnostic. Historical artifacts may
contain sensitive source and process output; keep them within repository
access controls.

## Preflight

Push candidate commits to a `preflight/**` staging branch and require both PHP jobs to pass before promoting that exact SHA to a PR branch. The preflight verifies syntax, style, PHPStan, Psalm, complexity, all PHPUnit suites and security; it does not run Infection and does not replace mandatory CI. The distributed diagnostic also depends on this fast preflight so known-broken code cannot consume four mutation runners. Local developers can run `composer cs-check`, `composer phpstan`, `composer psalm`, `composer complexity`, `composer test`, and `composer security` with the same pinned kcode toolchain before pushing.
