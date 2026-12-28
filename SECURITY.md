# Security Policy — kariricode/parser

Part of the KaririCode Framework. Security baseline: OWASP ASVS 5.0, target
level 2 (`extra.kariricode.asvs` in `composer.json`), KaririCode
Specification V4.11.0 §20–§24 and §32.

## Policy boundaries

This policy covers official KaririCode releases and this repository's
published material. An upstream flaw is in scope even if first found in a
downstream application. Use synthetic data in reports; do not send credentials,
customer data, or production dumps.

Application teams review their integrations and operate their own deployments.
This policy does not offer incident response for third-party systems, a fixed
service level, or any additional warranty. It does not change the applicable
license, separate written agreements, or rights and obligations under
applicable law. This policy is not permission to test any system.

## Reporting a vulnerability

E-mail [security@kariricode.org](mailto:security@kariricode.org) with a description, the affected
version and a minimal reproduction. Do not open a public issue for
vulnerabilities.

## Risk-based remediation targets

For supported releases, a confirmed vulnerability in this package, in a runtime
dependency or in the tools that build a release is corrected within these
calendar days, counted from the day its severity is confirmed (ASVS 5.0 V15.1.1):

| Priority | Remediation target |
|---|---|
| Critical or actively exploited | Immediate triage; within 7 days |
| High | Within 30 days |
| Medium | Within 90 days |
| Low | Within 180 days |

They are targets, not guarantees. Specification §24.6 applies as well: a report is
acknowledged within 7 days and triaged within 14, in private, and disclosure is
coordinated. A stricter deadline of another policy comes first. An exception
records its reason, the mitigation, an owner and an expiry date.

## Supported Versions

| Version | Status |
|---|---|
| 5.x | Supported: fixes come in a patch or minor release of the 5.x line |
| 4.15 | Supported: fixes come in a patch or minor release of the 4.x line |
| 4.1 – 4.14 | Not supported: upgrade to the latest 4.x minor, which keeps the `@api` types compatible (ADR-019) |
| < 4.1 | Not supported: `v1.0.0` marks the early parser line that 4.1.0 replaced |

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
| Crashing the process with deep nesting or a long chain | Statements and expressions nest at most 1024 levels, and an expression stacks at most 8192 operators on one path; past either, one error (9625) and the rest of the source is skipped, as a defensive control (ADR-012); opt-in limits also account for shared recursion and AST depth (ADR-013) | Trees built by hand, outside the parser, have no such bound | V15 Secure Coding and Architecture |
| Exhausting the stack through the external cache | `KaririCodeCacheBridge` hands an external cache only trees that nest at most 512 levels as `serialize()` counts them, which `serialize()` writes inside the 2 MiB stack of a Fiber and `unserialize()` reads back; a deeper tree stays in process (ADR-012) | A host that serializes trees itself, outside the bridge, needs its own bound | V15 Secure Coding and Architecture |
| Exhausting time or memory with errors | Recovery probes are budgeted (50 per parse, `ParseConfig::$errorBudget`); `DiagnosticBag` keeps at most 200 errors; the cascade window demotes follow-on errors (ADR-002, ADR-007) | Opt-in budgets bound observed work; without them, a string that opens many `{$` without closing them parses in time that grows with the square of their number. Source, AST and temporary buffers still consume memory. Host isolation remains necessary | V15 Secure Coding and Architecture |
| Resource exhaustion or cancellation | ResourceLimits and ResourceBudget account for source bytes, tokens, observed nodes, depth and recursion; cooperative time/cancellation checks include native semantic traversal | Not a hard heap or deadline limit; native operations and legacy passes remain non-preemptible | V15 Secure Coding and Architecture |
| One source served another's tree | `AstCache` is keyed by the source text, so a hit is exact; `KaririCodeCacheBridge` keys the external cache by SHA-224, so a crafted source cannot collide with another's key (ADR-012) | The external cache stores and returns objects: it must be storage that untrusted parties cannot write, since the bridge refuses an entry that is not a tree but cannot tell a forged tree from a real one, and a host cache that deserializes entries trusts their content | V11 Cryptography, V15 Secure Coding and Architecture |
| Running code through symbol lookups | `BuiltinRegistry` checks names with `function_exists()`, `class_exists($name, false)` and their siblings: no autoloader runs for a name taken from the source; constants the application defines never count | `SymbolResolver` implementations are the host's and must not load classes from source names | V15 Secure Coding and Architecture |
| Regular-expression denial of service | Patterns run on source are anchored (`\A`, `\G`, `\z`, or a line start for the heredoc closer) or single character classes, with no nested quantifiers; the heredoc label goes through `preg_quote()` | Individual native regex and string operations are not preemptible by cooperative checks | V1 Encoding and Sanitization |
| Source text in diagnostics | Messages quote at most the offending lexeme and say what failed; positions come from spans (ADR-012) | A host that shows one user's diagnostics to another shows the lexemes they contain | V16 Security Logging and Error Handling |
| Misconfiguration | Configuration and strict-printing failures use `ConfigurationException` with a `PsCode` (9900 duplicate grammar, 9990 missing statement context, 9991 unprintable node); reentrant use and invalid window marks raise LogicException; resource exhaustion returns diagnostic 9626 and null AST (ADR-011, ADR-013) | — | V13 Configuration |

