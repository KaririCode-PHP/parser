# SPEC-001: Error Code Ranges

**Version:** 4.1 (block 9500–9999)  
**Status:** Active  
**ARFA revision:** 1.3  
**Date:** 2026-03-07; revised 2026-11-28

---

## 1. Purpose

Every diagnostic emitted by `KaririCode\Parser` carries a numeric error code.
This SPEC defines:

- The allocation of the 9500–9999 block to this component
- The sub-range assignments per pipeline pass
- All currently assigned codes with their semantics
- Governance rules for adding new codes
- Enforcement mechanisms

The numeric code is the stable, language-neutral identifier for a diagnostic.
The human-readable message is localised; the code is not. IDE integrations,
CI annotations, and `@suppress` directives reference codes, not messages.

---

## 2. Range allocation in the KaririCode ecosystem

Each KaririCode component owns a non-overlapping block of codes. The
registry of record is CODE-BLOCKS.md of kariricode/exception; this package
declares its block in `composer.json` under `extra.kariricode.error-code-range`
(`PS 9500–9999`), and `tests/Conformance/CodeBlockRegistryTest.php` checks
the two against each other.

`KaririCode\Parser` holds 9500–9999 (500 codes), under the prefix PS. The
4.1.0 review numbered the passes from 9000; before the first release the
block moved by +500, out of the codes other components hold in 9000–9499
(ADR-011).

---

## 3. Sub-range assignments by pass

| Sub-range | Pass | Rationale |
|-----------|------|-----------|
| 9500–9599 | Lexer | Lexical errors: invalid characters, unterminated literals |
| 9600–9699 | Parser / Syntax | Syntax errors including CPCT+ repair hints |
| 9700–9799 | Binder / Name resolution | Undefined symbols, duplicate declarations, scope violations |
| 9800–9899 | TypeChecker | Type mismatch, readonly/hook violations, variance errors |
| 9900–9989 | Grammar / Plugin | Grammar registration, for the parser and its `GrammarRegistry` consumers |
| 9990–9999 | Pipeline | Exceptions for a parser set up wrongly |

Diagnostics carry the codes of `DiagnosticCode`; the two exceptions carry
cases of `Exception\PsCode` and start their messages with `[PS_<code>]`.
A grammar registered twice is the one failure with both: the exception and
the diagnostic code are 9900.

---

## 4. Assigned codes

### 4.1 Lexer (9500–9599)

