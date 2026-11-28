# Security Policy — kariricode/parser

Part of the KaririCode Framework. Security baseline: OWASP ASVS 5.0, target
level 2 (`extra.kariricode.asvs` in `composer.json`), KaririCode
Specification V4.3.3 §20–§24 and §32.

## Reporting a vulnerability

E-mail **walmir.silva@kariricode.org** with a description, the affected
version and a minimal reproduction. Do not open a public issue for
vulnerabilities. The fix timeline is agreed per report.

## Supported Versions

| Version | Status |
|---|---|
| 4.1.0 | Release pending (see `docs/quality/QD-V433-COMPLIANCE.md`) |
| < 4.1.0 | Not supported: no earlier line was released from this repository |

## Threat Model

The parser reads PHP source it does not trust — files open in an editor, a
pull request in CI, code uploaded to an analysis service — and returns a
tree and diagnostics. It never executes, includes or evaluates that source.
The host (the editor, the linter, the service) is trusted code; so are the
`SymbolResolver`, the external cache and the event dispatcher it passes in.

```
untrusted source ──► PhpLexer ──► TokenCursor ──► PhpParser ──► tree + diagnostics
                                                     │
                     host: SymbolResolver, cache, dispatcher (trusted)
```

| Threat | Control in this package | Residual risk | ASVS 5.0 |
|---|---|---|---|
| Crashing the process with deep nesting | Statements and expressions nest at most 1024 levels; deeper input is one error (9625) and the rest of the source is skipped, so no tree is deep enough to exhaust the C stack when PHP frees it (ADR-012) | Trees built by hand, outside the parser, have no such bound | V15 Secure Coding and Architecture |
| Exhausting time or memory with errors | Recovery probes are budgeted (50 per parse, `ParseConfig::$errorBudget`); `DiagnosticBag` keeps at most 200 errors; the cascade window demotes follow-on errors (ADR-002, ADR-007) | Memory grows with the input: the cursor keeps the tokens of one parse and the tree mirrors the source; hosts bound the input size | V15 Secure Coding and Architecture |
| One source served another's tree | `AstCache` is keyed by the source text, so a hit is exact; `KaririCodeCacheBridge` keys the external cache by SHA-224, so a crafted source cannot collide with another's key (ADR-012) | The external cache stores and returns objects: it must be storage that untrusted parties cannot write, since a host cache that deserializes entries trusts their content | V11 Cryptography, V15 Secure Coding and Architecture |
| Running code through symbol lookups | `BuiltinRegistry` checks names with `function_exists()`, `class_exists($name, false)` and their siblings: no autoloader runs for a name taken from the source; constants the application defines never count | `SymbolResolver` implementations are the host's and must not load classes from source names | V15 Secure Coding and Architecture |
| Regular-expression denial of service | Patterns run on source are anchored (`\A`, `\G`, `\z`, or a line start for the heredoc closer) or single character classes, with no nested quantifiers; the heredoc label goes through `preg_quote()` | None known | V1 Encoding and Sanitization |
| Source text in diagnostics | Messages quote at most the offending lexeme and say what failed; positions come from spans (ADR-012) | A host that shows one user's diagnostics to another shows the lexemes they contain | V16 Security Logging and Error Handling |
| Misconfiguration | The package throws only for a parser set up wrongly: `ConfigurationException` with a `PsCode` (9900 duplicate grammar, 9990 missing statement context); syntax and semantic errors are diagnostics (ADR-011) | — | V13 Configuration |

## ASVS 5.0

Level 2 is the target. The controls above map to these requirements, each
with a test:

| Control | Test |
|---|---|
| Deep nesting is one error, not a crash | `ParserTest::testNestingDeeperThanTheLimitIsOneErrorNotACrash`, `ParserTest::testNestingAtTheLimitParses` |
| Errors are capped and follow-on errors demoted | `DiagnosticBagTest::testMaxErrorBudget`, `DiagnosticBagTest::testCascadeSuppression` |
| A cache hit is the tree of exactly that source | `AstCacheTest::testAHitIsTheTreeOfExactlyThatSource` |
| External cache keys are SHA-224 digests in the PSR-16 character set | `KaririCodeCacheBridgeTest::testTheExternalCacheGetsPsr16SafeKeysFromASha224Digest` |
| Symbol lookups never autoload; application symbols never count | `BuiltinRegistryTest::testLookupsNeverRunTheAutoloader`, `BuiltinRegistryTest::testConstantsTheApplicationDefinesNeverCount`, `BuiltinRegistryTest::testUserSymbolsNeverCount` |
| Messages carry no positions; the formatter prints the span once | `DefaultDiagnosticFormatterTest` |
| Invalid code is reported, not accepted silently | `InvalidSyntaxTest`, `RecoveryRegressionTest` |
| No secrets committed | `tools/secret-scan.php` and its self-test |

## Supply Chain

- Runtime dependencies are interfaces and exception bases only:
  `kariricode/contract` and `kariricode/exception`, which builds on the
  contract alone. `nikic/php-parser` is a development dependency, the
  oracle of the integration tests, never loaded by the package.
- `composer.lock` is committed, resolved from Packagist with a clean
  Composer home, with no path repository.
- `composer security` validates the manifest and the lock, audits the
  runtime lock and the toolchain lock (`.kcode/composer.lock`) for
  advisories, and scans the tree for secrets.
- `composer sbom` writes a CycloneDX 1.5 document; CI keeps it as a build
  artifact.
- The toolchain is pinned in `devkit.php`; CI installs kcode with a verified
  checksum, pins every action by its full commit SHA and runs the
  dependency review on pull requests.
- Release tags are created by the maintainer (Spec V4.3.3 §32).

## Hardening checklist for hosts

- Bound the size of the sources you accept; a parse holds its tokens and its
  tree in memory.
- Pass an external cache only if untrusted parties cannot write to it.
- Keep `SymbolResolver` implementations from loading classes by name.
- Show each user only the diagnostics of their own sources.

## References

- OWASP ASVS 5.0: https://owasp.org/www-project-application-security-verification-standard/
- PSR-16, Common Interface for Caching Libraries §1.2: https://www.php-fig.org/psr/psr-16/
- PHP `class_exists()`: https://www.php.net/manual/en/function.class-exists.php
- CWE-674, Uncontrolled Recursion: https://cwe.mitre.org/data/definitions/674.html
- CWE-1333, Inefficient Regular Expression Complexity: https://cwe.mitre.org/data/definitions/1333.html
