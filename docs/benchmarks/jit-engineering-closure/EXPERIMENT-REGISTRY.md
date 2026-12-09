# Experiment Registry — JIT Engineering Closure

Every optimization hypothesis investigated prior to and during this closure is recorded below with its source location, empirical outcome, and reopening criteria. Previously rejected experiments from SPEC-004 (§5.13–§5.28) were not repeated.

---

## 1. Prior Experiments (Historical Baseline up to `8cdc751` / PR #195)

| ID | Summary | Historical Status | Reason / Reopening Condition |
|---|---|---|---|
| H1 | Increase `opcache.jit_max_exit_counters` / warm-up rounds | **REJECTED** (SPEC-004 §5.15–§5.16) | Deployment-config workaround; did not eliminate wall-clock deficit. Reopen only diagnostically. |
| H2 | Enum identity statement dispatch / complete `OPERANDS` table / `isset` switch | **REJECTED** (SPEC-004 §5.15) | Regressed tracing JIT & instruction count vs string-keyed `match ($kind->name)` jump table. |
| H3 | Remove `readonly` or native PHP type declarations | **REJECTED** (ARFA / Constraint) | Violates public API and native typing contracts. |
| H4 | Endpoint pooling / partial packed `Span` materialization / serialization shortcuts | **REJECTED** (SPEC-004 §5.21–§5.24) | Altered observable native equality (`==`), endpoint identity, or serialization aliasing. |
| H5 | Methods-only persistent inheritance overlay | **REJECTED** (SPEC-004 §5.17) | Cut memory (`42 → 18 MiB`) but regressed type-checking latency (`138 → 188 ms`). |
| H6 | Unconditional interpolation coordinate cache | **REJECTED** (SPEC-004 §5.19) | Regressed dense and randomized interpolation inputs. |
| H7 | `cannotCloseBraced()` skipping fragment lexing unconditionally | **REVERTED** (§5.17), then **RE-SCOPED** (PR #192 §5.25) | Only valid for proven unbudgeted suffixes with zero diagnostic/budget divergence. |
| H8 | `NativeTokenStream::skip()` copy-on-write fix | **ACCEPTED** (PR #195) | Already landed in `8cdc751`; not reimplemented. |

---

## 2. New Experiments Executed in This Closure (`perf/jit-engineering-closure`)

All candidates were screened sequentially on PHP 8.4.28 OPcache Cachegrind (`nikic` corpus), `opcache.jit_debug=0x3b000` (PHP 8.4.28 `nikic`), and paired rotated tracing JIT benchmarks (`5 rounds × 15 samples`, CPU 0, PHP 8.4.28 / 8.5.13 / 8.6.0).

| ID | Commit | Hypothesis & Exact Targets | OPcache `nikic` Ir (Ratio) | 8.4 `jit_debug` (Aborts / BL / Buf) | Tracing JIT Screening Effect | Decision |
|---|---|---|---|---|---|---|
| **BASE** | `8cdc751` (`2cc6bcd`) | Consolidated post-PR #195 production baseline | 514.15 M (`0.683633`) | 952 / 858 / 611.6 KiB | 8.4 `1.094`, 8.5 `1.070`, 8.6 `0.995` | Baseline |
| **E1** | `aa55dff` | Remove hot-path named args in `Span::merge()`/`mergePacked()` & `NativeTokenStream::project()`; extract `lineStart()`; hoist `$t->span->start` hook read out of `StringInterpolation::fragmentTokens()` loop | 513.62 M (`0.682927`, **−0.53 M**) | 956 / 836 / 634.8 KiB; **hook aborts 8→0** | 8.4 `1.071` (MinRat `1.121→1.083`), 8.5 `1.049` | **ACCEPTED** |
| **E2** | `6aeac7f` | Fast-path `Node::extent()` for empty attributes; replace `finally` with `catch (\Throwable)` in `ExpressionParser::parseTarget()`; columnar fast path `parseArgument()` + `parseArgumentStreamed()`; remove `COALESCE`/`FETCH_CLASS_CONSTANT` in `plainString()`, `parseClassBody()`, `endStatement()`, `parseIf()` | 512.38 M (`0.681276`, **−1.24 M**) | **847 / 720** / 625.5 KiB | 8.5 `1.035`, 8.6 `0.987` (4/5 wins) | **ACCEPTED** |
| **E3a** | *(reverted)* | ADR-022 deferred hypothesis: retain `TokenCursor` in a parser-local `ExpressionParser::$cursor` property across 66 private methods to eliminate `TokenCursor` parameter checks | 513.09 M (`0.682221`, **+0.71 M**) | 863 / 748 / 628.7 KiB | **Regressed:** 8.5 `1.035→1.082`, 8.6 `0.987→1.006` | **REJECTED** |
| **E4** | `c6afae7` | Add `TokenCursor::joinPrevious()` + `joinSpanToOffset()` replacing 37 `$cursor->join(..., $cursor->previousHandle())` call sites; remove 16 redundant `$kinds !== null &&` guards before `isset($kinds[...])` | 510.02 M (`0.678139`, **−2.36 M**) | 868 / 761 / 629.1 KiB; **exit exhaust 346→303** | 8.4 `115.05 ms` (`1.074`), 8.5 `104.65 ms`, 8.6 `102.75 ms` | **ACCEPTED** |
| **E5** | `0c7048c` | Eliminate remaining cursor `COALESCE`/`FETCH_CLASS_CONSTANT` in `check`/`match`/`isAtEnd`/`rereadLexeme`/`rereadSpan`/`previousKind`; inline columnar `peekKind(1)` in `dispatchStatement()`; cache `$pos`/`$lexemes` in `ExpressionParser::parse()` leaves; fast-path `parseModifiers()`; extract `appendParameterComments()` guarded by `$this->comments->byToken !== []` | 509.20 M (`0.677050`, **−0.82 M**) | 862 / 756 / 632.8 KiB | 8.4 MinRat `1.082` (1.02× spread), 8.5 MinRat `1.034` | **ACCEPTED** |
| **E6** | `b9da3f7` | Add `TokenCursor::joinExpect()` for `parseCall`/`parseSubscript`/`parseMemberAccess`/`parseStaticAccess`; avoid wasted `consumeHandle()` on plain identifier member/static calls (`advance()` + `joinPrevious()`); hoist `TokenKind` locals in `NativeTokenStream::project()`; prioritize `LeftParen` (`id === 40`); guard `skip()` with `$last > $i` | 509.10 M (`0.676919`, **−0.10 M**) | **838 / 752 / 654.7 KiB** (> nikic 651.8 KiB) | **8.5 flipped `1.070→0.990` (3/5 wins)**; **8.6 `0.980` (5/5 wins)**; 8.4 MinRat `1.067` | **ACCEPTED** |
| **E7** | `0d3f51d` | Add `\strlen($written) <= 3` guard before `\strtolower()` in `Deprecations::noteTypeName()`; hoist repeated terminator/modifier array literals to `private const array` (`BLOCK_END`, `IF_ALT_END`, `ENDIF_END`, `READONLY_CLASS`); columnar fast return in `parseAttributeGroups()`; use `joinExpect()` in `parseBlockStatement`, `parseAttributeGroup`, `parseTypeAtomAt`, `parseGrouping`, `parseArrayLiteral`, `parseList`, `parseIsset`, `parseParenthesizedOperand`, `parseExit`, `parseMatch`, `parseMemberName` | **507.01 M (`0.674144`, −2.09 M)** | **780 / 715** / 646.8 KiB | 8.4 `114.39 ms` (`1.076`), 8.6 `0.981` (4/5 wins) | **ACCEPTED** |

### Diagnostic IR Micro-Probes (No Production Change)

| Probe | Question | Observed JIT IR (`opcache.jit_debug=0x1000000`) | Outcome |
|---|---|---|---|
| **P-IR1** | Enum comparison encoding: local enum var vs `TokenKind::X` vs `$k->name === 'X'` | Local enum var: **1 C call / 9 guards / 91 IR**; `TokenKind::X`: 4 C calls / 12 guards / 132 IR; `->name === 'X'`: 4 C calls / 11 guards / 186 IR | Informed **E6** (`NativeTokenStream::project()` loop hoisting) |
| **P-IR2** | `++$this->position` on `public private(set) int` vs `private int` vs `$this->pos = $this->pos + 1` | `++$this->position` emits identical IR (`zend_jit_inc_typed_prop`, `CALL/2`) regardless of `private(set)`; `$this->pos = $this->pos + 1` is worse (`CALL/4`) | **REJECTED** changing `++$this->position` |
| **P-IR3** | Why did **E3a** (`ExpressionParser::$cursor`) regress? | `TokenCursor` is `final`, so Zend JIT compiles `RECV` as a single pointer equality check (`ce == TokenCursor_ce`), whereas loading `$cursor = $this->cursor` added `FETCH_OBJ_R` + refcount churn on every private call while `parse()` still needed a cursor parameter check | Confirmed **E3a REJECTED**; do not reopen unless Zend eliminates property-load refcount barriers |
