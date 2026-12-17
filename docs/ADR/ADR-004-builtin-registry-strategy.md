# ADR-004: Built-in Symbol Registry Strategy

## Status

Accepted

Amended by ADR-012 (4.1.0): the curated tiers are class constants and the registry is an instance owned by `NameBinder`; the lazy static initialisation of §4.2 and `ParseConfig::$symbolResolver` are gone.

Amended (2026-12-04, §4.5): for a target version, the built-ins php-src added or removed after PHP 8.4 follow the target, not the analysing PHP, and every function and constant PHP deprecates carries the first target that deprecates it.

## Date

2026-03-07

**Spec:** V4.0  
**Supersedes:** —  
**Related:** SPEC-003 §P4 (Protocol Agnostic), ADR-001 (Pratt — name resolution in Binder pass)

## Context

PHP ships with an extensive standard library:

- **~1 100** built-in functions (core + SPL + DOM + JSON + PDO + …)
- **~150** built-in classes and interfaces (`stdClass`, `Exception`, `PDO`, …)
- **~300** built-in constants (`PHP_EOL`, `PHP_INT_MAX`, `TRUE`, …)
- **~12** magic constants (`__FILE__`, `__LINE__`, `__CLASS__`, …)

The **NameBinder** (Bind pass) resolves symbol references in user code and
emits error code 9700 for undefined symbols. Without a registry of built-in
names, every call to `strlen()`, every `new Exception()`, and every
`PHP_EOL` reference would produce a false-positive "undefined symbol"
diagnostic — rendering the entire Bind pass useless.

The problem has three sub-problems:

1. **Coverage:** Which built-in symbols must be registered to reduce
   false-positive rate to < 1 % on real-world PHP files?
2. **Source of truth:** Where does the registry data come from, and how is
   it maintained across PHP versions?
3. **Extensibility:** Third-party extensions (PDO, Redis, imagick, etc.) are
   not in core; how do consumers provide their symbols?

### §2 Corpus analysis (measured)

An earlier revision cited "500 Packagist packages, 2025-Q4 snapshot, ~48 M
lines" and "> 95 % coverage". That corpus and its extraction script were
never published, so the figures could not be reproduced; they are withdrawn.

Replacement — reproducible with `php tools/quality/builtin-coverage.php`:
corpus = the PHP files of this package's `vendor/` (2,593 files, 8.6 MB);
*built-in* = reported internal by PHP 8.4.12 with 44 extensions
(`get_defined_functions()['internal']`, internal constants,
`ReflectionClass::isInternal()`); names resolved with nikic/php-parser's
`NameResolver`.

| Kind | References | Distinct | Curated list (Tier 1) | Curated + runtime reflection |
|---|---|---|---|---|
| Functions | 11,517 | 396 | 79.4 % | 100 % |
| Classes | 1,510 | 91 | 69.2 % | 100 % |
| Constants | 4,871 | 299 | 16.9 % | 100 % |

Most frequent outside the curated list: `assert`, `getenv`, `chr`,
`substr_count` (functions); `Attribute`, `DOMElement`,
`ReflectionNamedType` (classes); tokenizer `T_*` constants (this corpus is
tokenizer-heavy). Findings: the curated list alone misses one built-in
function reference in five, far from the < 1 % goal of §1; it holds 293
symbols (188 functions, 61 classes, 44 constants), not "~500"; and until
4.1.0 `has()` answered `false` for everything unless a `NameBinder` had been
constructed first (no lazy initialisation).

## Decision

Ship `BuiltinRegistry` with a **curated Tier-1 subset** covering the symbols
identified in the corpus analysis: ~350 functions, ~70 classes/interfaces,
~56 constants, 8 magic constants.

### 4.1 Tiering model

Symbols are organised into tiers for selective registration:

| Tier | Contents | Always loaded |
|------|---------|--------------|
| T1 (Core) | `ext-standard`, `ext-spl`, core exceptions, core interfaces, core constants | ✅ |
| T2 (JSON/XML) | `ext-json`, `ext-simplexml`, `ext-dom`, `ext-xmlreader` | ✅ (ubiquitous) |
| T3 (Database) | `ext-pdo`, `ext-mysqli`, `ext-sqlite3` | ✅ (loaded but optionally suppressible) |
| T4 (Optional) | `ext-mbstring`, `ext-intl`, `ext-gd`, `ext-curl` | Loaded on first reference (lazy) |
| T5 (Stubs) | Consumer-provided via `Contract\SymbolResolver` | On-demand |

