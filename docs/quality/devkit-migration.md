# DevKit 1.3.0 migration

All six workflows use the published PHAR with SHA-256 96e0620ad4853a11dd18fb14da1accfadb17a1e50db07ddd194c3852b8bf8776. The consumer retains its complexity baseline, mutation priority map, Infection configuration, test suites and P0 acceptance policy. Shared PHP and Python commands are invoked through kcode. Preflight run 46666201825 (a542af4) passed PHP 8.4/8.5, all shared evidence contracts, byte-identical coverage export, seven-prefix inventory parity and SBOM uniqueness. The 27 redundant implementation and test files are removed; the shared PHAR self-test replaces their local regression suites. Consumer priority mapping and independent certification contracts remain. The diagnostic pilot uses source-byte weights; measured-runtime tracing remains separate until the real PCOV-enabled smoke succeeds. No full gate or threshold is changed.

## Follow-up: v1.3.1

The six workflows now use DevKit 1.3.1 with release SHA-256 1833ad0491ad8cf1e8746bdff7413339cd235a35eb3f7307de3737bce004988f. The streamed-count fix was verified against a real 12-mutant trace. Only the opt-in distributed diagnostic instruments the full run and its shards; normal CI retains its uninstrumented full gate. First-run timing collection is not evidence of runtime-balanced speedup. The next experiment can use the compact historical profile. The diagnostic compares native populations and normalized outcomes without replacing the mandatory gate.

## Follow-up: v1.4.0

The eight workflows that install kcode now use DevKit 1.4.0 with release SHA-256 f0f758df37e9afacf7dbf74943cd50ae9f9f4abcacad4bbdb10975189450ce94. The digest matches the release's `kcode.phar.sha256`, and the PHAR's GitHub artifact attestation verifies with `gh attestation verify`: SLSA provenance from the devkit's `release.yml` at `cd279f8` (the `v1.4.0` commit) on a GitHub-hosted runner, run 48404445858.

What changes for this consumer, checked on 2026-12-09 at `3e02107` with this change applied:

- **Quality profile.** 1.4.0 gives packages outside `kariricode/*` the `generic` profile and keeps `kariricode/*` on the `kariricode` profile through a prefix bridge. `devkit.php` now names the profile, so the rules no longer depend on that bridge. The configs `kcode init` generates are the same as under 1.3.1 apart from one comment in `rector.php`, and the root configs stay in use.
- **Toolchain.** `kcode init` under 1.3.1 and 1.4.0 resolved byte-identical `.kcode/composer.lock` files (SHA-256 `6af978e2…`) with the tool versions of `devkit.php`; the tools digest in `.kcode/state.json` is the same.
- **Mutation evidence.** `resources/evidence` is byte-identical in the two PHARs (orchestrator, inventory, audits, runtime profile), so plans, shard reports and the runtime guard behave as before, and the devkit still consolidates two-worker shards only (ADR-017).
- **SBOM.** `kcode sbom` writes the 1.4.0 document, with the dependency graph, package scopes and unresolved requirements: 116 components (2 runtime, 1 development, 114 toolchain), 218 dependency edges, no unresolved requirement. `devkit-migration-contract.py` still verifies inventory parity and component uniqueness.
- **New commands.** `assure`, `security:*` and `docs:*` are available; this change wires none of them into CI.

Local verification with PHP 8.4.28 and PCOV 1.0.12 on Ubuntu 24.04: evidence self-test, code style, PHPStan, Psalm, complexity budgets, the three suites (3,619 tests, 172,191 assertions, 23 skipped, the same counts as kcode 1.3.1 on the same tree), `composer security` (no advisory in either lock, no secret, scanner self-test passed), SBOM, the devkit migration contract, the Python self-tests of the CI gates job and the documentation checks of the pre-push hook all pass. `devkit.php` and `mutation-orchestration.yml` are mutation machinery (ADR-017), so the first CI run that includes this change runs the full ten-shard gate.

## Follow-up: pinned toolchain

`devkit.php` pins the tools, not what they depend on: `kcode init` resolved
the rest afresh in every job. On `main` `e750ae3` (run 48544118074) Symfony
8.2.1 was published between the planning job and the shards. The plan and
shards 4–7 and 9 locked `symfony/filesystem` 8.2.1, shards 0–3 and 8 still
resolved 8.2.0, and the orchestrator stopped those five with
`plan provenance mismatch`: the plan's identity includes the hash of
`.kcode/composer.lock`. No mutant ran; the check did what it is for.

The repository now commits `devkit.lock`, kcode's own pin (`kcode init
--lock`). Every job copies it to `.kcode/composer.lock` and installs those
114 packages, on PHP 8.4 and 8.5 alike; the PHP 8.6 differential job does not
use the toolchain. The lock is the one this record checked for 1.4.0 (SHA-256
`6af978e2…`), and it resolves the same versions as the toolchain of the last
passing full gate (run 48541164662): Infection 0.35.10, PHPUnit 11.5.56,
Symfony 8.2.0. `composer audit` reports no advisory for it.

On 2026-12-12 `composer audit` began to report GHSA-3xg7-cw94-2qmp
(quadratic-time JSON5 parsing, low severity) against `colinodell/json5`
3.0.0, which Infection uses to read `infection.json5`. The security step of
every job failed (run 48998162234). The lock now takes 3.1.0, the fixed
release, and nothing else: `composer update colinodell/json5` on the lock
keeps its content hash and its 114 packages. Both locks audit clean.

To change a tool, edit `devkit.php`, run `kcode init --lock` and commit both
files. `devkit.lock` belongs to the mutation machinery of
`tools/quality/mutation-scope.py`, so the change gets the full gate, and it
stays out of the dist archive.

## CI efficiency follow-up

Ordinary PR CI is uninstrumented and does not launch auxiliary full mutation experiments. The separate Mutation runtime pilot defaults to six independent untraced shards with verified measured history and no full baseline. The strict timeout benchmark and same-run trace comparison remain explicit manual diagnostics. No gate or threshold was removed.

## Follow-up — v1.8.0

All eight workflows that install kcode use the [v1.8.0 PHAR](https://github.com/KaririCode-PHP/devkit/releases/tag/v1.8.0) with SHA-256 `ceb1ad0875cf3ddeea85d073d5339d8b768903a0b3b40a8b9b3ce059338d025d`. The documentation job inherits the same pin. After replacing kcode locally, run `kcode --version` and `kcode init` to regenerate the toolchain state from the existing lock.

The main quality job runs `kcode --no-docker spec:check` against 4.6.0.
CI and `composer check` run `composer perf-audit` on production sources.
Run `composer perf-cachegrind` on the PHP build in the [quality record](QD-V460-COMPLIANCE.md).
The adapter subtracts the warm-up that the ADR-021 driver already performs.
Keep both baselines separate. ADR-021 continues to check same-run ratios across all three corpora.
