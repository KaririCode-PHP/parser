# ADR-003: PHP 8.4 Property Hooks AST Representation

## Status

Accepted

Amended by ADR-012 (4.1.0): `ParseConfig::$phpVersion`, which nothing read, is removed; the grammar accepts PHP 8.4 syntax unconditionally.

## Date

2026-03-07

**Spec:** V4.0  
**Supersedes:** —  
**Related:** SPEC-002 (hooks grammar), ADR-001 (Pratt — throw-as-expression)

## Context

PHP 8.4 introduced two language features that interact with property
declarations in non-trivial ways:

1. **Property Hooks RFC** (wiki.php.net/rfc/property-hooks) — `get`, `&get`,
   and `set` hook bodies, in short (`=>`) or block (`{}`) form, attached
   directly to a property declaration.
2. **Asymmetric Visibility RFC v2** (wiki.php.net/rfc/asymmetric-visibility-v2)
   — `private(set)`, `protected(set)`, `public(set)` modifiers that apply
   independently to the read and write visibility of a property.

These features interact with each other and with existing PHP concepts:

| Interaction | Rule |
|-------------|------|
| `readonly` + any hook | Fatal: `readonly` properties cannot have hooks (E_COMPILE_ERROR) |
| `&get` + `set` on backed property | Fatal: by-reference get requires sole backing-field access |
| `set` hook `$value` type | Must be contravariant with the property's declared type |
| `__PROPERTY__` magic constant | Valid only inside a hook body; runtime error elsewhere |
| Constructor promotion + hooks | Valid in PHP 8.4; promoted property's hooks live on `ParamNode` |
| Abstract hooks | Allowed in abstract classes and interfaces; `get;` / `set;` with no body |

The existing PHP 8.3 parser model (`PropertyNode` with a flat `type`, `name`,
`default`) is insufficient. The parser must represent all of the above in the
AST without losing information needed by the type checker and LSP consumers.

## Decision

### 3.1 AST nodes

```
PropertyNode
├── $visibility: Visibility
├── $writeVisibility: ?Visibility        ← null for symmetric visibility
├── $isReadonly: bool
├── $isStatic: bool
├── $type: ?TypeNode
├── $name: string
├── $default: ?ExprNode
└── $hooks: list<PropertyHookNode>      ← empty for traditional properties

PropertyHookNode
├── $hookKind: PropertyHookKind         ← Get / GetByRef / Set
├── $isFinal: bool                      ← 'final get { ... }'
├── $isAbstract: bool                   ← 'get;' with no body
├── $isShort: bool                      ← short '=> expr' form vs block '{}'
├── $param: ?ParamNode                  ← optional for 'set(TypeExpr $value)'
└── $body: Node|null                    ← ExprNode (short) | BlockNode (block) | null (abstract)
```

`PropertyHookKind` is a pure PHP 8.1 enum:

```php
enum PropertyHookKind {
    case Get;
    case GetByRef;  // &get — returns reference to backing field
    case Set;
}
```

### 3.2 Lexer context-sensitivity

`private(set)` is a **single compound token** in PHP 8.4 (`T_PRIVATE_SET`).
The lexer must not tokenise it as `private` + `(set)`, because `(set)` is
not a valid standalone token. The same applies to `protected(set)` and
`public(set)`.

Compound tokens are detected by lookahead in `PhpLexer::lex()`:

```php
// After scanning 'private' / 'protected' / 'public' as an identifier:
if (substr($source, $offset, 5) === '(set)') {
    // Emit KwPrivateSet / KwProtectedSet / KwPublicSet; advance by 5
}
```

The `get` and `set` keywords are **context-sensitive**: they are identifiers
in most contexts and property-hook markers only inside a `{}` property
declaration body. `KeywordMap` returns `TokenKind::KwGet` / `TokenKind::KwSet`
for these strings; the declaration parser uses them as hook markers only when
the parse state is `DeclarationParser::$inPropertyBody`.

`__PROPERTY__` is lexed unconditionally as `TokenKind::MagicProperty`.
Its validity is checked by the TypeChecker (not the lexer), which ensures
the `Span` and diagnostic code are correct for IDE hover and quick-fix actions.

### 3.3 Parser responsibilities

`DeclarationParser::parsePropertyDeclaration()` detects the presence of a
`{` after the property's optional `= default` expression and delegates to
`parsePropertyHooks()` if found.

`parsePropertyHooks()` handles:
- Zero or more hooks in any order (`get` before or after `set`)
- `final` modifier on individual hooks
- `&get` (scanned as `Ampersand` + `KwGet` — two tokens; the parser combines them)
- `set(TypeExpr $value)` — optional explicit parameter type annotation
- Short body: `get => expr;` (expression terminated by `;`)
- Block body: `get { ... }` (arbitrary statements; allows `return $this->__PROPERTY__`)
- Abstract body: `get;` — hook without implementation (for abstract classes)

