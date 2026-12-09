# References and evidence classification

Academic and engine sources explain mechanisms and methods; they do not verify the parser's measured speedups. Project measurements are specific to their revision, corpus, configuration and hardware. Historical results without raw artifacts are reported, not independently certified.

## Research and documentation

- R1 — Kalibera, T., and Jones, R. (2013). *Rigorous Benchmarking in Reasonable Time*. ISMM. [Institutional record and DOI](https://kar.kent.ac.uk/33611/).
- R2 — Mytkowicz, T., Diwan, A., Hauswirth, M., and Sweeney, P. F. (2009). *Producing Wrong Data Without Doing Anything Obviously Wrong!* ASPLOS. [DOI](https://doi.org/10.1145/2528521.1508275).
- R3 — Georges, A., Buytaert, D., and Eeckhout, L. (2007). *Statistically Rigorous Java Performance Evaluation*. OOPSLA. [DOI](https://doi.org/10.1145/1297027.1297033).
- R4 — Barrett, E., et al. (2017). *Virtual Machine Warmup Blows Hot and Cold*. OOPSLA. [DOI](https://doi.org/10.1145/3133876).
- R5 — PHP Manual. [OPcache runtime configuration](https://www.php.net/manual/en/opcache.configuration.php). Defaults and configuration, not a universal trace model.
- R6 — PHP RFC. [A new JIT implementation based on IR Framework](https://wiki.php.net/rfc/jit-ir). PHP 8.4 architectural transition.
- R7 — Valgrind. [Cachegrind manual](https://valgrind.org/docs/manual/cg-manual.html). Instruction references and profiling limitations.
- R8 — Pratt, V. R. (1973). *Top Down Operator Precedence*. POPL. [DOI](https://doi.org/10.1145/512927.512931).
- R9 — Kildall, G. A. (1973). *A Unified Approach to Global Program Optimization*. POPL. [DOI](https://doi.org/10.1145/512927.512945).
- R10 — PHP Internals Book. [Zval memory management](https://www.phpinternalsbook.com/php7/zvals/memory_management.html). Background for refcounts and CoW; check actual PHP 8.x source for implementation details.
- R11 — PHP Internals Book. [Zend Memory Manager](https://www.phpinternalsbook.com/php7/memory_management/zend_memory_manager.html). Allocator background; exact size bins require the measured build.
- R12 — Infection. [Mutation testing documentation](https://infection.github.io/guide/). Scope, thresholds and structured outcome counts must be reported separately.

## Project evidence

- E1 — **Official production snapshot**: [OFFICIAL-CI.md](../benchmarks/jit-engineering-closure/OFFICIAL-CI.md), [machine-readable metadata](../benchmarks/jit-engineering-closure/official-ci.json), [performance run 48275418223](https://github.com/KaririCode-PHP/parser/actions/runs/48275418223), revision [4775254](https://github.com/KaririCode-PHP/parser/commit/4775254dcbee3190ec5e8f0b300cef2200852b83). Minimum-sample comparison, not paired statistics.
- E2 — **Independent selective mutation**: [CI-MUTATION-FOLLOWUP.md](../benchmarks/jit-engineering-closure/CI-MUTATION-FOLLOWUP.md), [final CI 48272060085](https://github.com/KaririCode-PHP/parser/actions/runs/48272060085). 402 generated, 370 killed, 9 escaped, 23 skipped, zero timeouts, 97.6253% covered MSI. See R12 for terminology; not full-library MSI.
- E3 — **Rejected candidate and corrective CI**: [PATH-B-REVIEW.md](../benchmarks/jit-engineering-closure/PATH-B-REVIEW.md), [PR #199](https://github.com/KaririCode-PHP/parser/pull/199), [failed candidate run](https://github.com/KaririCode-PHP/parser/actions/runs/48295523213), [corrective run](https://github.com/KaririCode-PHP/parser/actions/runs/48296576798). Candidate measurements including 71/71 are author-reported, raw artifacts absent. Production restored; no new mutation or timing campaign claimed.
- E4 — **Historical experiments**: [SPEC-004](../SPEC/SPEC-004-performance-optimisation-catalogue.md), [PR #195](https://github.com/KaririCode-PHP/parser/pull/195), [PR #197](https://github.com/KaririCode-PHP/parser/pull/197). Consult each experiment's revision, acceptance and raw evidence; do not conflate with E1.

The source tree, the teaching scripts and the official CI have different scopes. The latter is authoritative for the stated production snapshot; demonstrations are explanatory, not substitutes for end-to-end conformance or performance gates.
