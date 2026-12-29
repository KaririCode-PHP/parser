# QD-V4110-COMPLIANCE: kariricode/parser

Quality record of version 5.1.0 against KaririCode Specification 4.11.0 (§29.4).
The gates ran on 2026-12-28 on revision [`59c15594a`](https://github.com/KaririCode-PHP/parser/commit/59c15594a9fda98956e576ee9af7fb8e0b1ac140),
with PHP 8.4.29, the official KaririCode DevKit 1.15.0 (`kcode.phar`, SHA-256
`27d68088e0d467b7c1f2a3349dab10608198415d88ef086192c7b56169a1bc9a`) and the tools locked in `devkit.lock`.
The commits after it add these results and corrections of documents, and change nothing else.

- **Status: PASS** (G1, G4 and G5)

**Standards:** Specification 4.11.0; ARFA 1.3 level 1; ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`).

G6, the security gate of §24, runs on the exact commit of the release, so its result cannot be
in this file: the GitHub release carries its evidence.

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Static analysis | `composer phpstan` | level max, no error, no baseline | no error | pass |
| Code style | `composer cs-check` | no file to fix (`@PER-CS3x0`) | 0 of 630 files | pass |
| Complexity | `composer complexity` | budgets of §13, cognitive complexity included | 2,888 methods within the budgets, 31 accepted | pass |
| Algorithmic cost | `composer perf-audit` | no finding outside the baseline (§13.3) | 333 files, 0 findings, 0 accepted | pass |
| Instruction counts | `composer perf-cachegrind` | each lane within 1% of its baseline (§13.4) | parser-nikic: 468,490,817 opcache (-3.95%) instructions per steady pass | pass |
| Unit tests | `composer test` | every suite passes; no failure, warning, deprecation or risky test | 4,638 tests, 194,588 assertions | pass |
| Coverage | `kcode test --coverage` | §19.5: 90% of the domain, 80% overall | lines: 97.99% (14,899 of 15,204), domain 97.98% (14,783 of 15,088); branches: 97.10% (18,329 of 18,877), domain 97.10% (18,209 of 18,752); counted on a copy of `src/` in which the 167 unqualified calls of functions such as `substr()` have a leading backslash, because PHP 8.4 compiles each of them to two paths and the second one, a function of that name in the namespace, does not exist (a lower bound: 91 tests that Xdebug cannot follow in a useful time left out of the branch count) | pass |
| Mutation | `composer mutation` | MSI and covered-code MSI at least 80% (§19.4) | covered-code MSI 96%, 3,827 mutants, 131 not detected | pass |
| Conformance | `composer test-conformance` | the rules of §29.2 pass | 77 tests, 21,910 assertions, part of the suite above | pass |
| Type coverage | `composer psalm` | error level 1, no error, no baseline | no error | pass |
| Security | `composer security` | no advisory, no secret, the fail-closed suite passes (§24) | no advisory in the project and toolchain locks, 0 secrets, 42 fail-closed tests | pass |
| Specification | `kcode spec:check` | nothing failed | 8 checks passed, 0 warnings | pass |
| Examples (§17.3) | `kcode docs:examples:run` | every example that is not illustrative runs | 298 run, 9 illustrative | pass |

Complexity accepts 31 legacy breaches (§13.2), listed in `tools/complexity-baseline.json`:

- `PhpLexer::scanIdentifierOrKeyword` (cyclomatic): Identifiers, keywords and the PHP 8.4 compound tokens such as `private(set)`, recognised in one pass (ADR-005, SPEC-002).
- `PrettyPrinter::printProperty` (cyclomatic): Modifiers, asymmetric visibility, type, default and hooks of a property, in source order.
- `PrettyPrinter::callee` (cyclomatic): The parenthesisation rules that keep `($this->cb)()` a call of a property and dynamic member names intact.
- `StringInterpolation::layout` (cyclomatic): Indentation removal for flexible heredocs, line by line, as PHP 7.3 defines it.
- `PhpParser::parseClassLike` (cyclomatic): Class, interface, trait and enum headers with their modifiers, attributes and clauses.
- `PhpParser::parseParameterList` (cyclomatic): The parameter loop with the columnar kind reads inline; one test per parameter keeps the deprecation scan (ADR-016) off lists with no default, where a helper would cost a call per list.
- `NativeTokenStream::project` (cyclomatic): The indexed path's lexer loop: one pass over PhpToken::tokenize() with operators, keywords, variables, identifiers, `(` and plain strings inline; splitting it costs a call per token on the hot path (ADR-005).
- `ExpressionParser::parse` (cyclomatic): The Pratt loop: the leaf switch and the infix arms inline, so a leaf costs no call and an operator one; each split adds a call per expression node on the hot path (ADR-001, ADR-006).
- `PhpLexer::tok` (parameters): Kind, lexeme and the start position (offset, line, column) of a token, without allocating a Position per call on the hot path (ADR-005).
- `PhpLexer::emitDiagnostic` (parameters): Code, message and the position (offset, line, column) of a lexical diagnostic, on the hot path (ADR-005).
- `StringInterpolation::braced` (parameters): The token, the opening offset, where the scan starts, the diagnostic bag and the `${` flavour.
- `StringInterpolation::literal` (parameters): The token, the byte range, the kind, the heredoc indentation and the body start of one literal part.
- `InterfaceNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).
- `FunctionNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).
- `PropertyNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).
- `EnumNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).
- `ClassNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).
- `ClassConstantNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).
- `PropertyHookNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).
- `ParamNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).
- `MethodNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).
- `TypeNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).
- `ClosureNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).
- `StaticCallNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).
- `PropertyAccessNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).
- `ArrowFunctionNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).
- `MethodCallNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).
- `ForStmtNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).
- `ForEachNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).
- `IfNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).
- `TraitAliasNode::__construct` (parameters): AST node: every parameter is a promoted readonly child or attribute of the node. The base Node keeps a mutable attribute bag for withAttribute(), so the class cannot be declared readonly and the parameter-object exemption does not apply (ADR-010).

## Reproduction

[CI run 52401788688](https://github.com/KaririCode-PHP/parser/actions/runs/52401788688) ran every check above except coverage and the instruction counts,
which CI does not repeat. Coverage ran on the same revision in a container without network, with PCOV for lines and Xdebug for branches, PHP 8.4.27: `kcode test --coverage`, and PHPUnit with `--path-coverage`. Xdebug 3.4.5 had one correction there, a bounds check that it lacks when a generator resumes and without which it can end the process.
The instruction counts ran in a container without network, with Valgrind 3.24.0 and PHP 8.4.28, the build of the baseline.

## Not automated

An independent reviewer decided these gates on 2026-12-28, on revision
`78b961ce56b2bc3bf6681ea1e67f218737521b4f`. The reviewer is an AI agent (Claude) that wrote
none of the changes, apart from the wording of the corrections it asked for. Another such agent had
reviewed the library in depth before.

| Gate | Decision | What it rests on |
|---|---|---|
| G2, the content: C1–C5 of §17.1, the README rules of §17.2, and whether each document serves its kind (§17.6) | Accepted | Two earlier reviews read the documentation against the code, and their corrections are in place, among them the form of `declare` that the parser refuses. This review read every change since then, the README, SECURITY.md, CONTRIBUTING.md and the whole 5.1.0 section of the changelog, and tried what the changelog says about the two experimental indexes on 5.0.2 and on this version: the version, the supported versions and the required kariricode/exception ^3.0 agree. It had these texts corrected: UPGRADING.md did not name ext-ctype and the changed names of the experimental indexes, SECURITY.md, SPEC-001 and SPEC-002 gave names that no test has, SPEC-003 claimed Specification 4.11.0 for a matrix written for 4.6.0, and CONTRIBUTING.md pointed to the wrong record for equivalent mutants. |
| G3: a manual review for P0 issues | Accepted, no P0 | Two earlier reviews found no critical defect. Only two experimental classes changed in code since 5.0.2; they gave the right names in 45,000 generated sources, and 616 real files have the same diagnostics as before. 74 deep or long shapes, 62,642 altered sources and 4,824 pairs of cached and fresh parses held. Since then nothing under src/ has changed. This review found no use of the exception classes that Exception 3.0 replaced and ran the exception tests and the fail-closed tests with Exception 3.0.1. The string that parses slowly without limits stopped within half a second with the limits that the README shows. |
| G4: the declared levels have evidence | Accepted | Earlier reviews checked six ASVS 5.0 level 2 rows of SECURITY.md against the code; neither the rows nor the code has changed since. This review compared every test that the table names with the tests of the package: all of them exist, fourteen under a newer name that the table now gives. The 77 conformance tests, which cover the ARFA 1.3 level 1 rules and the declarations in composer.json, passed. |

The decision covers the commits after that revision as well: they add 11 corrections of documents in the reviewer's own words and this record,
and change nothing else.

This review did not run the complete test suite, mutation testing, the comparison with the PHP compiler or the performance measurements. Four limits stay open, none of them new. A `declare` whose body is one statement without braces is an error, although PHP accepts it. Without `ResourceLimits`, a string that opens many `{$` parses in time that grows with the square of their number. Printing or dumping a very deep tree is slow. `__halt_compiler()` inside an expression is read as a function call, although PHP refuses it. The README names the first three and shows the limits to set for code from strangers.
