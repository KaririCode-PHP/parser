# SPEC-002: PHP 8.4 Property Hooks Grammar

**Version:** 4.0  
**Status:** Active  
**ARFA revision:** 1.3  
**Date:** 2026-03-07

**Normative sources:**
- php.net/manual/en/language.oop5.property-hooks.php
- wiki.php.net/rfc/property-hooks
- wiki.php.net/rfc/asymmetric-visibility-v2
- php.net/releases/8.4/en.php

---

## 1. Overview

PHP 8.4 introduces two complementary features for object property access control:

1. **Property hooks** — custom `get` and `set` implementations that intercept
   reads and writes to a property, with optional `&get` (by-reference return)
   and typed `set` parameter.
2. **Asymmetric visibility** — independent public/protected/private modifiers
   for read (`get`) vs write (`set`) access, expressed as `public
   private(set)` etc.

Both features are parsed and represented in the AST as described in ADR-003.
This SPEC defines the formal grammar, token table, and all type-checking rules
in full.

---

## 2. Grammar (EBNF)

The following grammar is in EBNF notation. Terminal tokens are `'quoted'` or
in `SCREAMING_SNAKE` (for token names from §3). Productions labelled with
`[PHP8.4]` are new in PHP 8.4.

```ebnf
PropertyDeclaration [PHP8.4] ::=
    VisibilityModifiers? 'static'? 'readonly'?
    TypeExpression? '$' IDENTIFIER ('=' DefaultValue)?
    (';' | PropertyHookBlock)

VisibilityModifiers ::=
    PublicModifier AsymmetricWriteModifier?
  | 'protected' AsymmetricWriteModifier?
  | 'private'

PublicModifier ::= 'public'

AsymmetricWriteModifier [PHP8.4] ::=
    T_PRIVATE_SET      (* 'private(set)' — single compound token *)
  | T_PROTECTED_SET    (* 'protected(set)' *)
  | T_PUBLIC_SET       (* 'public(set)' — explicit; rarely used *)

PropertyHookBlock [PHP8.4] ::=
    '{' PropertyHook* '}'  (* one property of a declaration only (hooked_property);
                              an empty list parses: the compiler rejects it, 9830 *)

PropertyHook [PHP8.4] ::=
    Attributes? MemberModifier* '&'? IDENTIFIER ParameterList? HookBody
    (* any member modifier parses; Zend takes only 'final', once, and
       rejects the rest as it parses: 9633 (§4.7). Any identifier names a
       hook; the compiler takes 'get' and 'set', in any case: 9830 (§4.6).
       '&' before 'get' makes a GetByRef hook. *)

ParameterList ::=
    '(' (Parameter (',' Parameter)* ','?)? ')'
    (* any list parses; the compiler takes none on 'get' and exactly one,
       neither by reference, variadic nor with a default, on 'set': 9830 *)

HookBody [PHP8.4] ::=
    '=>' Expression ';'    (* short form *)
  | Block                  (* block form; may contain 'return', 'yield', etc. *)
  | ';'                    (* abstract form — no body; valid in abstract class / interface *)

PromotedParamWithHooks [PHP8.4] ::=
    VisibilityModifiers? 'readonly'?
    TypeExpression? '$' IDENTIFIER ('=' DefaultValue)?
    PropertyHookBlock?   (* a hook list, even empty, promotes the parameter (§6) *)
```

### 2.1 Parsing notes

**`private(set)` as a compound token:** PHP 8.4 introduced `T_PRIVATE_SET`,
`T_PROTECTED_SET`, and `T_PUBLIC_SET` as new lexer tokens. In the PHP
tokeniser, `private(set)` is not tokenised as three tokens (`T_PRIVATE`, `(`,
`set`, `)`); it is a single dedicated token. `KaririCode\PhpLexer` replicates
this behaviour with a compound lookahead scan immediately after consuming
`private`, `protected`, or `public`:

```
if source[offset..offset+5] == '(set)' then
    emit T_PRIVATE_SET (or T_PROTECTED_SET / T_PUBLIC_SET)
    advance offset by 5
else
    emit T_PRIVATE (etc.) normally
```