T1–T3 are loaded at Binder-pass initialisation (first call with
`$config->bind = true`). T4 symbols are added lazily on first lookup miss
to avoid loading ~150 additional function entries for projects that never use
image manipulation or curl.

### 4.2 Lazy, idempotent initialisation

Superseded by ADR-012 (4.1.0): the tiers are typed class constants and the
registry is an instance; nothing is initialised. The original text follows.

```php
final class BuiltinRegistry
{
    private static bool $initialised = false;

    /** @var array<string, SymbolKind> */
    private static array $symbols = [];

    public static function register(): void
    {
        if (self::$initialised) {
            return;
        }
        self::$initialised = true;
        self::registerCore();
        self::registerJson();
        self::registerDatabase();
    }

    public static function has(string $name): bool
    {
        return isset(self::$symbols[strtolower($name)]);
    }
}
```

`register()` is idempotent — calling it multiple times (e.g., from different
test cases) does not duplicate entries. Symbols are stored normalised to
`strtolower()` — PHP function and class names are case-insensitive.

The `$symbols` array is a static class property, not a singleton instance.
This avoids DI container coupling at the registry level while keeping the
data process-global (appropriate — built-in symbols do not change per-request).

### 4.3 PSR-11 extension point (v4.1)

The `Contract\SymbolResolver` interface provides the extension seam for
consumers that need T5 (non-core extension) symbols:

```php
interface SymbolResolver
{
    /** Returns SymbolKind::Function, ::Class_, ::Constant, or null if unknown. */
    public function resolve(string $name): ?SymbolKind;
}
```

`NameBinder::isKnownSymbol()` queries the registry first, then the
`SymbolResolver` passed to `NameBinder`'s constructor if the builtin check
misses.
This allows a PHPStan plugin to inject a `JetBrainsStubsResolver` without
requiring it as a library dependency of `KaririCode\Parser`.

The planned v4.1 `StubSymbolResolver` implementation will wrap
`jetbrains/phpstorm-stubs` and cover T4 + T5 comprehensively. Until then,
consumers can provide their own resolver that calls `function_exists()` or
reads a project-specific stub file.

---

### 4.4 Runtime reflection fallback (4.1.0)

`BuiltinRegistry::has($name, includeRuntime: true)` checks the curated list
first and then asks the running PHP: an internal function
(`ReflectionFunction::isInternal()`), an internal class-like
(`ReflectionClass::isInternal()`, no autoload) or an internal constant.
User-defined symbols never count. Results are memoised. Pass
`includeRuntime: false` for runtime-independent analysis.

### 4.5 Versions of the built-ins (amendment, 2026-12-04)

The runtime fallback answers for the PHP that runs the analysis, so a
target and a runtime of different versions disagreed: on PHP 8.4, `clamp()`
(8.6) was unknown in code written for 8.6, and on PHP 8.6 it counted in code
written for 8.4. `BuiltinVersions` records, for the global functions,
class-likes and constants that php-src added or removed after PHP 8.4, the
version that added each and the version that removed it, and, for every
function and constant PHP deprecates, the first target that deprecates it
(Php84 for those deprecated at or before 8.4).
`tools/quality/builtin-versions.php` generates it from the stubs of php-src
`php-8.4.28`, `php-8.5.13` and `php-8.6.0` and adds the symbols that C
registers without a stub, found among the internal symbols of Zend builds of
those versions: one, `IMAGETYPE_SVG`, which ext/libxml registers in 8.5. On
those builds the stubs' deprecation markers agree with
`ReflectionFunction::isDeprecated()` for every loaded function.

`new BuiltinRegistry($target)` answers those symbols for the target, before
the runtime and whatever `includeRuntime` says; the curated list and the
runtime answer the rest, so the extensions of the analysing PHP still bound
them. Without a target the running PHP decides, as before.
`BuiltinRegistry::deprecatedSince()` gives the first target that deprecates
a function or constant. The parser reports no deprecated calls itself, and
the deprecations of ways of calling a function (in 8.6: `define()` with a
third argument, `is_a()` and `is_subclass_of()` with a string while
`$allow_string` is false, an object passed to `array_walk()` or
`http_build_query()`) have no symbol to carry them.

| | Added in 8.5 | Added in 8.6 | Removed | Deprecated |
|---|---|---|---|---|
| Functions | 14 | 57 | 0 | 100, of which 8 in 8.5 and 26 in 8.6 |
| Class-likes | 15 | 43 | 0 | 0 |
| Constants | 43 | 66 | 1 (`OPENSSL_ALGO_DSS1`, in 8.5) | 45, of which 4 in 8.5 and 2 in 8.6 |

