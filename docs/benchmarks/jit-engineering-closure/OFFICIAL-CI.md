# Official post-PR #197 performance snapshot

Measured revision: `4775254dcbee3190ec5e8f0b300cef2200852b83`. [Performance run 48275418223](https://github.com/KaririCode-PHP/parser/actions/runs/48275418223) (2026-12-09), all ten jobs passed. [Post-merge CI 48273761193](https://github.com/KaririCode-PHP/parser/actions/runs/48273761193) passed applicable gates. Prior official results: [post-195](../post-195/COMPETITION.md). This snapshot is separate from the supplied paired JIT research and the historical statistical audit.

## Competition

| PHP | Mode | Corpus | KaririCode ms | nikic ms | Microsoft ms | Phpactor ms | Ratio |
|---|---|---|---:|---:|---:|---:|---:|
| 8.4.28 | plain | own | 226.8 | 260.4 | 287.6 | 286.9 | 0.871 |
| 8.4.28 | plain | nikic | 85.1 | 93.0 | 97.2 | 97.0 | 0.915 |
| 8.4.28 | plain | symfony | 294.7 | 344.8 | 380.7 | 386.7 | 0.854 |
| 8.4.28 | opcache | own | 126.8 | 150.0 | 172.7 | 176.2 | 0.846 |
| 8.4.28 | opcache | nikic | 47.7 | 55.8 | 59.3 | 58.5 | 0.855 |
| 8.4.28 | opcache | symfony | 158.5 | 195.9 | 225.7 | 224.2 | 0.809 |
| 8.4.28 | jit | own | 122.9 | 114.6 | 186.6 | 185.9 | 1.073 |
| 8.4.28 | jit | nikic | 45.3 | 41.1 | 64.2 | 63.5 | 1.103 |
| 8.4.28 | jit | symfony | 164.1 | 156.9 | 250.7 | 252.7 | 1.046 |
| 8.5.13 | plain | own | 167.9 | 184.8 | 218.8 | 219.9 | 0.909 |
| 8.5.13 | plain | nikic | 63.0 | 65.9 | 74.0 | 74.4 | 0.955 |
| 8.5.13 | plain | symfony | 215.4 | 249.1 | 292.1 | 293.5 | 0.865 |
| 8.5.13 | opcache | own | 205.7 | 241.1 | 295.5 | 293.5 | 0.853 |
| 8.5.13 | opcache | nikic | 76.6 | 84.6 | 99.2 | 99.9 | 0.905 |
| 8.5.13 | opcache | symfony | 266.7 | 321.7 | 388.7 | 392.5 | 0.829 |
| 8.5.13 | jit | own | 111.3 | 110.9 | 188.5 | 188.1 | 1.003 |
| 8.5.13 | jit | nikic | 39.5 | 39.8 | 63.5 | 64.5 | 0.993 |
| 8.5.13 | jit | symfony | 149.4 | 153.4 | 251.5 | 255.3 | 0.973 |
| 8.6.0 | plain | own | 145.6 | 169.5 | 174.7 | 178.9 | 0.859 |
| 8.6.0 | plain | nikic | 54.7 | 63.1 | 59.0 | 60.4 | 0.927 |
| 8.6.0 | plain | symfony | 186.0 | 232.8 | 229.5 | 233.7 | 0.810 |
| 8.6.0 | opcache | own | 147.1 | 168.9 | 223.0 | 224.4 | 0.871 |
| 8.6.0 | opcache | nikic | 55.4 | 61.1 | 75.6 | 76.2 | 0.906 |
| 8.6.0 | opcache | symfony | 190.0 | 230.0 | 299.2 | 300.4 | 0.826 |
| 8.6.0 | jit | own | 109.9 | 110.9 | 185.4 | 186.0 | 0.992 |
| 8.6.0 | jit | nikic | 39.0 | 39.2 | 62.7 | 64.6 | 0.996 |
| 8.6.0 | jit | symfony | 148.2 | 153.3 | 250.5 | 252.5 | 0.967 |

Lowest observed time: 23/27, including 18/18 non-JIT and 5/9 tracing JIT cells; 9/9 PHP 8.6 cells. The runner uses five rounds and five samples, reporting the minimum, not P50 or paired confidence intervals. PHP 8.4 JIT still trails nikic (1.073 own, 1.103 nikic, 1.046 Symfony); PHP 8.5 own is a near tie (1.003). Different job CPU models and acceptance differences restrict cross-run and equal-workload claims. See [official-ci.json](official-ci.json) for CPU and job identifiers. No new lifecycle or percentile audit is implied.

## Instruction gate

| Corpus | KaririCode / nikic | Fewer instructions |
|---|---:|---:|
| nikic | 0.674156004 | 32.58% |
| symfony | 0.673102166 | 32.69% |
| own | 0.677566438 | 32.24% |

PHP 8.4.28, Cachegrind with OPcache enabled and JIT disabled. [Artifact](https://github.com/KaririCode-PHP/parser/actions/runs/48275418223/artifacts/16268922248), SHA-256 54b6dee99563f1034a20e7d1fbaba21a86c353b666377e78ec3f87196c29583b. The locked gate is unchanged. Instruction counts are not physical cycles or latency.

## Validation

[PR #197](https://github.com/KaririCode-PHP/parser/pull/197) merged the supplied JIT changes after recovery of six evidence files and new span identity tests. Independent selective CI on `3ada2fa` measured 402 generated, 370 killed, 9 escaped, 23 skipped, 0 timeouts, 100% coverage and 97.6253% covered MSI. See [CI-MUTATION-FOLLOWUP.md](CI-MUTATION-FOLLOWUP.md). The supplied 99.19% result is a separate historical run. No full-library mutation score is inferred.