**Hook names are identifiers:** `get` and `set` are not keywords; the
lexer gives them, like any name, `TokenKind::Identifier` (Zend: `T_STRING`),
and `PhpParser::parsePropertyHook()` reads the name of a hook as one. A
name that is `set` in any case makes a `Set` hook; any other a `Get` hook,
or `GetByRef` after `&`. A name not written `get` or `set` exactly is kept
as the hook's attribute `name`, which the messages print as written
(`Cannot redeclare property hook "GET"`); a parameter list of other than
one parameter keeps its length as `parameterCount`, the hook its first
parameter; an empty list sets `emptyHookList` on the property or the
parameter. `PrettyPrinter` prints them as written.

**`&get` (GetByRef):** Lexed as two separate tokens — `T_AMPERSAND` followed
by the name. The parser combines them into `PropertyHookKind::GetByRef`.

**A hook list is off the common path:** the parser builds a property or a
parameter without hooks, and builds it again with its hooks only when a
hook list follows (`hookedProperties()`, `hookedParameter()`), so a
declaration without hooks costs nothing more.

---

## 3. Token table

| Lexeme | `TokenKind` | PHP token | Context |
|--------|-------------|----------|---------|
| `private(set)` | `KwPrivateSet` | `T_PRIVATE_SET` | Any property declaration |
| `protected(set)` | `KwProtectedSet` | `T_PROTECTED_SET` | Any property declaration |
| `public(set)` | `KwPublicSet` | `T_PUBLIC_SET` | Any property declaration |
| `__PROPERTY__` | `MagicProperty` | `T_PROPERTY_C` | Valid only inside hook body |
| `get`, `set`, any hook name | `Identifier` | `T_STRING` | Inside `PropertyHookBlock`; `KwGet` and `KwSet` only name what a syntax error expects |
| `&` (before `get`) | `Ampersand` | `T_AMPERSAND` | Combined by parser into `GetByRef` |
| `final` (before hook) | `KwFinal` | `T_FINAL` | The one modifier Zend takes on a hook |

---

## 4. Type rules

The rules of §4.1 to §4.6 are checked in the TypeChecker pass, in the order
of §4.8; those of §4.7 in the Parse pass. Error codes from SPEC-001 §4.2 and
§4.4.

### 4.1 `readonly` + hooks (error 9811)

```
RULE: readonly(P) ∧ hooks(P) ≠ ∅ → ERROR 9811
```

A `readonly` property cannot have *any* hook. This is a PHP compile-time
error. Rationale from the RFC: `readonly` guarantees that the backing field
is written exactly once (in the constructor or a promoted parameter). A `set`
hook would allow repeated writes; a `get` hook would create an observable
discrepancy between the stored value and the returned value, contradicting the
`readonly` contract.

```php
// illustrative: a property declaration, out of its class
// ❌ fatal error 9811
public readonly string $name {
    get => strtoupper($this->name);
}

// ✅ valid — no hooks on readonly
public readonly string $name;
```

### 4.2 `&get` + `set` on backed property (error 9810)

```
RULE: GetByRef(P) ∧ Set(P) ∧ backed(P) → ERROR 9810
```

Zend checks it as it links the class (`zend_verify_hooked_property()`),
on the property with the hooks it inherits: a class it does not link while
it compiles the file (its parent declared elsewhere) is not rejected then,
and a `&get` inherited beside an own `set` is. A property that redeclares a
backed property stays backed, whatever its hooks read or write.

`&get` on a backed property returns a **reference** to the backing field.
If a `set` hook is also present, writes go through the hook (not directly
to the backing field), creating an aliasing inconsistency: the reference
returned by `&get` would bypass the `set` hook.

```php
// illustrative: a property declaration, out of its class
// ❌ error 9810
public string $name {
    &get => $this->name;   // returns reference to backing field
    set(string $v) { $this->name = strtolower($v); }  // writes through hook
}

// ✅ valid — &get only (virtual property, no set hook)
public string $name {
    &get => $this->name;
}
```

### 4.3 `set` hook `$value` type contravariance (error 9812)

```
RULE: set_param_type(P) ≠ null → set_param_type(P) ≤ declared_type(P)
```

The `$value` parameter type in a `set` hook must be **contravariant** with
the property's declared type: accepting a wider type is permitted; accepting
a narrower type is not. This mirrors method parameter variance rules.