| Code | Severity | Trigger | Message template |
|------|----------|---------|-----------------|
| 9501 | Error | Unterminated string literal (closing `"` or `'` not found before EOF) | `Unterminated string literal starting at line {line}` |
| 9502 | Error | Unterminated heredoc/nowdoc (closing label not found) | `Unterminated heredoc '{label}' starting at line {line}` |
| 9503 | Error | Invalid character in source (not valid UTF-8, not a valid PHP token) | `Invalid character U+{hex} at {line}:{col}` |
| 9504 | Error | Unterminated block comment (`/*` without `*/`) | `Unterminated block comment starting at {line}:{col}` |
| 9505 | Warning | Invalid escape sequence in string (e.g., `\q`) | `Invalid escape sequence '{seq}' in string at {line}:{col}` |
| 9506 | Info | Non-breaking space (U+00A0) used as whitespace | `Non-breaking space at {line}:{col} may cause unexpected behaviour` |
| 9507 | Error | A `\u{…}` escape that names no code point, in a double-quoted, backtick or heredoc literal | `Invalid UTF-8 codepoint escape sequence` / `…: Codepoint too large` (Zend's messages) |
| 9508 | Error | A flexible heredoc or nowdoc whose indentation its closing label does not allow | `Invalid body indentation level (expecting an indentation level of at least {n})` / `Invalid indentation - tabs and spaces cannot be mixed` (Zend's messages) |
| 9509 | Error | A legacy octal integer with a digit 8 or 9 (`08`, `0_9`) | `Invalid numeric literal` (Zend's message) |
| 9550 | Error | Heredoc identifier contains invalid characters | `Invalid heredoc identifier '{label}' at {line}:{col}` |

### 4.2 Parser / Syntax (9600–9699)

| Code | Severity | Trigger | Message template |
|------|----------|---------|-----------------|
| 9600 | Hint | Single-token repair applied by ErrorRecovery (ADR-002) | `Repair: delete '{lexeme}'` / `Repair: insert {Kind} before '{lexeme}'` |
| 9601 | Error | Unexpected token (no repair found). Also two compile errors the expression parser reports where Zend raises them, outside an operand Zend does not compile: a number, true, false, null or `__LINE__` in parentheses, or an array of constants, as a class (`zend_compile_class_ref()`), and an array of constants that unpacks a scalar (`zend_try_ct_eval_array()`). The lexer reports the removed `(real)` cast as Zend's scanner does, and the parser a namespace declaration inside a braced one (`zend_compile_namespace()`): without braces it mixes the two syntaxes | `Unexpected '{lexeme}' ({kind}), expected {expected} at {line}:{col}`, `Illegal class name`, `Only arrays and Traversables can be unpacked, int given`, `The (real) cast has been removed, use (float) instead`, `Namespace declarations cannot be nested`, `Cannot mix bracketed namespace declarations with unbracketed namespace declarations` |
| 9602 | Error | Unrecoverable syntax error (parser reached EOF unexpectedly) | `Unexpected end of file; expected {expected}` |
| 9603 | Info | Cascade-suppressed secondary error (demoted from Error) | `(cascade) {original_message}` |
| 9610 | Error | Missing semicolon at statement boundary | `Missing ';' after statement at {line}:{col}` |
| 9611 | Error | Unexpected closing delimiter | `Unexpected '{delimiter}' at {line}:{col}` |
| 9620 | Error | A ternary whose condition is an unparenthesized ternary, but `a ?: b ?: c` (PHP 8 compile error, `zend_compile_conditional()`) | Zend's message for each shape, e.g. ``Unparenthesized `a ? b : c ? d : e` is not supported. Use either `(a ? b : c) ? d : e` or `a ? b : (c ? d : e)` `` |
| 9621 | — | *Reserved, never emitted.* Chained `instanceof` is valid PHP (verified with `php -l` 8.4.12) | — |
| 9622 | Error | Chained non-associative operator (`1 < 2 > 1`, `$a == $b == $c`) | `Operator '{op}' is non-associative and cannot be chained` |
| 9623 | Error | Empty array element outside a destructuring target (`['a', , 'b']`) | `Cannot use empty array elements in arrays` |
| 9624 | Error | Assignment to a non-assignable expression (constant, literal, parenthesised variable, `array()`), and the writes and reads Zend's compiler refuses (WriteContext, ADR-016): among them an append to `$GLOBALS`, the value of a destructuring list with a `&` element when it is no variable or call, or is a nullsafe chain (`zend_compile_assign()`), `array()` as an element of a destructuring (`zend_verify_list_assign_target()`), an append read in an argument that is a nullsafe chain, and, with PhpTypeChecker, in an argument a function bound before the call takes by value (`zend_compile_args()`) | `Cannot assign to this expression`, `Cannot append to $GLOBALS`, `Cannot assign reference to non referenceable value`, `Cannot take reference of a nullsafe chain`, `Cannot use [] for reading`, `Cannot assign to array(), use [] instead` |
| 9625 | Error | Statements or expressions nested deeper than `ErrorRecovery::MAX_DEPTH` (1024), or more than `ErrorRecovery::MAX_CHAIN` (8192) operators stacked on one path of an expression; the rest of the source is skipped and the levels above report to the cascade (ADR-012) | `Nesting deeper than 1024 levels; the rest of the source is skipped`, `More than 8192 operators chained in one expression; the rest of the source is skipped` |
| 9626 | Error | Opt-in source, shared lexer-token, observed AST node, AST depth, shared recursion or cooperative time ceiling exceeded, or cancellation requested | `Resource limit exceeded: {resource}` |
| 9630 | Warning | Deprecated syntax (e.g., `{$var}` string interpolation PHP 8.2) | `Deprecated: {description} at {line}:{col}` |
| 9631 | Error | Unsupported target-language feature. The default value of a readonly property, which PHP 8.6 allows, is reported this way below 8.6 only without PhpTypeChecker, which reports Zend's error instead (9828) | Feature requires PHP 8.5 |
| 9632 | Error | Attributes where Zend's compiler refuses them: one group on a `const` statement that declares several constants (PHP 8.5) | `Cannot apply attributes to multiple constants at once` |
| 9633 | Error | A modifier on a property hook other than `final`, or `final` twice: Zend raises it as it parses, at the first such modifier (`zend_modifier_list_to_flags()`), before any error of its compiler | `Cannot use the {modifier} modifier on a property hook`, `Multiple final modifiers are not allowed` |
| 9634 | Error | A modifier list Zend refuses as it parses it, at the first modifier it fails on, before any error of its compiler: a member's (`zend_modifier_list_to_flags()`, `zend_add_member_modifier()`) — a modifier its target refuses, a second visibility or set visibility, a modifier twice, `final` with `abstract` on a method or a property; a class's (`zend_add_class_modifier()`) and an anonymous class's (`zend_add_anonymous_class_modifier()`); a trait alias's other than `static` or `abstract`, as a method's. `var` anywhere but alone before a property is instead the syntax error 9601 at the token Zend stops at | `Cannot use the {modifier} modifier on a {method, property, class constant, parameter, anonymous class}`, `Multiple access type modifiers are not allowed`, `Multiple {modifier} modifiers are not allowed`, `Cannot use the final modifier on an abstract {method, property, class}` |

### 4.3 Binder / Name resolution (9700–9799)

| Code | Severity | Trigger | Message template |
|------|----------|---------|-----------------|
| 9700 | — | *Reserved, not emitted by `NameBinder`*: reporting undefined symbols needs the host's class map (see `NameBinder::isKnownSymbol()`) | — |
| 9701 | Error | Duplicate declaration in same scope. Emitted for a static variable declared twice in the code Zend compiles as one function (`zend_compile_static_var_common()`): a function's body, a closure's with its `use` variables, or the file's code across its namespaces. Also a function the file declares twice at the top level, bound once compiled (`zend_compile_func_decl_ex()`); Zend's message names the file and the line, a parse has no file name so it names the line. And a constant named `true`, `false` or `null` (`zend_compile_const_decl()`) | `Duplicate declaration of static variable $a`, `Cannot redeclare function f() (previously declared on line 1)`, `Cannot redeclare constant 'NULL'` |
| 9702 | Error | `use` import conflicts with existing name in scope: in a namespace section, an import of a name a class, function or constant declared before it takes (`zend_compile_use()`), or an import of its kind took; a class, function or constant declared with the name an import took (`zend_compile_class_decl()`, `zend_begin_func_decl()`, `zend_compile_const_decl()`). A constant's key keeps the case of its namespace, an import's is in lower case, as in Zend | `Cannot use{ function, const} {name} as {alias} because the name is already in use`, `Cannot redeclare class {name} (previously declared as local import)`, `Cannot redeclare function {name}() (previously declared as local import)`, `Cannot declare const {name} because the name is already in use` |
| 9710 | Warning | `use` import never referenced | `Unused import '{fqn}' at {line}:{col}` |
| 9720 | Error | `$this` used outside instance method | `'$this' is not available in this context at {line}:{col}` |
| 9721 | Error | `self`, `parent`, `static` used outside class body | `'{keyword}' is not available outside a class body at {line}:{col}` |

### 4.4 TypeChecker (9800–9899)

| Code | Severity | Trigger | Message template |
|------|----------|---------|-----------------|
| 9800 | Error | Generic type mismatch | `Type mismatch: expected {expected}, got {actual} at {line}:{col}` |
| 9810 | Error | `&get` + `set` on backed property (PHP 8.4), checked where Zend links the class | `Get hook of backed property {class}::{name} with set hook may not return by reference` |
| 9811 | Error | `readonly` + any hook (PHP 8.4) | `Hooked properties cannot be readonly` |
| 9812 | Error | `set` hook parameter typed on one side only, or of a type that does not accept every value of the property's; the classes declared before the class decide a class type, as Zend does when it compiles it (ADR-018) | `Type of parameter ${param} of hook {class}::${name}::set must be compatible with property type` |
| 9813 | Error | `__PROPERTY__` outside hook body | `'__PROPERTY__' is only valid inside a property hook body at {line}:{col}` |
| 9814 | Error | Hook without a body on a property that is not abstract, outside an interface; not on a static property or for a final hook of a private one, which Zend rejects first | `Non-abstract property hook must have a body` |
| 9816 | Error | Invalid final property promotion (PHP 8.5) | Context-specific diagnostic from FinalPromotionRules |
| 9817 | Error | Invalid NoDiscard declaration (PHP 8.5) | NoDiscard requires a return value and supported target |
| 9818 | Warning | Discarded return value | Direct call to a known NoDiscard function |
| 9819 | Error | A class Zend links while it compiles the file breaks an inheritance rule: method, property, constant or hook compatibility, final members, abstract members left, `#[\Override]` without a parent member, the declaration checks of a method or a property (set visibility, hooks) (ADR-018) | Zend's message, e.g. `Declaration of B::f(string $x) must be compatible with A::f(int $x)`, `Cannot override final method A::f()` |
| 9815 | Error | Invalid constant-expression operation (targeted PHP 8.5 closure, callable and cast rules), and a class `\self`, `\parent` or `\static` that Zend's evaluation of the expression (a class constant) or its compilation (`new`, a static method's callable) resolves. Nothing is reported in the side of `?:`, `??`, `&&` or `\|\|` that a constant the parser knows decides: Zend's evaluation drops it (ConstantFolding). A class in parentheses that `zend_eval_const_expr()` folds into no string, such as `(-1)::C`, is `Illegal class name` | Context-specific diagnostic from ConstantExpressionRules |
| 9820 | Warning | Property assigned in constructor but not declared (PHP 8.2 dynamic properties) | `Dynamic property '{name}' is deprecated (PHP 8.2+) at {line}:{col}` |
| 9821 | Error | Enum property, invalid backing type (printed as `zend_type_to_string()` prints it), case value incompatible with backed/unit enum, a case named `class` after those checks, or a `case` outside an enum | Zend-compatible local enum diagnostic, e.g. `Case can only be used in enums`, `Enum backing type must be int or string, string|int given` |
| 9822 | Error | Reserved parameter/catch name (`$this`, auto-global), duplicate parameter, or invalid variadic/promoted parameter | Zend-compatible parameter diagnostic |
| 9823 | Error | Positional argument or unpack following a named argument in a call or attribute, a positional argument following an unpacking (`zend_compile_args()`), and an attribute's named argument given twice (`zend_compile_attributes()`) | Zend-compatible argument-order diagnostic, e.g. `Cannot use positional argument after argument unpacking`, `Duplicate named parameter $a` |
| 9824 | Error | Locally provable invalid declaration type (nullable mixed/null/void/never, redundant/standalone/duplicate/DNF types, qualified or relative (`namespace\int`) built-ins (`static` among them from PHP 8.5), a qualified `\self`, `\parent` or, under 8.4, `\static`, a class name ending in a reserved word (`array` and `callable` among them from PHP 8.5), forbidden context types, out-of-scope relative types, `namespace\self` among them) | Zend-compatible type diagnostic, e.g. `'\static' is an invalid class name` |
| 9825 | Error | A return Zend's compiler refuses (`zend_emit_return_type_check()`): any in a `never` callable, a value in a `void` callable or `set` hook, none in a callable with another return type; a generator's declared type that does not take a Generator (`zend_mark_function_as_generator()`); a `yield` in file code; a `yield from` in a by-reference generator. A callable is a method in a class, and a get hook returns its property's type | Zend-compatible return/yield diagnostic, e.g. `A method with return type must return a value (did you mean "return null;" instead of "return;"?)`, `Generator return type must be a supertype of Generator, int given` |
| 9826 | Error | Misplaced or invalid `declare` or `namespace` declaration: a directive's value that is not a literal, a misplaced `encoding` or `strict_types`, a `strict_types` in block mode or other than 0 or 1, in Zend's order; code after a braced namespace. An `encoding` that is not a literal is reported by the parse, as Zend's parser does (pass Parse). Also a named class-like declared in a function of a class, a function named `assert` or `__autoload`, a trait used in an interface, and a namespace named `namespace` | Zend-compatible script-structure diagnostic, e.g. `declare(ticks) value must be a literal`, `Encoding must be a literal`, `Class declarations may not be nested`, `Cannot use traits inside of interfaces. T is used in I`, `Cannot use 'namespace' as namespace name` |
| 9827 | Error | Invalid `break`/`continue` depth or context, jump into/out of `finally`, invalid `goto`, duplicate `default` clause, or a `try` without `catch` or `finally` | Zend-compatible control-flow diagnostic |
| 9828 | Error | The modifiers Zend's compiler refuses on a declaration, as it compiles it (a property's, a class constant's, a promoted parameter's: `final` with `private`, an interface member's visibility, a readonly property's type, default and `static`), or duplicate class constants/properties, and a class constant named `class` (`zend_declare_typed_class_constant()`); an interface property's modifiers, in Zend's order; `static` or `abstract` in a trait alias. The modifier lists its grammar refuses are 9634 | Zend-compatible member-modifier diagnostic, with the class as Zend prints it, e.g. `Cannot use "static" as method modifier in trait alias` |
| 9829 | Error | Built-in PHP attribute targeting a disallowed declaration kind for the target PHP version | Zend-compatible attribute-target diagnostic |
| 9830 | Error | A parent hook call (`parent::$x::get()`, `zend_compile_parent_property_hook_call()`) without a class scope, as a first-class callable or a partial application (PHP 8.6), outside a hook, or for a different property or hook. A hook list Zend's grammar takes and its compiler rejects (`zend_compile_property_hooks()`): an empty list, a hook name other than `get` or `set` in any case, a parameter list on `get`, a `set` hook without exactly one parameter or with one by reference, variadic or with a default, a hook twice. Without PhpTypeChecker, the parse reports the names and the empty lists itself (pass Parse) | Zend's message, e.g. `Property hook list must not be empty`, `Unknown hook "{name}" for property {class}::${property}, expected "get" or "set"`, `Cannot redeclare property hook "{name}"` |
| 9831 | Error | Runtime references to `self`, `static` or `parent` in a named function without class scope, or `parent` in a method of a class without a parent. File-level references can inherit scope from an include and closures can be rebound. A fully qualified `\self`, `\parent` or `\static` where Zend resolves a class name outside a type (9824) and a constant expression (9815): after `new`, before `::` of a static call, a class constant or a static property (not `::class`), after `instanceof` (not of a constant), in a catch, after `extends` or `implements`, in a trait's use and its adaptations, as an attribute's name. A relative `namespace\self`, `namespace\parent` or `namespace\static` before `::` of a class constant and as an attribute's name, after `extends` and `implements`, in a trait's use and its adaptations, and in a catch. A reserved word as the name a class import binds (`zend_compile_use()`). `static`, `self` or `parent` as a caught class, after `extends` or `implements`, or in a trait's use and its adaptations, which Zend's grammar takes (`zend_compile_try()`, `zend_resolve_const_class_name_reference()`). A reserved class name Zend lexes as a name (`bool`, `int`, `self`, `null` and the like) as the name of a class-like declaration (`zend_assert_valid_class_name()`). In code Zend compiles, outside a constant expression, a method name Zend folds into no string (`zend_compile_method_call()`, `zend_compile_static_call()`), and a class in parentheses Zend folds from a constant or an operation (FoldedScalar): `::class` of it (`zend_compile_class_name()`), any other member when it is no string. Not reported in the side of `?:` or `??` a constant decides, which Zend may not compile | `'\static' is an invalid class name`, `Cannot use X as self because 'self' is a special class name`, `Method name must be a string`, `Cannot use "::class" on int`, `'namespace\self' is an invalid class name`, `Cannot use "self" as class name, as it is reserved`, `Bad class name in the catch statement`, with the name as written |

### 4.5 Grammar / Plugin (9900–9989)

| Code | Severity | Trigger | Message template |
|------|----------|---------|-----------------|
| 9900 | Error | Grammar registration failed (duplicate grammar ID); thrown as `ConfigurationException` (`PsCode::GrammarDuplicateId`) | `[PS_9900] Grammar "{id}" is already registered in GrammarRegistry` |
| 9901 | Info | Unreachable statement detected by Optimizer pass | `Unreachable statement at {line}:{col}` |
| 9902 | Warning | Grammar conflict: two registered grammars claim the same token kind | `Grammar conflict for token '{kind}' between '{grammarA}' and '{grammarB}'` |

### 4.6 Pipeline (9990–9999)

| Code | Severity | Trigger | Message template |
|------|----------|---------|-----------------|
| 9990 | Exception | `ExpressionParser` used for a closure, an attribute or an anonymous class without its `StatementContext`; thrown as `ConfigurationException` (`PsCode::MissingStatementContext`) | `[PS_9990] ExpressionParser requires a StatementContext for closures, attributes and anonymous classes` |
| 9991 | Exception | Strict printing cannot safely represent a node; thrown as `ConfigurationException` (`PsCode::UnprintableNode`) | `[PS_9991] PrettyPrinter cannot safely print node ...` |

### 4.7 Defined, not emitted

This release defines codes that no pass emits yet: 9505, 9506, 9550, 9602,
9621, 9700, 9710, 9720, 9721, 9800, 9820, 9901 and 9902. (9630
is emitted since ADR-016: the compile-time deprecations; since ADR-018 the
type checker also reports with it the overrides of internal methods whose
return types are tentative.)
They keep their meaning for the passes that will report them. The 4.1.0
exceptions that no code threw (`LexerException`, `SyntaxException`,
`SemanticException`, `TypeException`, `ParserException::unsupportedPhpVersion()`)
are gone; their numbers were diagnostic codes and stay with the diagnostics.

---

## 5. Severity levels

| Level | Code | Meaning | IDE rendering |
|-------|------|---------|--------------|
| `Error` | E | Prevents valid PHP execution | Red underline |
| `Warning` | W | Valid PHP but likely incorrect | Yellow underline |
| `Info` | I | Informational (style, deprecation hints) | Blue underline |
| `Hint` | H | CPCT+ repair applied silently; actionable suggestion | Faded annotation |

`Hint` does not appear in `DiagnosticBag::errors()` and does not trigger
early-exit logic. It is surfaced only in LSP code-action responses.

---

## 6. Code uniqueness — invariants and enforcement

### Invariant 1 (Cross-component uniqueness)
No code in range 9500–9999 appears in any other KaririCode component.
Enforced by the registry of record, CODE-BLOCKS.md of kariricode/exception,
which `tests/Conformance/CodeBlockRegistryTest.php` reads.

### Invariant 2 (Intra-component uniqueness)
No two diagnostics within `KaririCode\Parser` share the same code.
Enforced by:

```php
// illustrative: an excerpt of tests/Conformance/ArfaConformanceTest.php
public function diagnosticCodesAreUniqueAndInsideTheReservedBlock(): void
{
    $codes = DiagnosticCode::all();

    self::assertNotEmpty($codes);
    self::assertSame($codes, array_values(array_unique($codes)));
    // ... and every code inside 9500–9999
}
```

### Invariant 3 (Range containment)
All codes emitted at runtime fall within 9500–9999.
Enforced by `DiagnosticBag::add()`:

```php
// illustrative: an excerpt of DiagnosticBag::add()
assert($diagnostic->code >= 9500 && $diagnostic->code <= 9999,
    "Diagnostic code {$diagnostic->code} is outside the Parser range 9500–9999");
```

The `assert()` is compiled away in production (OPcache with `zend.assertions=-1`);
active in tests and development builds.

---

## 7. Governance

### Adding a new code

1. Choose the sub-range appropriate to the pass that emits the diagnostic.
2. Select the next unassigned code in that sub-range.
3. Add the entry to §4 of this SPEC with code, severity, trigger, and
   message template.
4. Add the code as a constant to `src/Core/Diagnostic/DiagnosticCode.php`.
5. Run `ArfaConformanceTest::diagnosticCodesAreUniqueAndInsideTheReservedBlock()` to confirm
   no collision.
6. Reference the new SPEC version in the `CHANGELOG.md` entry.

### Retiring a code

Codes are **never deleted** — they may be marked `@deprecated` in
`DiagnosticCode.php` with the version in which they were last emitted.
Retired codes retain their entries in this SPEC marked `[retired]`.
This preserves the meaning of codes in archived CI logs and user `.suppress`
files.

---

## 8. References

- `src/Core/Diagnostic/DiagnosticCode.php` — compile-time constants for all codes
- `src/Core/Diagnostic/DiagnosticBag.php` — runtime enforcement (ADR-007)
- `tests/Conformance/ArfaConformanceTest.php` — `diagnosticCodesAreUniqueAndInsideTheReservedBlock()`;
  `tests/Conformance/CodeBlockRegistryTest.php` — the documented layout and the registry row
- `composer.json` — `extra.kariricode.error-code-range: "PS 9500–9999"`
- SPEC-003 §P5 — Continuous Observability (pass-attributed diagnostics)
- ADR-002 — CPCT+ error recovery (codes 9600–9603)
- ADR-003 — PHP 8.4 property hooks (codes 9810–9814, 9633 and 9830; SPEC-002)
- ADR-007 — DiagnosticBag O(1) bucket architecture