### 3.4 TypeChecker rules

| Rule | Error code | PHP spec reference |
|------|-----------|-------------------|
| `readonly` + any hook | 9811 | Property Hooks RFC §Restrictions |
| `&get` + `set` on backed property | 9810 | Property Hooks RFC §Backed vs Virtual |
| `set` `$value` type not contravariant | 9812 | PHP type variance §Contravariance |
| `__PROPERTY__` outside hook body | 9813 | Property Hooks RFC §Magic Constants |
| Abstract hook in non-abstract class | 9814 | PHP abstract property rules |

### 3.5 Constructor promotion with hooks

PHP 8.4 allows hook syntax on promoted constructor parameters:

```php
public function __construct(
    public string $name {
        set(string $value) { $this->name = trim($value); }
    }
) {}
```

`DeclarationParser::parseParam()` detects `{` after the parameter default and
invokes `parsePropertyHooks()` identically. The resulting `PropertyHookNode`
list is attached to `ParamNode.$hooks`. The TypeChecker validates these
hooks using the same rule set as non-promoted properties.

### 3.6 Virtual vs backed properties

The TypeChecker determines property backing at the node level:

| Hooks present | Backing |
|---------------|---------|
| None | Backed (PHP creates a hidden backing field) |
| Only `get` (no `set`) | Virtual (no backing field; `$this->prop = x` forbidden) |
| `set` present (with or without `get`) | Backed |
| `&get` present | Backed (returns reference to backing field) |

This classification is stored in `PropertyNode.$isVirtual: bool` after the
TypeChecker pass; it is not inferred by the parser, which has no semantic
knowledge.

## Consequences

### Positive

- **Type-safe hook representation** — `PropertyHookKind` enum with three
  cases is closed to extension at the type level; any future PHP hook kind
  requires adding a case (a deliberate, visible change).
- **AST fidelity** — `PropertyNode.$hooks` is empty (not null) for
  traditional properties; consumers can `count($node->hooks) === 0` without
  null-checks.
- **LSP correctness** — diagnostic `Span` precision (per-hook, not per-property)
  allows LSP clients to highlight exactly the offending hook, not the entire
  property declaration.
- **Backward compatibility** — files targeting PHP < 8.4 simply never produce
  `PropertyHookNode`s. (A `ParseConfig::$phpVersion` flag was meant to gate
  hook syntax; nothing read it, and ADR-012 removed it.)

### Negative / Trade-offs

- `PropertyNode` is more complex than the PHP 8.3 equivalent. Consumers
  that do not care about hooks must explicitly check `$node->hooks === []`
  or use the `PropertyNode::isTraditional()` helper.
- The `&get` two-token lexeme (`Ampersand` + `KwGet`) requires the parser
  to lookahead one token in `parsePropertyHooks()`. This is a minor
  complication localised to `DeclarationParser`.

## Alternatives Considered

| Option | Description | Tradeoff |
|--------|-------------|----------|
| Flat properties on `PropertyNode` | `$hookGet`, `$hookGetByRef`, `$hookSet`, `$writeVisibility` | Simple; becomes 6+ nullable fields; property node grows uncontrollably as future hook forms are added |
| Hook as free-form `array` | `PropertyNode.$hooks: array<string, Node>` keyed by `'get'`/`'set'` | Flexible; loses type safety; consumers must string-match to detect presence of hook kinds |
| **`PropertyHookNode` list (chosen)** | `PropertyNode.$hooks: list<PropertyHookNode>`; `PropertyHookNode.$hookKind: PropertyHookKind` enum | Type-safe; extensible (add a new `PropertyHookKind` case for hypothetical future hooks); consistent with how PHP allows multiple hooks on one property |
| Separate class per hook kind | `GetHookNode`, `SetHookNode`, `GetByRefHookNode` extends `PropertyHookNode` | Maximum type-safety at the cost of three classes for what is really one concept with a discriminated field |

## References

- PHP 8.4 Property Hooks RFC — wiki.php.net/rfc/property-hooks
- PHP 8.4 Asymmetric Visibility RFC v2 — wiki.php.net/rfc/asymmetric-visibility-v2
- PHP 8.4 Release Announcement — php.net/releases/8.4/en.php
- PHP Language Specification §6.3.3 — `__PROPERTY__`
- `src/Core/AST/Decl/PropertyNode.php`
- `src/Core/AST/Decl/PropertyHookNode.php`
- `src/Enum/PropertyHookKind.php`
- `src/Enum/TokenKind.php` — `MagicProperty`, `KwPrivateSet`, `KwProtectedSet`, `KwPublicSet`
- `src/Core/Parser/DeclarationParser.php` — `parsePropertyDeclaration()`, `parsePropertyHooks()`
- `src/TypeChecker/TypeChecker.php` — `checkPropertyHooks()`
- SPEC-002 — PHP 8.4 Property Hooks Grammar (full BNF and token table)