```php
// illustrative: a property declaration, out of its class
// ✅ valid — 'set' accepts 'string|Stringable'; property is 'string'
public string $name {
    set(string|Stringable $value) {
        $this->name = (string) $value;
    }
}

// ❌ error 9812 — 'UppercaseString' is narrower than 'string'
public string $name {
    set(UppercaseString $value) { $this->name = $value->value; }
}
```

A parameter typed on one side only is an error too (Zend:
`zend_verify_property_hook_variance()`). Built-in types are decided where
Zend checks the hook; class types by the linker (ADR-018), with the classes
declared before the class: `public A $p { set(B $v) {} }` is an error when
`A` and `B` are known and unrelated, and waits for run time, as in Zend,
when one is not declared yet.

### 4.4 `__PROPERTY__` outside hook body (error 9813)

```
RULE: MagicProperty(node) ∧ ¬inHookBody(node) → ERROR 9813
```

`__PROPERTY__` resolves to the name of the property whose hook is executing.
It has no defined value outside a hook body — PHP emits a runtime error
(E_ERROR). The TypeChecker detects this statically by checking the
`$inPropertyHookBody` flag maintained by the traversal context.

```php
// illustrative: a property declaration, out of its class
// ✅ valid
public string $name {
    get => 'Property: ' . __PROPERTY__;  // resolves to 'name'
}

// ❌ error 9813
class Foo {
    public function bar(): void {
        echo __PROPERTY__;  // not in a hook body
    }
}
```

### 4.5 Hook without a body (error 9814)

```
RULE: ¬body(hook) ∧ ¬abstract(P) ∧ ¬interface(P) → ERROR 9814
```

