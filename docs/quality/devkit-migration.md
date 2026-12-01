# DevKit 1.3.0 migration

All six workflows use the published PHAR with SHA-256 96e0620ad4853a11dd18fb14da1accfadb17a1e50db07ddd194c3852b8bf8776. The consumer retains its complexity baseline, mutation priority map, Infection configuration, test suites and P0 acceptance policy. Shared PHP and Python commands are invoked through kcode. Preflight run 46666201825 (a542af4) passed PHP 8.4/8.5, all shared evidence contracts, byte-identical coverage export, seven-prefix inventory parity and SBOM uniqueness. The 27 redundant implementation and test files are removed; the shared PHAR self-test replaces their local regression suites. Consumer priority mapping and independent certification contracts remain. The diagnostic pilot uses source-byte weights; measured-runtime tracing remains separate until the real PCOV-enabled smoke succeeds. No full gate or threshold is changed.

## Follow-up: v1.3.1

The six workflows now use DevKit 1.3.1 with release SHA-256 1833ad0491ad8cf1e8746bdff7413339cd235a35eb3f7307de3737bce004988f. The streamed-count fix was verified against a real 12-mutant trace. Only the opt-in distributed diagnostic instruments the full run and its shards; normal CI retains its uninstrumented full gate. First-run timing collection is not evidence of runtime-balanced speedup. The next experiment can use the compact historical profile. The diagnostic compares native populations and normalized outcomes without replacing the mandatory gate.

## CI efficiency follow-up

Ordinary PR CI is uninstrumented and does not launch auxiliary full mutation experiments. The separate Mutation runtime pilot defaults to six independent untraced shards with verified measured history and no full baseline. The strict timeout benchmark and same-run trace comparison remain explicit manual diagnostics. No gate or threshold was removed.
