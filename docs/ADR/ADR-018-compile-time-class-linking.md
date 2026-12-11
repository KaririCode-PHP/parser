# ADR-018: Compile-Time Class Linking

## Status

Accepted — PR #166.

## Date

2026-12-04

## Context

Zend links some classes while it compiles a file, before it runs it, and
what that linking rejects `php -l` rejects: "Declaration of B::f(string
$x) must be compatible with A::f(int $x)", "Cannot override final method
A::f()", "Class B contains 1 abstract method …", `#[\Override]` on a
method that overrides nothing. It also deprecates, while it compiles, an
override of a method of PHP itself whose return type is tentative ("Return
type of MyDateTimeZone::listIdentifiers(…): string should either be
compatible with DateTimeZone::listIdentifiers(…): array, or the
#[\ReturnTypeWillChange] attribute should be used …").

The parser made none of these checks. On the conformance corpus (42,941
sources), the checks of this family were the largest group of the about
610 invalid sources each target accepted, and the overrides of internal
methods with tentative return types were the last deprecations it missed
(2, 14 and 16 per target before #165, 2, 2 and 3 after), the open item
"internal method signatures" of P0-PHP85.

Linking at compile time is narrower than linking. Zend links a class
while it compiles only when nothing it needs is missing; otherwise it
emits the declaration and links at run time, and a file whose classes all
link at run time lints clean whatever they declare. A parser that checks
every class the way a static analyser does would reject sources Zend
compiles. The checks also depend on the target: PHP 8.5 lets Closure
satisfy `callable` and a final class's `self` a `static` return; PHP 8.5
rejects a class extending an enum itself (8.4 leaves it to the enum's
interfaces), counts "remaining method" in the singular, renames a
property-type message and moves `abstract` checks to the method; PHP 8.6
prints a by-reference return as `&A::f()`, not `& A::f()`; and the
internal classes differ by version (`php_user_filter::seek()` from 8.6,
the default of `DateTimeZone::getTransitions()` from 8.5, ext/uri from
8.5).

### Prior Art

- php-src `Zend/zend_compile.c`: `zend_compile_class_decl()` (when a
  class is linked at compile time), `zend_begin_method_decl()`,
  `add_stringable_interface()`, `zend_compile_params()` (implicitly
  nullable types, the default values); `Zend/zend_inheritance.c`:
  `zend_try_early_bind()`, `zend_can_early_bind()`,
  `zend_do_inheritance_ex()`, `do_inherit_property()`,
  `inherit_property_hook()`, `do_inherit_constant_check()`,
  `do_inheritance_check_on_method()`, `zend_do_perform_implementation_check()`,
  `zend_perform_covariant_type_check()`, `zend_get_function_declaration()`,
  `zend_verify_abstract_class()`, `zend_inheritance_check_override()`;
  `build/gen_stub.php` (the arginfo default strings).
- nikic/php-parser links nothing: it is a parser.
- PHPStan and Psalm check method compatibility from reflection and stubs
  for every class, whenever PHP would link it; they report what `php -l`
  accepts, which is right for an analyser and wrong for a compiler front
  end.

## Decision

1. `CompileTimeLinker`, run by `PhpTypeChecker` when its walk meets a
   class-like (it collects them; the linker adds no walk), follows
   `zend_compile_class_decl()` in compile order: the top-level statements
   in order, each after the class-likes nested in it (function and
   method bodies, blocks, anonymous classes). A class is read into a
   `ClassShape` (`UserClasses`): resolved names, flags, a `Stringable`
   interface when it declares `__toString()`, and the checks Zend makes
   on each method as it adds it (`MethodDeclarations`) and on each
   property, declared or promoted (`PropertyDeclarations`: a set
   visibility needs a type and may not be wider than the visibility,
   `private(set)` makes the property final, the modifiers of hooks, hooks
   in a readonly class and, for a class without a parent,
   `zend_verify_hooked_property()`). Then, as Zend
   does: a class that implements no interface, uses no trait and has no
   set hook whose type Zend cannot check yet is linked — at the top level
   with a parent the class table holds (early binding), or anywhere
   without a parent; otherwise nothing is checked.
2. Early binding first runs Zend's silent checks
   (`zend_can_early_bind()`): methods, then typed properties, then
   typed constants. A check that needs a class Zend does not know yet
   (Unresolved) keeps the class for run time, so the class is neither
   checked nor registered, nor are the classes that extend it. Otherwise
   the class is registered and `Inheritance` runs
   `zend_do_inheritance_ex()` in its order: the parent's kind; each
   property (final, static, readonly, set and get visibility, final
   hooks and hook signatures, type, with the variance of virtual
   properties; an overriding property is backed over a backed one and
   takes the parent's hooks it lacks); `zend_verify_hooked_property()` on
   the class's hooked properties; each constant (final, visibility,
   type); each method
   (final, static, abstract, visibility, signature — the checks run only
   when the silent pass found something); the abstract methods and hooks
   left; `#[\Override]`. The first error ends the class, as it ends Zend.
3. `Variance` ports Zend's type checks: covariance with intersections,
   DNF types, `object`, `static`, `never` and `mixed`; class subtyping
   through the class table; contravariant parameters, by-reference
   invariance, variadics, required counts and by-reference returns.
4. The messages are Zend's, printed as Zend prints them: types in Zend's
   order (`TypeShape`), declarations with defaults (`Declaration`); a
   user default is printed from the expression Zend folds while it
   compiles (`DefaultValue`: literals, magic constants, `X::class`,
   arithmetic, concatenation, bitwise, boolean and comparison operators,
   ternaries, `??`, arrays and spreads of folded values; an array takes
   part in `&&`, `||` and `xor` only), a lone
   constant by its resolved name, anything else as `<expression>`.
   Errors are `INCOMPATIBLE_INHERITANCE` (9819); the tentative-return
   deprecation is `DEPRECATED_SYNTAX` (9630), the code of every
   compile-time deprecation (ADR-016), and `#[\ReturnTypeWillChange]`
   (by its resolved name) silences it.
5. The internal classes (`InternalClassData`, `InternalClasses`) are
   those of the extensions every PHP build has — Core, date, hash, json,
   pcre, random, Reflection, SPL, standard and, from 8.5, uri — as the
   stubs of php-src 8.4.28, 8.5.13 and 8.6.0 declare them, with the
   default strings of their arginfo headers, generated by
   `tools/quality/internal-classes.php` (196 class-likes, one JSON string
   per class and set of identical versions, decoded when first needed and
   kept by the type checker for the next trees, as ARFA forbids mutable
   static state). `tools/quality/internal-classes-check.php`
   compares the data with the reflection of each Zend build — flags,
   parents, interfaces, every own method with its parameters, defaults,
   return type and tentativeness, properties, constants and the order of
   the whole function table: 154, 165 and 196 class-likes, no
   difference. A class of any other extension (PDO, DOM, intl,
   session …) is unknown, as it is to a build without that extension: a
   class that extends one is linked at run time and not checked.
6. After an error of the lexer or the parser nothing is linked: Zend
   compiles nothing that does not parse, and a recovered tree is not the
   source. A class with an error already reported inside it (by another
   rule, or by the linking of a class nested in it) is not linked either:
   Zend stops at that error while it compiles the class. Both only drop
   diagnostics that would follow an error Zend reports first.
7. A class's member tables are read only when a check needs them
   (`ClassShape::complete()`): most classes are never linked while their
   file compiles, and a class without a parent needs only what reading it
   already notes (its first `#[\Override]` members, whether a member is
   abstract).

## Consequences

### Positive

- Zend 8.4, 8.5 and 8.6 report what each target reports — the first
  error, no other, and every deprecation — on the 405 sources of
  `tests/Fixtures/inheritance-cases.php` (1,215 verdicts), and print
  what the parser prints for the 219 defaults of `DefaultValueTest`.
  Mutation testing of the new code drove a third of those sources: it
  found `private(set)` properties not final, hooks of `&get` taken for
  set hooks, inherited hooks missing and the property declaration
  checks, now fixed.
- On the conformance corpus, with the semantic passes: the invalid
  php-src sources the parser accepts go from 623, 606 and 609 to 405, 395
  and 396 (Php84, Php85, Php86; agreement 98.50, 98.54 and 98.52 %); the
  compile-time deprecations it missed,
  2, 2 and 4, all overrides of internal methods, to none (74, 247 and 355
  of Zend's); no source Zend compiles is newly rejected and no deprecation
  Zend does not raise is added. The parser alone is unchanged (652, 648
  and 640).

### Negative

- Cost: on the three benchmark corpora, the semantic pipeline
  (NameBinder and PhpTypeChecker) executes 2.6 % more instructions per
  steady-state pass (Cachegrind, 2,001 against 1,951 million); parsing
  alone is unchanged. Those corpora are library code, where Zend
  early-binds no class (their classes implement interfaces or extend
  classes of other files). Where it does, the cost grows with the
  methods compared: a file of 60 classes that extend one another, seven
  typed methods each, costs the semantic passes 65 % more (292 against
  176 million instructions), the whole parse a quarter more. The tables
  of a tree's classes are released once it is linked: members refer back
  to their class, and the cycles would otherwise wait for PHP's cycle
  collector, which ran twice per parse of that file.
- Where Zend stops at an earlier compile-time check the parser does not
  make yet, the source is rejected with the linking error instead: 6
  php-src sources per target, five with repeated or conflicting method
  modifiers (`abstract final`, `abstract abstract`) and one magic method
  signature.
- An error about a property or a constant, its `#[\Override]` or its
  hooks spans the member at fault; Zend reports it on the line of the
  class, where it links it. Errors about methods and classes start on
  Zend's line.
- A comparison of arrays in a default prints as `<expression>`, which
  Zend folds: the parser keeps only the size of a folded array.
- Classes of optional extensions are not checked (an override of
  `SessionHandler::read()` deprecates in Zend, not here). `__DIR__` and
  `__FILE__` defaults print as `<expression>` (the parser does not know
  the path). The variance of a set hook's type
  against an abstract parent property, interface constants and the
  remaining compile-time checks of class members (magic methods,
  modifiers, attribute targets but `#[\Override]` on a property in PHP
  8.4) are left for later.

## Alternatives Considered

| Alternative | Reason not selected |
|---|---|
| Check every class, as PHPStan and Psalm do | `php -l` accepts a file whose classes Zend links at run time; the parser would reject sources Zend compiles |
| The classes of every bundled extension, as `BuiltinReferenceParameters` lists the functions of every one | A missing by-reference parameter only misses a deprecation; a class the build may lack would be linked here and not by Zend, and its checks would reject sources Zend compiles |
| Reflection of the running PHP | The target is often not the PHP that runs the analysis |
| Default values from the stubs | `gen_stub.php` prints them with nikic/php-parser's printer; the arginfo strings are what Zend prints |
| Build every class's member tables | A third of the linker's cost went to tables no check read |

## References

- php-src 8.4.28, 8.5.13 and 8.6.0, the files listed under Prior Art.
- ADR-004 (builtin registry), ADR-016 (compile-time deprecations, 9630).
- `tests/Fixtures/inheritance-cases.php`, `tests/Integration/InheritanceTest.php`,
  `tests/Unit/DefaultValueTest.php`, `tests/Unit/InternalClassesTest.php`,
  `tests/Unit/TypeShapeTest.php`; `tools/quality/inheritance-oracle.php`,
  `tools/quality/internal-classes.php`, `tools/quality/internal-classes-check.php`.

## Amendment — magic method signatures (2026-12-04)

Zend checks the signature of a magic method once it has compiled the
method (`zend_check_magic_method_implementation()`), for every class,
interface and trait, linked or not: the number of parameters
(`__get()` takes exactly one), none by reference, static or not
(`__callStatic()` and `__set_state()` must be static), the type a leading
parameter may declare (one that accepts `string` or `array`), the return
type (`void`, `bool`, `string`, `?array`, `array` or `object`; `never`
always fits; `static` and classes only `object`), no return type on a
constructor or destructor, and from PHP 8.5 no `#[\NoDiscard]` on a
method that returns nothing. On the conformance corpus they were the
largest family of compile-time checks left.

`MagicMethods` makes them as `UserClasses` reads each method, after the
method's declaration checks and its promoted properties, in Zend's
order; errors are `INCOMPATIBLE_INHERITANCE` (9819). The warning for a
magic method that is not public is not reported: `php -l` does not
reject it. `#[\NoDiscard]` on a constructor, destructor or `__clone()`
stays `NoDiscardRules`'s (9817, with its own message), which reports it
first. Zend 8.6 prints an anonymous class in these messages with its
generated name (file and position after a NUL byte); the parser prints
`class@anonymous`, as Zend 8.4 and 8.5 do.

The fixture grows to 469 sources (1,407 verdicts), each version against
the Zend of its minor. On the conformance corpus with the semantic passes,
54 more php-src sources per target are rejected, all with Zend's message,
and none Zend compiles: the invalid sources accepted go from 405, 395 and
396 to 351, 341 and 342. The `__set_state()` source the linking rejected
with its own message (Negative, above) now has Zend's: five such sources
are left per target, all with repeated or conflicting method modifiers.

## Amendment — `#[\Override]` on property hooks (2026-12-11)

Zend checks a property hook's `#[\Override]` as a method's
(`zend_inheritance_check_override()`), in its loop over the properties:
the property's own `#[\Override]` (PHP 8.5) first, then the get hook,
then the set hook, whatever order they are declared in; the methods come
before every property. A hook overrides when the parent's property, not
private, has the hook's operation (`inherit_property_hook()`,
`property_has_operation()`): a hook of its kind, or, on a backed
property, get, and set unless the property is readonly. A hook over a
backed property without hooks overrides; a set hook over a virtual
property with only a get hook does not. The message names the hook as a
method: "C::$p::get() has #[\Override] attribute, but no matching parent
method exists".

`UserClasses` notes, as it reads a class, the first property whose own
or hook's `#[\Override]` Zend reaches (`ClassShape::$overrides[2]`), and
gives each hook its `OVERRIDE` flag. A class without a parent reports it
from that note; a class with one checks the properties it declares, in
order, against the parent's (`Inheritance::propertyOverride()`). On PHP
8.4 a class with `#[\Override]` on a property does not link (its
attribute is the error), so the property's own check needs no version
test. An attribute on its own line starts the hook's span, so the error
is reported there; Zend reports the line of `get` or `set`.

The fixture grows by 22 sources (66 verdicts), each version against the
Zend of its minor. Of php-src 8.4.28's four tests of the attribute on
hooks, `override_attribute_fail` was accepted and is now rejected with
Zend's message; the other three compile, as in Zend.

## Amendment — Zend's hook messages and anonymous class names (2026-12-11)

`zend_verify_hooked_property()` also rejects a get by reference beside a
set on a backed property ("Get hook of backed property C::x with set hook
may not return by reference"), after the default value of a virtual
property and before an abstract property without an abstract hook. The
type checker reported it while it compiled every class, so it rejected a
class Zend does not link then (`class C extends P {…}` with `P` declared
elsewhere) and missed a `&get` a class inherits beside its own `set`, and
one beside a `set` on a property that redeclares a backed property, which
Zend keeps backed (php-src's `get_by_ref_backed`).
`PropertyDeclarations::hooked()` now checks it, on the flags a property
has once linked (`MemberShape::GET_BY_REFERENCE`, taken with the parent's
hook), and reports it with its own code, 9810 (SPEC-001); the other errors
of the linking stay 9819. The type checker keeps the checks
`zend_compile_property_hooks()` makes, with Zend's messages: hooks on a
readonly property, a hook without a body, the type of a set parameter
("Type of parameter $v of hook C::$x::set must be compatible with property
type").

`zend_compile_property_hooks()` checks, hook by hook, a hook of a static
property ("Cannot declare hooks for static property") and then a final hook
of a private property ("Property hook cannot be both final and private")
before it asks for a body. The type checker no longer reports a missing
body on such a hook, so the declaration's error
(`PropertyDeclarations::hookError()`) comes first, as in Zend: php-src's
`invalid_static_prop`, `invalid_final_private` and
`private_prop_final_hook` now get Zend's first error. One order stays
apart: the linker leaves a class that holds an error the type checker
reports (`CompileTimeLinker::failed()`), so an error in a member declared
after the property, such as `break` outside a loop, comes first where Zend
reports the hook's. Both reject the source.

Zend names an anonymous class after its parent, else its first interface,
else `class` (`zend_generate_anon_class_name()`): `ArrayObject@anonymous`.
The linker and the type checker name it so in their messages; Zend 8.6
also prints the file and position it adds after a NUL byte.

The fixture grows by 37 sources (111 verdicts), each version against the
Zend of its minor; the anonymous names are checked against Zend 8.4.28 in
`PropertyHookRulesTest`.

## Amendment — the hook checks in Zend's order (2026-12-11)

`zend_compile_prop_decl()` checks a property, then
`zend_compile_property_hooks()` checks each hook before and after it
compiles its body, and Zend stops at its first error. The parser now makes
these checks where Zend does, in the walk (`PropertyDeclarationRules`,
called by the type checker for each property and promoted parameter): the
declaration (asymmetric visibility, moved from the linker), a readonly
property, an empty list; then, hook by hook, a static property, a final
hook of a private property, the rules of an abstract hook, a missing
body, a name other than `get` or `set` (in any case; Zend's messages
write it as the source does), a parameter list on `get`, a `set` hook
without exactly one parameter, a parameter by reference, variadic or with
a default, a type on one side only; then the body; then a hook twice and
the variance of the set parameter over built-in types; then, for a class
without a parent, `zend_verify_hooked_property()`. The messages are
Zend's: the new ones have code 9830, the others keep theirs (SPEC-001).

A set parameter typed by classes waits for the classes, as
`zend_verify_property_hook_variance()` does: the linker decides it with
the classes declared before the class, internal ones included
(`UserClasses`, `Variance::covariant()`). An error is reported where Zend
reaches the set hook; a class it cannot decide is left to run time, as
Zend counts it in `num_hooked_prop_variance_checks` and does not bind the
class early. Before, a class type was never an error.

The order of the linker's errors closes the one the previous amendment
left apart. `CompileTimeLinker::failed()` dropped the linker's error of
any class that held an error of the type checker, so a `break` outside a
loop in a member declared after the property came first where Zend
reports the hook's. The linker now inserts its error at the offset where
Zend reaches it (`DiagnosticBag::insert()`, internal): after the errors
the walk reported before that offset, before those it reported after it,
and not at all when the class holds an error before it, where Zend would
have stopped. A magic method's signature is reached at the end of the
method, after its body; a method's declaration checks at its start.

Two rules move to the grammar side. A modifier on a hook other than
`final`, or `final` twice, is an error Zend raises as it parses
(`zend_modifier_list_to_flags()`): the parser reports it with code 9633,
at the first such modifier, before any error of the compiler; it was a
syntax error with another message. Zend's grammar takes any identifier
as a hook name, any parameter list, an empty list, and a hook list on one
property of a declaration only (`hooked_property`): the parser now does
the same, keeps the name as written and the length of a list of other
than one parameter on the hook (attributes `name` and
`parameterCount`), and an empty list on the property (`emptyHookList`).
A hook list on a parameter promotes it, empty or not, with or without a
modifier (`zend_compile_params()`: `is_promoted = property_flags ||
hooks_ast`): `ParamNode::isPromoted()` says so, and the checks of a
promoted property apply ("Cannot declare promoted property outside a
constructor").

The parser without its semantic passes rejected an unknown hook name and
an empty list as syntax errors; it still rejects them, with Zend's
message and code 9830 in pass Parse. They are noted with the deprecations
of the parse (`Deprecations::noteHookError()`), ride on the tree with
them, and are reported when no `PhpTypeChecker` follows, which reports
them in Zend's order instead. The parse pays nothing for them otherwise:
the tree builds a property or a parameter without hooks first and again
with its hook list only when one follows, and the notes use the
attribute the parse already checks.

The fixture grows by 91 sources (273 verdicts), each version against the
Zend of its minor; `PropertyHookOrderTest` records the first error of 27
sources Zend could report more than one error for, checked against the
installed Zend; the anonymous names of the new messages are checked
against Zend 8.4.28 in `PropertyHookRulesTest`. Of php-src 8.4.28's tests
of property hooks, five the parser accepted are rejected with Zend's
message (`bug004`, `duplicate_hook`, `no_get_parameters`, `set_by_ref`,
`set_variadic`), five it rejected with another message get Zend's
(`invalid_empty_hooks`, `invalid_hook_visibility`, `invalid_static`,
`unknown_hook`, `unknown_hook_private`), and `readonly` reports Zend's
first error alone. Without the semantic passes, an anonymous class is
named `class@anonymous` in these messages: the expression parser does not
resolve its parent's name.

