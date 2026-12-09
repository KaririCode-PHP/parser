# Post-PR #195 competitive audit — execution register

Status: historical rerun plan; the official [post-195 competition](../post-195/COMPETITION.md) completed, but the full statistical and lifecycle audit was not repeated. Preserve the original published
audit and all its raw records. Production revision:
`2cc6bcd42005e582de0c08d58eaf505c02a80604` (PR #195 merged; CI 48197467184 passed,
2/2 changed-line mutants killed, 100% selective MSI).
Previous audit production revision: `0e1428b2794c906e4c010ffb9152bdf091033a66`.

## Required execution

Create a detached worktree of the exact production revision and copy only the current audit drivers into its audit directory. Follow [REPRODUCIBILITY.md](REPRODUCIBILITY.md) to install
the locked dependencies, three PHP binaries, and frozen corpora. Use a fresh
worktree and evidence directory; do not reuse the original matrix records.
The collector supports an explicit revision and schema-2 checkpoint protocols: it verifies wrapper and PHP binary hashes, loaded INI files, dependency trees and lockfiles, corpus digests, execution parameters, and recorded results. This does not freeze all shared libraries, CPU frequency, or host load. Use a new work directory for a different protocol.

```sh
audit=docs/benchmarks/competitive-audit
work=build/audit-post195
mkdir -p "$work"
# Install the pinned Microsoft and Phpactor packages into
# "$work/microsoft" and "$work/phpactor" using the existing instructions.
# The frozen corpus paths and PHP wrappers remain as in REPRODUCIBILITY.md.
python3 "$audit/collect.py" --revision 2cc6bcd42005e582de0c08d58eaf505c02a80604 \
  --work "$work" --pin 0 --rounds 10 --samples 20 \
  --runtime build/audit/runtime/php-8.4 \
  --runtime build/audit/runtime/php-8.5 \
  --runtime build/audit/runtime/php-8.6
python3 "$audit/summarize.py" "$work/raw" "$work/report"
```

Choose a CPU in the actual affinity mask. Run on an otherwise idle host.
Use the exact pinned competitor references and verify every corpus digest.
For supplementary scripts that use build/audit directly, use an isolated
checkout with a fresh build/audit directory and the same explicit revision.
Run instructions, lifecycle, malformed input, inheritance and other
supplementary workloads sequentially. Re-run the previous production
revision on the same host for paired A/B evidence. Do not compare
unpaired runs on different hardware as a causal PR speedup.

## Focused native-skip confirmation

The merged change reads a PhpToken from the shared array before mutating its id.
The supplied patch reported 64 KiB parsing gains of 5.34x (interpolation)
and 8.47x (heredoc) under tracing JIT. Those are supplied full-parser results,
not independently reproduced in the current environment.

A separate local PHP 8.4.24 plain-runtime model of the exact skip loop on
actual PhpToken objects executed 48 independent processes: three per
layout, size and variant, shuffled order, pinned to an available CPU,
one warm-up per process. All token-field hashes matched within each
layout/size cell. Timings below exclude tokenization, range discovery
and digest calculation. They are medians in milliseconds.

| Layout | Bytes | Before | After |
|---|---:|---:|---:|
| interpolation | 8192 | 3.3269 | 0.0506 |
| interpolation | 16384 | 15.7065 | 0.1013 |
| interpolation | 32768 | 77.7309 | 0.2388 |
| interpolation | 65536 | 570.6622 | 0.4958 |
| heredoc | 8192 | 4.4268 | 0.0418 |
| heredoc | 16384 | 18.4463 | 0.1205 |
| heredoc | 32768 | 82.7594 | 0.1722 |
| heredoc | 65536 | 636.0772 | 0.3968 |

The original raw 48 process records and fixture generator are not retained in this branch; these are historical author-reported medians, not independently reproduced measurements. The measurements support removal of the array-copy component, not a
claim of total parser complexity. Re-run the actual parser across 8,
16, 32, 64 KiB and immediately below, at and above its indexed
admission threshold. Report fallback behavior, syntax acceptance,
P50/P95/P99, peak RSS, and retained AST memory separately.

## Reporting gate

Do not replace the original PDF, dashboard or claims until new evidence
is complete. The existing report generator contains historical narrative
and must be reviewed for stale baseline references before generating a
new report. Store results under a separate post-195 audit directory.
The official nine-runtime competition (three corpora each) has since run, but the full paired statistical matrix and lifecycle remain pending. See also the later [post-197 snapshot](../jit-engineering-closure/OFFICIAL-CI.md). No production changes, threshold relaxations, or new benchmark winners are asserted here.
