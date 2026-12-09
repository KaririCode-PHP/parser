# Chapter 2 — Zend VM, OPcache SSA & the Tracing JIT Execution Model

> **Core thesis:** Writing fast PHP 8.4–8.6 code requires understanding what OPcache optimizes statically, what Zend Tracing JIT compiles into native x86-64/ARM64 machine code, and which PHP constructs silently abort traces.

---

## 2.1 The Three Execution Tiers of PHP 8.4–8.6

```mermaid
flowchart LR
    SRC["PHP Source"] --> LEX["Zend Lexer + Parser\n(zend_language_scanner.l)"]
    LEX --> OP["Zend Opcodes\n(op_array)"]
    OP -->|"Plain PHP (-d opcache.enable_cli=0)"| VM["Zend VM Interpreter\n(execute_ex)"]
    OP -->|"OPcache (-d opcache.jit=off)"| SSA["OPcache Optimizer\n(CFG + SSA + Type Inference + SCCP + DCE)"]
    SSA --> VM2["Optimized Zend VM\n(specialized opcodes)"]
    SSA -->|"Tracing JIT (-d opcache.jit=tracing)"| REC["Runtime Trace Recorder\n(HOT_LOOP / HOT_FUNC / HOT_RETURN)"]
    REC -->|"Guard passes"| NATIVE["Native Machine Code\n(IR backend -> x86-64 / ARM64)"]
    NATIVE -->|"Guard fails (Side Exit)"| EXIT["zend_jit_trace_exit\n(Back to execute_ex or Side Trace)"]
```

- **Plain PHP:** Re-parses scripts and executes unoptimized opcodes in `execute_ex()`.
- **OPcache (no JIT):** Runs multi-pass SSA optimization (constant folding, dead-code elimination, static type inference, specialized opcodes like `ZEND_FETCH_DIM_R` and `ZEND_MATCH` jump tables).
- **Tracing JIT (`opcache.jit=tracing`):** Observes runtime execution across function calls, records linear hot execution paths (**traces**) starting from hot loops/entries/returns, specializes them to the **exact runtime types observed**, and compiles them to native machine code with runtime **guards** (side exits) for unexpected types or branches.

---

## 2.2 Trace Formation, Side Exits & the 8,192 Exit-Counter Pool

Compiled traces may emit guards and side exits; exit counters are bounded by a configurable limit (`opcache.jit_max_exit_counters = 8192` by default).

```mermaid
stateDiagram-v2
    [*] --> Interpreting: Cold code in execute_ex()
    Interpreting --> Recording: Hot counter reaches threshold
    Recording --> Compiled: Reaches loop header, return, or trace link
    Recording --> Aborted: Unsupported opcode / inner loop / exit-from-loop / too many side exits
    Aborted --> Blacklisted: Repeated aborts on same root
    Compiled --> NativeExec: All runtime guards pass
    NativeExec --> SideExit: Guard fails (type mismatch / untaken branch)
    SideExit --> Recording: Exit counter hot (builds Side Trace)
    SideExit --> Interpreting: Exit-counter pool exhausted (8,192 cap!)
```

### Key Runtime Parameters That Govern Real PHP 8.4–8.6 Workloads

| Parameter / Limit | Default | Practical Impact on Typed OO Code |
|---|---|---|
| `opcache.jit_max_polymorphic_calls` | `2` | Limits polymorphic-call specialization; runtime receiver distribution and trace formation determine actual exits. |
| `opcache.jit_max_exit_counters` | `8192` | Constrains exit counters; exhaustion can prevent additional trace compilation. |
| `ZEND_FAST_CALL` (`try/finally`) | Version-dependent | Observed trace interruptions in selected hot frames (`ADR-022`). |
| Property hooks (`get`/`set`) | Call boundary | Hooks may invoke accessor code; specialization depends on the implementation. |
| `ZEND_COALESCE` (`??`) | Version-dependent | In selected traces emitted fallback handlers (`coalesce_fallback`) compared to `isset($arr[$k]) ? $arr[$k] : $default`. |

---

## 2.3 Why Fewer Instructions Do Not Guarantee Lower Latency

Cachegrind `Ir` counts instruction references in its instrumented execution, not hardware retired-instruction events, cycles or IPC [R7]. For CPU-bound work, a simplified model is time = instructions × cycles per instruction / effective frequency. A smaller count may coexist with more expensive instructions, helper calls, cache misses or guard exits. Establish those causes through profiles and, where available, hardware counters (`perf stat -e cycles,instructions,branches,branch-misses,cache-misses`); they cannot be inferred from Ir alone.

The historical JIT investigation reported 367.95 M Ir for production 4775254 and 413.82 M for nikic on the selected PHP 8.4.28 workload. Treat these as supplied research measurements, not the official competition result. The subsequent B3 candidate reported 364.15 M but failed independent compatibility CI [E3]. It is not deployed. Chapter 6 explains why.

## 2.4 Version Sensitivity

The PHP 8.4 IR JIT RFC [R6] documents the backend transition. The official post-197 results show a smaller relative JIT gap on the tested PHP 8.5 and 8.6 binaries (Chapter 7). Attributing the difference to specific register allocation, guard-hoisting or property-specialization changes requires a pinned php-src build, relevant commits and controlled experiments; those causal attributions are not established here. Record PHP 8.6 build provenance before treating the lane as a stable-release comparison; the version label alone does not establish it.

Run [`examples/01-enum-dispatch.php`](../examples/01-enum-dispatch.php) and [`examples/04-named-arguments.php`](../examples/04-named-arguments.php) across PHP `8.4`, `8.5`, and `8.6` to observe these differences directly.

Sources: [References R5–R7, E1–E3](../REFERENCES.md).
