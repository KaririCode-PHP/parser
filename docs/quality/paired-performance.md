# Checking for slowdowns while still winning

Dispatch Performance on the candidate branch with **paired** enabled before tagging. Run on the branch before merging to compare against the merge base. On main that comparison is another control. The frozen release is v4.15.0. Review the reference and lockfile together when updating it. A dependency mismatch stops the comparison. Only the root content-hash is ignored because it includes specification metadata. The existing instruction and non-JIT competition requirements remain in force.

Read paired JSON per PHP version, mode, corpus and reference. The control compares HEAD with itself. Each series alternates process order over ten pairs. Processes run two warmups and twenty samples. Intervals use 4,000 deterministic bootstrap draws over process ratios. For each metric, pass requires the upper endpoint at or below the ceiling. A lower endpoint above the ceiling indicates a regression. Overlap needs review.

P50 +2%, P95 +5% and peak RSS +5% are provisional. Timing is advisory in Actions. A lost accepted file blocks the run. Inspect lost paths against the Zend oracle, including cases where a newly rejected file is a correctness fix. Speed claims require comparable acceptance. Review control noise first. Repeat ambiguous comparisons once on an isolated host, save both artifacts and escalate unresolved results for review. Do not adjust limits to clear a failing change.

For a Linux A/A control from the project root after Composer install, run
`python3 tools/quality/paired-performance.py --base control=. --corpus own=src --ini opcache.enable_cli=0 --out build/control.json`.
Add a detached reference with its own installed vendor tree and identical locked dependencies, bootstrap, lifecycle and benchmark drivers via another --base name=directory. Use --enforce only after calibration. Save artifacts before the 30-day Actions expiry.

Plain runs include lifecycle.jsonl for each revision. First parse excludes process startup. The remaining 1,000 observations cover steady state, with retained PHP heap after garbage collection at iterations 0, 100 and 1,000. These small syntax, semantic, editor, recovery and cache probes are diagnostics. Keep them separate from parser rankings.