## ASVS 5.0

Level 2 is the target. The controls above map to these requirements, each
with a test:

| Control | Test |
|---|---|
| Deep nesting is one error, not a crash | `ParserTest::testNestingDeeperThanTheLimitIsOneErrorNotACrash`, `ParserTest::testNestingAtTheLimitParses` |
| A long chain of operators is one error, not a crash | `ChainLimitTest::testAChainLongerThanTheLimitIsOneErrorNotACrash`, `ChainWithinLimitTest::testAChainAtTheLimitParses` |
| Resource limits, cancellation and sequential reuse | `ResourceLimitsTest`, `GeneratedParserTest`; `composer fuzz-isolated` |
| Fail-closed resource and cancellation boundaries (§24.2) | `kcode test --group=fail-closed` selects the rejection and cancellation fault cases of `ResourceLimitsTest`, `TerminationBudgetCertificationTest` and `MutationCancellationContractsTest`, and the refused cache entries of `KaririCodeCacheBridgeTest` |
| Errors are capped and follow-on errors demoted | `DiagnosticBagTest::testMaxErrorBudget`, `DiagnosticBagTest::testCascadeSuppression` |
| A cache hit is the tree of exactly that source | `AstCacheTest::testAHitIsTheTreeOfExactlyThatSource` |
| External cache keys are SHA-224 digests in the PSR-16 character set | `KaririCodeCacheBridgeTest::testTheExternalCacheGetsPsr16SafeKeysFromASha224Digest` |
| An entry of the external cache that is not a tree is a miss (§24.2) | `KaririCodeCacheBridgeTest::testAnExternalEntryThatIsNotATreeIsAMiss` |
| A tree too deep to serialize stays out of the external cache | `KaririCodeCacheBridgeTest::testOnlyATreeWithinMaxDepthGoesToTheExternalCache`, `KaririCodeCacheBridgeTest::testATreeTooDeepToSerializeInAFiberStaysInProcess` |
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
  dependency review on pull requests. Dependency Review requires the repository
  dependency graph and applicable GitHub security features; an unavailable
  review is a blocked gate, not evidence of an advisory-free change.
- Release tags are created by the maintainer (Spec V4.11.0 §32).

## Hardening checklist for hosts

- Bound source bytes before parsing and enable `ResourceLimits`.
- Isolate untrusted work in restricted worker processes with external time,
  memory, output and concurrency limits.
- Treat diagnostic 9626 and a null AST as a rejected request.
- Keep cancellation probes non-throwing and do not reenter the active parser.
- The cursor window does not bound the AST, source or total RSS. The isolated
  fuzz harness is a test control, not a production sandbox.
- Pass an external cache only if untrusted parties cannot write to it.
- Keep `SymbolResolver` implementations from loading classes by name.
- Show each user only the diagnostics of their own sources.

## References

- OWASP ASVS 5.0: https://owasp.org/www-project-application-security-verification-standard/
- PSR-16, Common Interface for Caching Libraries §1.2: https://www.php-fig.org/psr/psr-16/
- PHP `class_exists()`: https://www.php.net/manual/en/function.class-exists.php
- CWE-674, Uncontrolled Recursion: https://cwe.mitre.org/data/definitions/674.html
- CWE-1333, Inefficient Regular Expression Complexity: https://cwe.mitre.org/data/definitions/1333.html
