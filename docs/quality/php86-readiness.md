# PHP 8.6 target readiness — normative inventory

Status (2026-12-04, re-verified 2026-12-12 below): `PhpVersion::Php86` target, reviewed by differential execution against Zend, nikic/php-parser, PHPStan's stubs, phpstorm-stubs, Psalm and the literature ([php86-review.md](php86-review.md)), and the default target since that review. Every change of the official migration guide is classified below; the ones a parser sees are implemented and checked against Zend 8.6.0, the runtime ones need no parser work. PHP 8.6.0 release: 2026-11-19. Sources: [release](https://www.php.net/releases/8_6_0.php), [new features](https://www.php.net/manual/en/migration86.new-features.php), [backward incompatible changes](https://www.php.net/manual/en/migration86.incompatible.php), [deprecated features](https://www.php.net/manual/en/migration86.deprecated.php), [new functions](https://www.php.net/manual/en/migration86.new-functions.php), [other changes](https://www.php.net/manual/en/migration86.other-changes.php).

## Language changes

| ID | Change | Parser work | Status and evidence |
|---|---|---|---|
| PHP86-PFA | Partial function application: `?` and `...` placeholders ([PFA v2](https://wiki.php.net/rfc/partial_function_application_v2), [optional placeholders](https://wiki.php.net/rfc/partial_function_application_optional_placeholder)) | Argument grammar, distinct AST, printer, version gate, restrictions, signature diagnostics | Done (#131–#140). `php86-lint-cases.php` (23 lint, 16 runtime fixtures), PFA signature oracle (28), version oracle (6). The compile checks re-verified by [#252](https://github.com/KaririCode-PHP/parser/pull/252) (2026-12-12): the argument layout of `zend_compile_args_ex()` with Zend's five messages for the first argument out of place, no compile error for a named placeholder given twice, the nullsafe check of `zend_compile_method_call()` on method calls only, `$this` exempt, nothing reported in an operand Zend does not compile, and a partial parent hook call refused as a closure (`partial_application/hook.phpt`, accepted before). |
| PHP86-READONLY | Readonly property defaults, readonly classes included | Version gate | Done (#131). |
| PHP86-OVERRIDE | `#[\Override]` on class constants and enum cases | Attribute applicability, inherited constant proof, conservative ancestry | Done (#132, #136). Zend's message since #252, naming the class (a trait's using class): `C::X has #[\Override] attribute, but no matching parent constant exists`. |
| PHP86-CONST-OBJECT | Property writes on objects held in constants ([RFC](https://wiki.php.net/rfc/const_object_property_write)) | Write-context rules per target (ADR-016) | Done in this change: the write rules of every target, with the 8.6 relaxation; Php84/Php85 report it with 9631. `write-context-cases.php`: 927 sources × 3 versions, with the by-reference returns and yields of nullsafe chains that Zend 8.6 rejects for calls too (`zend_is_variable_or_call()`). |
| PHP86-PARAM-DOC | Parameter doc comments, `ReflectionParameter::getDocComment()` ([RFC](https://wiki.php.net/rfc/parameter-doccomments)) | A parameter claims the comments between its parts and after it (ADR-015 amendment) | Done in this change: `php86-parameter-doc-cases.php`, 33 placements, 3 pinned divergences, checked against Zend 8.6 reflection. |
| PHP86-DEPRECATED | Compile-time deprecations: return in `finally`, returns and yields in `__construct`/`__destruct`, nullable `__debugInfo()`, the names `readonly`, `let`, `is` and `_` (declarations, imports and type names), class constants and enum cases called `namespace` | Notes by version, warnings 9630 (ADR-016) | Done, with the 8.5 and older compile-time deprecations: `deprecation-cases.php`, 423 sources × 3 versions; 19/19 deprecations Zend 8.6 raises on 14,844 vendor files; on the conformance corpus the 355 Zend 8.6 raises, none extra: the parser alone raises 351, and `PhpTypeChecker` the four overrides of internal methods with tentative return types (ADR-018). |
| PHP86-PFA-CLONE | Partial application of `clone()`: `clone(?)`, `clone($o, ?)` | Placeholders in the argument list of a clone call | Done in this change, found by the conformance corpus (`partial_application/clone.phpt`). |
| PHP86-PIPE-WRITE | Writes through the result of a pipe, which Zend 8.6 compiles as a call (GH-22490) | Write rules: a pipe result is a writable base under a property or a dimension, never a write target itself | Done in this change, found by the conformance corpus (`pipe_operator/gh22490.phpt`): 68 pipe sources × 3 versions in `write-context-cases.php`. |
| PHP86-ENUM | `__debugInfo()` on enums | None: Zend 8.4–8.6 lint accepts it, the check was at runtime | Verified, nothing to do. |
| PHP86-WEAKMAP | Reference assignment to a missing WeakMap offset | None: runtime | Out of the parser's scope. |
| PHP86-COW | By-reference foreach after array compaction | None for syntax; the array/reference analyses assume nothing about the old order | Out of the parser's scope. |
| PHP86-MAGIC | `??` and `empty()` after `__isset()` materializes a property | None for syntax; magic access stays conservative in the analyses | Out of the parser's scope. |
| PHP86-PACK | `pack()`/`unpack()` endianness modifiers | None: format strings at runtime | Out of the parser's scope. |
| PHP86-RUNTIME-DEPRECATED | Runtime deprecations: `define()` third argument, `is_a()`/`is_subclass_of()` with strings, `metaphone()`, `is_double()` and other aliases, objects passed to `array_walk()`, `http_build_query()` and stream filters, and the extension deprecations | Builtin metadata, if the semantic layer reports deprecated calls | Done for whole functions and constants (ADR-004 §4.5): `BuiltinRegistry::deprecatedSince()` gives the first target that deprecates each of the 100 functions and 45 constants php-src 8.6.0 marks deprecated (26 functions and 2 constants in 8.6). The deprecations of ways of calling a function have no symbol to carry them, and the parser reports no deprecated calls. |
| PHP86-BUILTINS | New functions, classes and enums: `clamp()`, `Time\Duration`, `Io\Poll\*`, `StreamError`, `ReflectionParameter::getDocComment()`, … | Versioned builtin metadata, no host reflection leakage | Done (ADR-004 §4.5): `BuiltinVersions`, generated from the stubs of php-src 8.4.28, 8.5.13 and 8.6.0 and the internal symbols of those Zend builds, holds the 57 functions, 43 class-likes and 66 constants 8.6 adds (and 8.5's 14, 15 and 43, and the constant it removes); `new BuiltinRegistry($target)` answers them for the target, not the analysing PHP. Methods such as `ReflectionParameter::getDocComment()` are not global symbols. |

## Gaps the PHP 8.6 differential found

These are not PHP 8.6 changes; the differentials of ADR-016 met them and they stay open, each pinned or listed:

- Expressions PHP does not dereference: `static()` and `static[]`, numbers (`1->p`, `1[0]`), unparenthesized closures and `match`, `new A` without parentheses (`new A->p`), heredocs and backticks.
- `[&PHP_VERSION->p]` and `[&true->p]` on 8.6: Zend substitutes the constant at compile time and rejects the reference; the parser accepts it for named constants.
- The 8.5 deprecation of `$http_response_header` (done, ADR-016 amendment) where Zend knows more or less than the parser: a name split across literals in a source that never names the variable whole; a by-reference constructor argument, which Zend 8.6 sends as a write and the parser, as Zend 8.5, reads; functions imported with `use function`; extensions Zend did not load.
- Magic-method signatures (`__debugInfo(): mixed`, static magic methods), set-hook parameter defaults, and `null` as the default of a promoted property of a non-nullable type.
- Writes through the results of the functions PHP compiles to opcodes (`strlen($s)[0] = 1`).
- Found by the review ([php86-review.md](php86-review.md)), both fixed: the signatures of internal methods, for overrides of internal classes such as `php_user_filter::seek()` (8.6) and their tentative return types (ADR-018: the classes of the always-built extensions; a class of an optional extension is not checked), and the spans of nodes built on parenthesized expressions (S1, ADR-001 amendment).

## Re-verification on 2026-12-12

The review above is from 2026-12-04, before the printer and the class checks changed. Main at `9dc5e14` and #252 were re-checked against the verdicts Zend 8.4.28, 8.5.13 and 8.6.0 gave in the v4.15.0 conformance run (artifacts of CI; replaying `e3fa6e1` reproduced CI's own parser verdicts on all 42,941 sources):

- With the semantic passes under Zend 8.6.0, the parser and Zend agree on 42,850 sources; it rejects 6 Zend compiles: the five sources whose classes `php -l` does not link (an enum, a class using a trait), where the parser reports the fatal error the php-src test expects, with its message, and `stack_limit_013` (by design). Of the 1,476 sources php-src 8.6.0 adds, the parser differs from Zend on these five and on `builtin_in_write_context_error1` and `_error2`, the write through a built-in's result listed among the gaps below. Deprecations: none differs.
- nikic/php-parser's AST: 834,112 calls, 1,487,911 spans, no difference.
- Zend's message: 33 of the 34 php-src 8.6.0 sources about partial application, first-class callables and `#[\Override]` on constants that Zend rejects, against 13 before #252. Left: `constexpr_008`, a syntax error, whose message is the parser's (SPEC-001, 9601).

- The printer round trip, run by `conformance.yml` under Zend 8.6 since #252 (run [48924534068](https://github.com/KaririCode-PHP/parser/actions/runs/48924534068), `fb518d4`): Zend 8.6 compiles all 42,029 prints, none fails to parse again, nikic gives four prints another AST (trailing empty destructuring entries) and 25 lose a deprecation bound to spelling (non-canonical casts, `case …;`), the figures of §3 of the review after D1–D3.

Differences of order that remain, both sources rejected:

- A partial parent hook call with its arguments out of place (`parent::$x::set(..., ...)`): Zend reports the closure, the parser the arguments, which it checks as it parses.
- Unpacking in a partial application inside a constant expression (`g(...$a, ?)`): Zend's message for constant expressions is "Argument unpacking in constant expressions is not supported", the parser's the partial application's.

## Order

- [x] Verify pinned PHP 8.6 Zend oracle results and classify divergences.
- [x] Implement PFA syntax, distinct representation and printer; test old targets.
- [x] Implement versioned readonly, enum and attribute rules and constant-object write contexts.
- [x] Parameter doc comments and compile-time deprecations.
- [x] Builtin metadata for PHP 8.6 functions, classes and runtime deprecations (ADR-004 §4.5).
- [x] Verify the full corpus and an independent review before declaring support: [php86-review.md](php86-review.md). Under Zend 8.6.0 the parser rejects one valid php-src source (`stack_limit_013`, by design) and none of the 15,808 package sources; of the 184 sources Zend 8.5 and 8.6 judge differently it agrees with both on 179, four more with the php-src tests.
- [x] Make Php86 the default target: `ParseConfig` and `SemanticContext` default to it, and `PhpGrammar::phpVersionRange()` is `8.4-8.6`.
