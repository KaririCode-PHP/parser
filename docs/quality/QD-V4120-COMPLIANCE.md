# QD-V4120-COMPLIANCE: kariricode/parser

Quality record of version 5.2.1 against KaririCode Specification 4.12.0 (§29.4).
The gates ran on 2027-01-02 on revision [`ad0f922c4`](https://github.com/KaririCode-PHP/parser/commit/ad0f922c41cf277ddf253d89d7f007486d215a55),
with PHP 8.4.29, the official KaririCode DevKit 1.15.0 (`kcode.phar`, SHA-256
`27d68088e0d467b7c1f2a3349dab10608198415d88ef086192c7b56169a1bc9a`) and the tools locked in `devkit.lock`.
The commit after it changes documents only: it adds the version, its date and these results.

- **Status: PASS** (G1, G4 and G5)

**Standards:** Specification 4.12.0; ARFA 1.3 level 1; ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`).

G6, the security gate of §24, runs on the exact commit of the release, so its result cannot be
in this file: the GitHub release carries its evidence (§24.7).

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Static analysis | `composer phpstan` | level max, no error, no baseline | no error | pass |
| Code style | `composer cs-check` | no file to fix (`@PER-CS3x0`) | 0 of 630 files | pass |
| Complexity | `composer complexity` | budgets of §13, cognitive complexity included | 2,898 methods within the budgets, 31 accepted | pass |
| Algorithmic cost | `composer perf-audit` | no finding outside the baseline (§13.3) | 333 files, 0 findings, 0 accepted | pass |
| Instruction counts | `tools/quality/performance-gate.py` (ADR-021) | each ratio to nikic/php-parser within 1% of its baseline (§13.4) | OPcache, JIT off: nikic 0.6761 (-2.53%), symfony 0.6758 (-2.32%), own 0.6759 (-3.69%) | pass |
| Unit tests | `composer test` | every suite passes; no failure, warning, deprecation or risky test | 4,712 tests, 194,746 assertions, 76 skipped | pass |
| Coverage | `kcode test --coverage` | §19.5: 90% of the domain, 80% overall | lines: 98.11% (14,913 of 15,200), domain 98.12% (14,664 of 14,945); branches: 92.37% (19,309 of 20,905), domain 92.34% (19,072 of 20,653), a lower bound | pass |
| Mutation | the ten parts of CI, which cover all of `src/` | MSI and covered-code MSI at least 80% (§19.4) | covered-code MSI 96.5%, 24,328 mutants, 830 not detected | pass |
| Conformance | `composer test-conformance` | the rules of §29.2 pass | 77 tests, 21,926 assertions, part of the suite above | pass |
| Type coverage | `composer psalm` | error level 1, no error, no baseline | no error | pass |
| Security | `composer security` | no advisory, no secret, the fail-closed suite passes (§24) | no advisory in the project and toolchain locks, 0 secrets, 42 fail-closed tests | pass |
| Specification | `kcode spec:check` | nothing failed | 7 checks passed, 1 warning | pass |
| Examples (§17.3) | `kcode docs:examples:run` | every example that is not illustrative runs | 298 run, 9 illustrative | pass |

The warning of `spec:check` says that DevKit 1.15.0 checks against Specification 4.11.0, and the package declares 4.12.0.

The 76 skipped tests compare the parser with PHP 8.6, which is not the version that runs here. The count of mutants has 83 that ended
in an error, 10 with a syntax error, 9 that ran out of time and 175 that the tool skipped. The score leaves the skipped ones
out, counts the errors as detected and a timeout as not detected. The tests alone kill 95.4% of all the mutants.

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

[CI run 53291543812](https://github.com/KaririCode-PHP/parser/actions/runs/53291543812) ran every check above except coverage and the instruction counts, with the mutation
of the whole `src/`. Another job ran the same 4,712 tests with PHP 8.5 and the lowest dependencies, and no test fails.
[Performance run 53290019571](https://github.com/KaririCode-PHP/parser/actions/runs/53290019571) counted the instructions.

Coverage ran on the same revision in a container without network, with PHP 8.4.29: PCOV for the lines and Xdebug 3.4.5 for the
branches. The domain is `src/Core`. Xdebug 3.4.5 ends with a memory error when a generator resumes, and lists every path of a
function for each test, so the count used a build of it that checks that bound and leaves out the paths. It gives the same count
as Xdebug 3.4.5 for `kariricode/dotenv`, which both can measure. Each test file ran in a process of its own, and the results
were joined.

The branch count is a lower bound: 3 of the 252 test files (`CommentOracleConformanceTest`, `ModifierListTest` and
`MutationControlFlowEdgesTest`) did not end within 400 seconds under Xdebug and are left out, and one test that measures time
fails under it; all of them pass without it. The record of 5.1.0 has 97.10%, counted on a copy of `src/` whose function calls
have a leading backslash. This count is of `src/` as it is, where PHP 8.4 compiles a call such as `substr()` to two branches
and the second, a function of that name in the namespace, does not exist.

The lock has `kariricode/contract` 3.0.0 and `kariricode/exception` 3.1.0. The record of 5.1.0 is
[QD-V4110-COMPLIANCE](QD-V4110-COMPLIANCE.md).

## Not automated

Two gates wait for a reviewer, and are **open** for 5.2.1:

- **G2, the content:** C1–C5 of §17.1, the README rules of §17.2, and whether each document serves its kind (§17.6).
- **G3:** a manual review for P0 issues. [Issue #276](https://github.com/KaririCode-PHP/parser/issues/276) names four limits of 5.1.0: this version corrects one of them, and the issue stays open.

The corrections since 5.1.0 were written or integrated by an AI agent (Claude), which does not review its own work. G4 is met:
`composer.json` declares both levels, and the conformance tests check it. The review of 5.1.0 is in
[its record](https://github.com/KaririCode-PHP/parser/blob/v5.1.0/docs/quality/QD-V4110-COMPLIANCE.md); it does not cover what changed since.
