# Individual mutation triage — PR #94

Evidence: [run 46522098841, artifact 15430180962](https://github.com/KaririCode-PHP/parser/actions/runs/46522098841/artifacts/15430180962), revision aad603a58418cf8f1a1db45ec740d4caeff6cd75.

The artifact summary JSON reports MSI and covered MSI 90.44%, mutation coverage 100%. Console rounded the MSI to 90%. Generated 12,584; test-framework killed 10,325; escaped 1,105; skipped 1,029; timed out 83; errored 31; syntax errors 11. No uncovered or ignored mutants. Only 82.05% of all generated mutants were demonstrably killed by the test framework; this conservative ratio is NOT the official MSI.

The inventory utility was exercised locally on the original 51,970,951-byte artifact. It reconciled 2,259 non-test-killed records. The 2,217 entries in the text log have distinct reported Infection IDs. JSON error entries lack explicit IDs: preserve the source path, line, operator, diff, process output and independently computed SHA-256 fingerprint rather than fabricate an ID. The tool also matches all escaped and timed-out diffs against the JSON multiset. Skipped entries are available only in the text report. The classification is observed status and provisional subsystem priority, not a proven root cause or semantic equivalence.

## Observed escaped hotspots

| File | Escaped |
|---|---:|
| Visitor/PrettyPrinter.php | 77 |
| Semantic/HeapFlowState.php | 61 |
| Parser/Pratt/StringInterpolation.php | 51 |
| Parser/PhpParser.php | 46 |
| Semantic/ArraySnapshot.php | 44 |
| Semantic/PhpHeapTransfer.php | 44 |
| Semantic/ControlFlowBuilder.php | 39 |
| Semantic/NoDiscardRules.php | 33 |
| Semantic/PhpArrayValues.php | 31 |
| Lexer/PhpLexer.php | 29 |
| Semantic/LexicalContextBuilder.php | 28 |
| Semantic/NominalTypeResolver.php | 27 |

817 escaped mutants belong to src/Semantic; 163 to syntax-related paths; 104 to AST/Visitor; 21 to remaining paths. 999 of 1,029 skipped mutants and 80 of 83 timeouts are in lexer/parser/token paths. Lexer alone accounts for 589 skips and 38 timeouts.

## Individual disposition workflow

Keep revision and exact diff tied to the evidence. On a new revision, rerun before claiming the same mutant survives. For each escaped mutant, identify a reachable input and externally visible invariant, add an independent discriminating test, then rerun. For a suspected equivalent mutation, establish equivalence on the documented input domain and obtain independent review. For skipped, timeout, error and syntax-error outcomes, inspect runtime, test process output and watchdog behavior before assigning a cause; distinguish expected invalid mutations from infrastructure failure. Never count skips as successful tests. No exclusions are authorized by this inventory.

## Reproduction

Download the original artifact, then run from the repository root (Python 3 standard library; the pinned report is large and this offline tool loads the JSON into memory):

```sh
python3 tools/quality/mutation-inventory.py infection-pr94.zip aad603a58418cf8f1a1db45ec740d4caeff6cd75 46522098841 build/mutation-inventory.csv
```

The CSV is generated evidence, not a committed 1.6 MB baseline. Retain the source artifact; do not mistake the historical #94 snapshot for the current main branch. The strict comparison still requires an executed same-revision report. No thresholds or exclusions were changed.
