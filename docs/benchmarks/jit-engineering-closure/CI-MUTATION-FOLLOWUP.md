# Independent CI mutation follow-up

Source: [CI 48270516570](https://github.com/KaririCode-PHP/parser/actions/runs/48270516570), tested commit `d8164ba34ec45856636174840e50618c878424c3`, selective job [148188594738](https://github.com/KaririCode-PHP/parser/actions/runs/48270516570/job/148188594738). The subsequent evidence-restoration commit c34bfae changed documentation only.

The supplied experiment and independent CI each generated 401 mutants and killed 366. The supplied JSON classified 3 as escaped and 32 as skipped; CI classified 12 as escaped and 23 as skipped, with zero timeoutCount in both. The CI console describes time-skipped mutants as requiring more time than configured; retain the structured classification. CI selective and strict covered MSI: 96.82539682539682%; coverage 100%; gate passed. No full-library mutation certification is inferred.

| Escaped group | Count | Review |
|---|---:|---|
| Deprecations::noteTypeName boolean guards | 2 | Additional resolution work for names outside the filtered domain; review the name/import invariant before considering performance tests. |
| parseAttributeGroups / parseModifiers early return removal | 2 | Fast-path work removal; no demonstrated functional difference on the non-matching path. |
| parseArgument lookahead isset index variants | 3 | Caller stops at EOF; fromColumns contract supplies a dense list with EOF last. Keep defensive guard unless equivalence and all relevant entry contracts justify removal. |
| joinSpanToOffset equality-bound comparisons | 2 | Equal integer endpoints select identical integer values; changing inclusive to strict comparison has no value-level effect. |
| joinSpanToOffset sentinel and covering-span identity | 3 | Functional contracts: sentinel coordinates/endpoint identity and returning the original covering span. Added focused public cursor regressions. |

The new tests exercise joinPrevious using real native columns, the out-of-stream sentinel and both containing and expanding spans. No production code, mutation exclusions, time limits or quality thresholds changed. The tests still require a new CI run; do not claim any mutant was killed before the result.

Artifact: [mutation-selective](https://github.com/KaririCode-PHP/parser/actions/runs/48270516570/artifacts/16267482935), SHA-256 c7fa6a7244a25879bbc2b425295504a1f5bd98d8a1df08b463a6ac033a80d4fc.