A hook without a body (`get;`) is abstract only on an abstract property or
in an interface; anywhere else Zend asks for a body ("Non-abstract property
hook must have a body"). The property's abstract modifier decides, not the
class's. Zend checks, hook by hook, a static property ("Cannot declare
hooks for static property") and a final hook of a private property
("Property hook cannot be both final and private") first; the type checker
reports them in that order (§4.8), and the missing body is not reported
for such a hook.

```php
// illustrative: the second class does not compile, on purpose
// ✅ valid in abstract class
abstract class Base {
    abstract public string $name { get; set; }
}

// ❌ error 9814
class Concrete {
    public string $name { get; }  // no body, and the property is not abstract
}
```

### 4.6 Hook lists the compiler rejects (error 9830)

Zend's grammar takes them; `zend_compile_property_hooks()` rejects them,
with these messages:

| Source | Message |
|--------|---------|
| `public $p {}` | `Property hook list must not be empty` |
| `public $p { foo => 1; }` | `Unknown hook "foo" for property C::$p, expected "get" or "set"` |
| `public $p { get() => 1; }` | `get hook of property C::$p must not have a parameter list` |
| `public $p { Set($a, $b) {} }` | `Set hook of property C::$p must accept exactly one parameters` |
| `public $p { set(&$v) {} }` | `Parameter $v of set hook C::$p must not be pass-by-reference` (also `must not be variadic`, `must not have a default value`) |
| `public $p { get => 1; GET => 2; }` | `Cannot redeclare property hook "GET"` |

Without the semantic passes the parser reports the unknown names and the
empty lists itself, in pass Parse, with these messages (ADR-018).

### 4.7 Modifiers on a hook (error 9633)

```
RULE: modifier(hook) ∉ {final} ∨ count(final) > 1 → ERROR 9633
```

Any member modifier parses before a hook; Zend takes only `final`, once
(`zend_modifier_list_to_flags()`), and raises the error as it parses, at
the first modifier at fault: `Cannot use the public modifier on a property
hook`, `Multiple final modifiers are not allowed`. A parse error comes
before every error of the compiler, wherever it is in the source.

### 4.8 Order of the checks

Zend stops at its first error; the parser reports the same one first. For
each property, as `zend_compile_prop_decl()` and
`zend_compile_property_hooks()` make them: the declaration (asymmetric
visibility), a readonly property (9811), an empty list (9830); then, for
each hook, a static property, a final hook of a private property, an
abstract hook's rules (9819), a missing body (9814), the name, the
parameter list and the types on one side (9830, 9812), the body, a hook
twice (9830) and the variance over built-in types (9812); then, for a
class without a parent, the hooked property as a whole (9819, 9810). The
checks of a property stop at its first error. The linker's errors go
where Zend reaches them, after the walk's earlier errors (ADR-018).

---

## 5. Virtual vs backed property matrix

The TypeChecker determines property backing based on the hook configuration
and stores the result in `PropertyNode.$isVirtual: bool`.

| Configuration | Backed? | Notes |
|---------------|---------|-------|
| No hooks | Backed | Hidden backing field always exists |
| `get` only (no `set`) | **Virtual** | No backing field; `$this->prop = x` in body is a fatal error |
| `set` only (no `get`) | Backed | `get` is implicit; returns backing field directly |
| `get` + `set` | Backed | Both hooks present; writes go through `set` |
| `&get` only | Backed | Returns reference to backing field |
| `&get` + `set` | Error (9810) | Aliasing inconsistency — see §4.2 |
| Abstract `get;` / `set;` | Backed (deferred) | Backing determined by concrete implementation |

---

## 6. Constructor promotion with hooks

PHP 8.4 permits property hooks on promoted constructor parameters:

```php
class User {
    public function __construct(
        public string $name {
            set(string $value) {
                $this->name = trim($value);
            }
        },
        public private(set) int $age {
            set(int $value) {
                if ($value < 0) throw new ValueError('Age must be non-negative');
                $this->age = $value;
            }
        }
    ) {}
}
```

Rules:

1. A parameter is promoted by a visibility, `readonly`, `final` or a hook
   list, even an empty one and without a modifier (`zend_compile_params()`):
   `function __construct($p { get => 1; })` declares a public property, and
   a hook list on a parameter of another function is an error ("Cannot
   declare promoted property outside a constructor").
2. Hooks are parsed identically to non-promoted property hooks.
3. `readonly` + hooks on promoted params is forbidden (error 9811) — same
   rule as non-promoted.
4. `$this->name = x` inside a `set` hook on a promoted param correctly
   writes to the promoted property, not to a local variable.

`ParamNode.$hooks: list<PropertyHookNode>` carries the hook list for promoted
parameters. `ParamNode.$hooks` is empty for parameters without a hook list
and for an empty list, which the attribute `emptyHookList` marks.

---

## 7. Interface property declarations (PHP 8.4)

PHP 8.4 extends interface semantics to allow property *shape declarations*
with abstract hooks:

```php
interface HasName {
    public string $name { get; set; }  // requires implementing class to expose read+write
    public string $id   { get; }       // requires at minimum a readable property
}
```

Rules:

1. Interface property declarations must be abstract (no hook body).
2. Implementing classes must provide at minimum the hooks declared in the
   interface. Extra hooks are permitted.
3. A concrete `get` hook satisfies an abstract `get;` declaration.
4. A backed property (no hooks) satisfies any combination of abstract `get;`
   and `set;` declarations — the backing field provides both implicitly.

---

## 8. Test coverage matrix

Every scenario is checked against Zend: `PropertyHookRulesTest` and
`SetHookContravarianceTest` against `php -l` of PHP 8.4, and the fixture
`tests/Fixture/inheritance-cases.php` (`InheritanceTest`) against Zend
8.4, 8.5 and 8.6, each column by the Zend of its minor.

| Scenario | Test |
|----------|------|
| `get` and `set`, short and block bodies, typed `$value`, `&get`, `final get`, abstract hooks, promotion, interface properties | `ConstructsOracleTest` (`tests/Fixture/constructs.php`), `DeclarationAstIntegrityTest` (`tests/Fixture/php84-features.php`), `PropertyHookRulesTest` |
| Hook without a body → 9814 | `PropertyHookRulesTest`, `InheritanceTest` |
| `readonly` + hook → 9811 | `PropertyHookRulesTest`, `InheritanceTest` |
| `&get` + `set` → 9810 | `PropertyHookRulesTest`, `InheritanceTest` |
| `set` parameter types → 9812, built-in and class types | `SetHookContravarianceTest`, `InheritanceTest` |
| `__PROPERTY__` inside and outside a hook → 9813 | `PropertyHookRulesTest` |
| `private(set)` and `protected(set)` tokens | `LexerTest::testPrivateSetToken`, `LexerNameFastPathTest` |
| Modifiers on a hook → 9633 | `InheritanceTest`, `PropertyHookRulesTest` |
| Names, empty lists, parameter lists, a hook twice → 9830 | `InheritanceTest`, `PropertyHookRulesTest` (also without the semantic passes) |
| Hook lists on a parameter without a modifier | `InheritanceTest` |
| A hook list on a second property of a declaration | `StatementGrammarContractTest`, `PropertyHookRulesTest` |
| The first error of a source with several (§4.8) | `PropertyHookOrderTest` |
| Anonymous class names in the messages | `PropertyHookRulesTest` |
| Printing names, empty lists and parameter lists as written | `MutationPrinterLayoutTest::testHookHeadsPrintAsWritten` |

----------|-----------|--------|
| `get` short body | `PropertyHookParserTest::testGetShortBody` | ✅ |
| `get` block body | `PropertyHookParserTest::testGetBlockBody` | ✅ |
| `set` short body | `PropertyHookParserTest::testSetShortBody` | ✅ |
| `set` block body with typed `$value` | `PropertyHookParserTest::testSetBlockTyped` | ✅ |
| `&get` | `PropertyHookParserTest::testGetByRef` | ✅ |
| `final get` | `PropertyHookParserTest::testFinalGet` | ✅ |
| Abstract `get;` in abstract class | `PropertyHookParserTest::testAbstractGet` | ✅ |
| Abstract `get;` in concrete class → 9814 | `TypeCheckerTest::testAbstractHookInConcrete` | ✅ |
| `readonly` + `get` → 9811 | `TypeCheckerTest::testReadonlyWithHook` | ✅ |
| `&get` + `set` → 9810 | `TypeCheckerTest::testGetByRefWithSet` | ✅ |
| Contravariant `set` param → 9812 | `TypeCheckerTest::testSetParamContravariance` | ✅ |
| `__PROPERTY__` in hook body | `TypeCheckerTest::testMagicPropertyInHook` | ✅ |
| `__PROPERTY__` outside hook → 9813 | `TypeCheckerTest::testMagicPropertyOutsideHook` | ✅ |
| `private(set)` compound token | `LexerTest::testPrivateSetToken` | ✅ |
| `protected(set)` compound token | `LexerTest::testProtectedSetToken` | ✅ |
| Constructor promotion with hooks | `PropertyHookParserTest::testPromotedWithHooks` | ✅ |
| Interface abstract property declaration | `PropertyHookParserTest::testInterfaceProperty` | ✅ |
| Virtual vs backed detection | `TypeCheckerTest::testVirtualBackedClassification` | ✅ |

---

## 9. References

- PHP 8.4 Property Hooks RFC — wiki.php.net/rfc/property-hooks
- PHP 8.4 Asymmetric Visibility RFC v2 — wiki.php.net/rfc/asymmetric-visibility-v2
- PHP 8.4 abstract property requirements — wiki.php.net/rfc/property-hooks#abstract_properties
- PHP Language Specification §9.3 — Type Variance
- php.net/releases/8.4/en.php — official release notes
- `src/Core/Lexer/PhpLexer.php` — `KwPrivateSet`, `KwProtectedSet`, `KwPublicSet` scan
- `src/Core/Parser/PhpParser.php` — `parseProperties()`, `parsePropertyHooks()`, `parsePropertyHook()`, `parseHookModifiers()`
- `src/Core/AST/Decl/PropertyNode.php`, `PropertyHookNode.php`, `ParamNode.php`
- `src/Enum/PropertyHookKind.php`, `TokenKind.php`
- `src/Core/Semantic/PropertyDeclarationRules.php` — the checks of §4.1 to §4.6, in the order of §4.8
- `src/Core/Semantic/Inheritance/UserClasses.php`, `PropertyDeclarations.php` — the class types of §4.3, the hooked property
- php-src `Zend/zend_compile.c` — `zend_compile_prop_decl()`, `zend_compile_property_hooks()`, `zend_modifier_list_to_flags()`; `Zend/zend_inheritance.c` — `zend_verify_property_hook_variance()`
- ADR-003 — AST representation decisions; ADR-018 — compile-time linking and the order of the checks
- SPEC-001 §4.2 and §4.4 — error codes 9633 and 9810–9830