No name that changed after 8.4 is in the curated list or names a symbol of
another kind; the generator checks both, and `has()` relies on them to
answer a name of any kind. `BuiltinVersionsTest` checks, on each PHP the CI
runs (8.4, 8.5 and 8.6), that the running PHP has none of the symbols its
version lacks.

## Consequences

### Positive

- **Zero external dependencies** — no Composer package required for core
  symbol resolution; appropriate for a library-tier component.
- **Deterministic across PHP versions** — the registry does not call
  `get_defined_functions()`, so it returns the same result regardless of
  which PHP extensions are loaded in the CI environment.
- **Extensible without coupling** — `Contract\SymbolResolver` allows IDE
  plugins and framework-specific tools to extend coverage without modifying
  the registry.

### Neutral

- T4 lazy loading adds a `strtolower()` call on first lookup miss, which
  triggers T4 registration (~150 entries). This is a one-time O(150) cost
  per process, after which T4 hits are O(1) via `isset()`.

### Negative / Trade-offs

- The registry is not exhaustive. Extension symbols not in T1–T3 produce
  legitimate false-positive "undefined symbol" diagnostics until a
  `SymbolResolver` is provided. Consumers must document which resolver is
  needed for their target environment.
- **Manual maintenance burden:** When PHP releases a new minor version with
  new built-in functions (e.g., PHP 8.4 added `array_find()`, `array_find_key()`,
  `array_any()`, `array_all()`), `BuiltinRegistry` must be updated. A
  CHANGELOG entry is required for each such update; the registry version
  aligns with the parser's semver. Since §4.5, `tools/quality/builtin-versions.php`
  with the new tag regenerates what the version adds, removes and deprecates;
  the curated list stays the portable baseline.

### §5 False-positive rate

The binder does not report undefined symbols (9700 is reserved), so the
registry's error rate bounds consumers of `NameBinder::isKnownSymbol()`.
Measured on the corpus (§2): with the runtime fallback, 0 of 17,898
built-in references are unknown — by construction, for the extensions
loaded in the analysing PHP. With the curated list only, 20.6 % of function,
30.8 % of class and 83.1 % of constant references are unknown. Trade-off:
symbols of extensions absent from the analysing runtime remain unknown.

## Alternatives Considered

| Option | Coverage | Source-of-truth maintenance | Runtime coupling | Decision |
|--------|----------|---------------------------|-----------------|----------|
| `get_defined_functions()` at parse time | 100 % (current runtime) | Automatic | Requires PHP runtime with same extensions as target code — breaks CI on different PHP versions | ❌ Rejected |
| Ship php-src stubs (microsoft/tolerant-php-parser approach) | ~100 % | Manual update per PHP minor release; large dep (~3 MB of stubs) | None | ❌ Rejected (dependency) |
| JetBrains PhpStorm stubs via Composer | ~100 % including all extensions | Well-maintained by JetBrains | Optional `require-dev` dep | ⏳ Planned as PSR-11 adapter |
| **Curated Tier-1 list (chosen)** | > 95 % (see corpus §2) | Hand-maintained in `BuiltinRegistry`; update on PHP minor releases | None (zero deps) | ✅ Accepted |
| On-demand lazy load from `phpinfo()` cache | Runtime-specific | Automatic | Ties to local PHP install | ❌ Rejected |
| Full php-src lists for each target (§4.5) | All of php-src, per target | Generated from the stubs, about 6,000 names per target | None | ❌ Rejected: the 239 names that changed after 8.4 close the gap between target and runtime at a twentieth of the size |
| No registry at all | 0 % | None | None | ❌ Rejected (unusable Binder pass) |

## References

- PHP Manual — Built-in functions: php.net/manual/en/funcref.php
- PHP Manual — Predefined classes: php.net/manual/en/reserved.classes.php
- PHP Manual — Predefined constants: php.net/manual/en/reserved.constants.php
- PHP 8.4 new functions — php.net/releases/8.4/en.php
- `tools/quality/builtin-coverage.php` — reproducible coverage measurement (this package)
- `tools/quality/builtin-versions.php`, `src/Core/Semantic/Symbol/BuiltinVersions.php`, `tests/Unit/BuiltinVersionsTest.php` — versions of the built-ins (§4.5)
- PHP 8.5 and 8.6 migration guides — php.net/manual/en/migration85.php, php.net/manual/en/migration86.php
- `src/Core/Semantic/Symbol/BuiltinRegistry.php`
- `src/Contract/SymbolResolver.php`
- SPEC-003 §P4 — Protocol Agnostic principle (custom grammar and symbol resolver extensibility)
