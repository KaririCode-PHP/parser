# Changelog

All notable changes to `kariricode/parser`. Format: Breaking / Added / Fixed / Changed.
Versions follow Semantic Versioning; from 4.1.0 on, each release has a matching
`vX.Y.Z` tag on the commit that closes it. 4.0.0 and 4.0.1 predate this
repository; `v1.0.0` marks the early parser line that 4.1.0 replaced.

## [Unreleased]

## [5.2.1] — 2027-01-02

### Fixed

- The parse of a string that opens many `{$` or `${` without closing them takes time that grows with its length, no
  longer with the square of their number: 2 KB took 21 seconds and now take less than one. After 50 of them in one
  string, the braces in the rest of it are text in the tree, and nothing is reported for them. A plain `$a` is still
  read. A parse with `ResourceLimits` is as before.

## [5.2.0] — 2027-01-02

### Fixed

- `$a instanceof $b ** 2` is `($a instanceof $b) ** 2`, as in PHP. The parser gave `$b ** 2` to `instanceof`, and
  `PrettyPrinter` wrote code that means something else. The right side is now read as a class, by the rule of `new`.
- Syntax errors that the parser took for valid code are reported, with 9601 (9624 where the code writes to an
  `instanceof`). `php -l` refuses each of them. No file of the packages that the conformance suite reads has one, but a
  tool that uses the parser as a syntax check may report files it let pass:
  - names: a reserved word, `namespace\A` or `enum` with an alias in `use`, a reserved word in `goto`, and an enum case
    whose name is no word, such as `case 4;`;
  - `static` without `::`, `readonly` as a constant or a class, and `enum` as a name before another word;
  - a `$` without a name in a parameter, a property, a `catch` or the `use` of a closure;
  - a call, a class constant or a value on the right side of `instanceof`, without parentheses;
  - `#[]`, and attributes before a class that has a name, as in `new #[A] C()`;
  - a comma at the end of a part of `for`, of `global` and of `static`, and `global`, `isset()`, `unset()`, `declare()`
    and the `use ()` of a closure with nothing in them;
  - `use A, B\{C};`, where the group is not alone;
  - `else if`, or braces after `else` and `elseif`, in an `if` with the alternative syntax.

### Changed

- Require `kariricode/contract` ^3.0; resolve it together with Exception 3.1 or later. Contract 2.x is no longer accepted.
- The package declares KaririCode Specification 4.12.0 (`extra.kariricode.spec`), and its quality record is
  [QD-V4120-COMPLIANCE](https://github.com/KaririCode-PHP/parser/blob/v5.2.0/docs/quality/QD-V4120-COMPLIANCE.md).

## [5.1.0] — 2026-12-28

### Fixed

- Composer requires `ext-ctype`: `StringInterpolation` and `IntegerLiteralValue` call its functions, so an installation without
  it failed at run time.
- `LexicalContextIndex` and `NominalTypeIndex` put the declarations after `namespace App;` in that namespace, up to the next one, as they already did for `namespace App { … }`. Before, these declarations were indexed as global, and a file with the same class name in two such namespaces got no index. Both types are experimental: code that looked up `order` for `namespace App; class Order {}` now finds it as `app\order`. The diagnostics of `PhpTypeChecker` do not change.
- `NominalTypeIndex::fromBlock()` (experimental) accepts a `declare` without a body. Before, `declare(strict_types=1);` made it return null.
- The branch alias of `dev-main` is `5.x-dev`. It was `4.x-dev`, so `dev-main` did not satisfy `^5.0`.

### Changed

- **`kariricode/exception` ^3.0 is required.** 2.x is no longer accepted, because its support ends.
  Exception 3.0 changes no class, family, code or message of the exceptions of this package. Only code that
  uses `InvalidCodeBlockException`, `InvalidErrorCodeTableException` or `InvalidFailureException` of
  `kariricode/exception` may have to change: 3.0 replaces the last two by six classes, and every one is
  built by a named constructor. See its
  [upgrade guide](https://github.com/KaririCode-PHP/exception/blob/main/UPGRADE.md#upgrading-from-2x-to-30).
- A new test, in the group `fail-closed`, checks that an entry of a shared cache that is not a tree is refused.
- The package declares KaririCode Specification 4.11.0 (`extra.kariricode.spec`), and its quality
  record is [QD-V4110-COMPLIANCE](docs/quality/QD-V4110-COMPLIANCE.md). CI runs the gates with
  KaririCode DevKit 1.15.0, pinned by version and SHA-256.

### Documentation

- The reference says what `Binder::bind()` resolves (the global scope only), which `name()` and `variable()` methods include the `$`, that the names of `UseGroupNode::uses()` already include the prefix, and that `AbstractType::exactObject()` lowercases the class name.
- The README opens with what the library is for, its use cases and its feature families (Specification 4.11.0 §17.2, E-101).
- The README limits name two slow cases: a string that opens many `{$` parsed without `ResourceLimits`, and the printing of very deep trees. They also name a valid form that the parser refuses: a `declare` whose body is one statement without braces.

## [5.0.2] — 2026-12-28

### Changed

- Adopt the admitted KaririCode DevKit 1.14.0 and its first-party cognitive complexity checks (Specification 4.10.1, E-099), replacing the abandoned external rule. All eight CI PHAR pins and the tool lock move together; the analysis scope, documented legacy exceptions, mutation configuration and performance limits stay unchanged.

### Fixed

- Preserve bounded lexer and Pratt-parser dispatch while meeting the first-party cognitive-complexity rules and the unchanged ADR-021 performance budget. Classify cast names using ASCII case matching independently of the process locale.
- Group existing resource-limit and cancellation rejection tests as `fail-closed` for Specification §24.2; their assertions and runtime behaviour are unchanged.
- Repair historical paired benchmarks: retain the historical release lock, verify its manifest against a common locked dependency set, and adapt the three ADR-024 benchmark entry points without changing the timed workloads or comparison limits.

## [5.0.1] — 2026-12-20

### Documentation

- Clarify private vulnerability reporting and the support boundaries in `SECURITY.md`. No runtime changes. (#273)

## [5.0.0] — 2026-12-18

The package conforms to KaririCode Specification 4.8.1, checked with
KaririCode Devkit 1.9.0 (ADR-024). The folders of `src/` follow the
project structure of §31, each configuration failure has its own final
class, and a public name that contradicted its declaration is renamed.
The moves and renames change no parse; the diagnostics that differ from
4.15 are the fixes listed under Fixed.

### Changed

- **Breaking:** only the roles of §31 stay at the top of `src/`
  (`Contract`, `ValueObject`, `Core`, `Configuration`, `Exception`,
  `Event`, `Integration`, `Provider`, plus `Enum` and `Attribute`); the
  folders of the domain move under `Core/`. Update the imports:

  | 4.x | 5.0 |
  |---|---|
  | `KaririCode\Parser\AST\` | `KaririCode\Parser\Core\AST\` |
  | `KaririCode\Parser\Diagnostic\` | `KaririCode\Parser\Core\Diagnostic\` |
  | `KaririCode\Parser\Grammar\` | `KaririCode\Parser\Core\Grammar\` |
  | `KaririCode\Parser\Lexer\` | `KaririCode\Parser\Core\Lexer\` |
  | `KaririCode\Parser\Optimization\` | `KaririCode\Parser\Core\Optimization\` |
  | `KaririCode\Parser\Parser\` | `KaririCode\Parser\Core\Parser\` |
  | `KaririCode\Parser\Semantic\` | `KaririCode\Parser\Core\Semantic\` |
  | `KaririCode\Parser\Token\` | `KaririCode\Parser\Core\Token\` |
  | `KaririCode\Parser\Visitor\` | `KaririCode\Parser\Core\Visitor\` |

- `tests/` keeps only the three suites of §31 with the prelude of the
  examples and the fixtures and support they share (`Fixtures` becomes
  `Fixture`).
- The lock moves to kariricode/contract 2.16.0 and kariricode/exception
  2.1.11.
- **Breaking:** each configuration failure has its own final class, built
  only by its named constructor, with its data typed (Specification 4.8.1
  §8.4, E-073): `DuplicateGrammarException::alreadyRegistered()` (9900,
  `$grammarId`), `MissingStatementContextException::inExpressionParser()`
  (9990) and `UnprintableNodeException::ofKind()` (9991, `$kind`).
  `ConfigurationException` is the interface the three implement, so a
  `catch` of it keeps working; its static methods `duplicateGrammar()`,
  `missingStatementContext()` and `unprintableNode()` are gone.
- **Breaking:** `ResourceLimits::$isCancelled`, a closure, is
  `$cancellationProbe`, and so is the constructor's named argument
  (E-089). Five private helpers of the class linker named as questions or
  setters are renamed too.
- Fourteen loops that rebuilt the array they accumulate into with the
  spread operator, or moved it with `array_unshift()`, append in place
  (KC-PERF-004, KC-PERF-007, E-080).
- Every inline override names the analyser's limit it works around beside
  it, and the four that hid nothing are gone (E-077).
- The 1,595 test methods named with the `test` prefix carry `#[Test]` and
  are named by their behaviour (§19.8, E-091).
- CI installs the KaririCode Devkit 1.9.0 PHAR, pinned by its SHA-256;
  `composer.json` declares Specification 4.8.1.
- The full mutation gate allows 4,500 runner-seconds in all instead of
  3,600; the slowest shard keeps 600 seconds. The renamed tests make the
  filter of covering tests Infection runs a mutant with slower (ADR-017).
- The stable API check compares 5.0 with v4.15.0 through the moves of the
  table above, and accepts only the breaks listed here.

### Added

- `tests/Conformance/ProjectStructureTest.php` keeps the folders of
  `src/` and `tests/` to §31 on every run. The §30 check of
  `ArfaConformanceTest` reads the syntax pass under `Core/`, so the
  erratum of ADR-022 keeps its scope: private calls and AST node
  constructors of the lexer, the cursor and the parser pass their
  arguments by position.
- The recorded hashes of `ParserTerminationSentinelTest` follow the new
  class names; the trees under the old names hash as before.
- `tests/Conformance/ExceptionShapeTest.php` keeps the shape of the
  exceptions and the names of §18 (E-073, E-074, E-089), and
  `TestNamesTest.php` the names of the tests (§19.8).
- Release readiness now checks non-dev Composer installation, controller
  attribute discovery, PHPDoc, byte spans, strict printing, editor diagnostics
  and recovery across resource limits. Public API is compared against v4.15.0.
  The minimum Exception version is 2.0.4, which publishes the PS code block.

- `DiagnosticCode::INVALID_HOOK_MODIFIER` (9633) and
  `DiagnosticCode::INVALID_PROPERTY_HOOK` (9830), for the property-hook
  errors listed under Fixed.

- `DiagnosticCode::INVALID_MODIFIER` (9634), for the modifier lists Zend
  refuses as it parses them, listed under Fixed.

- `DiagnosticCode::INVALID_CLASS_NAME` (9831), for the class names Zend
  refuses, listed under Fixed.

- `TraitAliasNode::modifier()`, the `static` or `abstract` of an alias
  such as `T::foo as static bar;`, which Zend refuses (listed under
  Fixed). PrettyPrinter prints it.

- The parser sets the attribute `generator` (true) on a function, method,
  closure, arrow function or property hook whose own body yields.

- Guides in the four kinds of KaririCode Specification 4.5.0 §17.2: a
  tutorial ([build a checker](docs/tutorials/first-checker.md)), five
  how-to guides (editor diagnostics, untrusted code, rewriting code, PHP
  versions, caching and pass timings) and three explanations (how the
  parser works, error recovery, the compatibility promise), indexed in
  [docs/README.md](docs/README.md#guides). Every PHP example in them is a
  complete program that asserts what it shows; all of them, and every
  other example of the README and of `docs/`, pass
  `kcode docs:examples:run` (Devkit 1.6.0), and the fragments
  that cannot run alone are marked `// illustrative`.

### Fixed

- Messages as Zend words them (P0-PHP85), each the same verdict before:
  - a ternary whose condition is an unparenthesized ternary gets the
    message for its shape, with Zend's advice: `a ?: b ? c : d` and
    `a ? b : c ?: d` have their own (9620);
  - `catch (static $e)`, and `self` or `parent` there, which Zend's
    grammar takes: "Bad class name in the catch statement" (9831);
  - a class constant or an enum case named `class`: "A class constant
    must not be called 'class'; it is reserved for class name fetching",
    after the case's value checks. `case class;` in an enum was accepted;
  - `array()` as an element of a destructuring: "Cannot assign to
    array(), use [] instead" (9624);
  - a namespace without braces inside a braced one: "Cannot mix
    bracketed namespace declarations with unbracketed namespace
    declarations";
  - the removed `(real)` cast: "The (real) cast has been removed, use
    (float) instead"; the parse reads on as `(float)`;
  - an enum's backing type is printed as Zend prints types: `?int`,
    `string|int`, `Traversable|array` for `iterable`;
  - a class, interface, trait or enum named with a reserved class name
    Zend lexes as a name (`class bool {}`, `trait self {}`): "Cannot use
    "bool" as a class name as it is reserved" (9831);
  - `static`, `self` or `parent` after `extends` or `implements`, or in
    a trait's use and its adaptations: "Cannot use "static" as class
    name, as it is reserved", with `interface name` or `trait name`
    where Zend says so (9831).
- With PhpTypeChecker, parameter and property defaults and typed class
  constants now report incompatible literal values (9824). The check
  respects integer widening, nullable types and the distinction between
  ordinary parameters and promoted properties. Unresolved constants are
  left for the runtime.

- Semantic checking rejects unpacking in attribute argument lists and
  class constant references through a property fetch. Built-in attribute
  diagnostics now include allowed targets and qualified declaration names.
  Repetition is checked at the first occurrence, after target validation
  and before the class validator. NoDiscard errors identify the hook,
  return type or magic method involved.

- With PhpTypeChecker, the class of a class constant in a constant
  expression is checked as Zend checks it: before the operands below it,
  once its evaluation has folded what it can
  (`zend_compile_const_expr_class_const()`, 9815). A class Zend cannot
  fold gets "Dynamic class names are not allowed in compile-time class
  constant references". That covers an offset of a variable, a call,
  `new`, a closure, a static property, and an operation on any of them.
  - Most had "Constant expression contains invalid operations" or "New
    expressions are not supported in this context".
  - `(new A)::C` and `new A()::C` were accepted, and so were a closure or
    a first-class callable in that place (PHP 8.5, 8.6).
  - `static::{'C'}`, also accepted, gets Zend's "\"static::\" is not
    allowed in compile-time constants".
  - A class that a constant may turn into a string (`(A)::C`,
    `(PHP_INT_SIZE ? 'A' : new B)::C`) is still accepted.
- With PhpTypeChecker, `#[\NoDiscard]` errors name what Zend names:
  - a closure or an arrow function in a class is a method: "A void method
    does not return a value…", as Zend words it in the class it compiles
    in (`CG(active_class_entry)`);
  - a function declared by name inside a method is a function;
  - a magic method of a trait, an interface, an enum or an anonymous
    class names its class ("Method T::__clone cannot be #[\NoDiscard]"),
    which these errors left out.
- With PhpTypeChecker, the `#[\AllowDynamicProperties]` and
  `#[\Deprecated]` errors on an anonymous class name it as Zend does,
  after its parent or first interface (`P@anonymous`). They printed
  `class@anonymous`.
- With PhpTypeChecker, a return is checked as Zend's compiler checks it,
  once it has compiled the value (`zend_emit_return_type_check()`, 9825):
  - `return;` in a callable with a return type other than `void` or
    `never` gets "A function with return type must return a value", with
    Zend's ` (did you mean "return null;" instead of "return;"?)` when the
    type takes null. It was accepted.
  - In a class, a callable is a method ("A void method must not return a
    value"); a get hook returns its property's type and a set hook returns
    void. `return null;`, `return NULL;` or `return \null;` in a void
    callable gets Zend's ` (did you mean "return;" instead of "return
    null;"?)`. The messages said "function" in each case.
  - An arrow function returns its body after its body is compiled; a
    never-returning one returns nothing.
- With PhpTypeChecker, generators are checked as Zend checks them. The
  parser flags a function whose body yields, as Zend's parser does
  (`ZEND_ACC_GENERATOR`). Each of these was accepted:
  - a declared type that takes no Generator gets "Generator return type
    must be a supertype of Generator, int given", between the parameters
    and the body (`zend_mark_function_as_generator()`, 9825);
  - a `yield` in file code gets "The "yield" expression can only be used
    inside a function";
  - a `yield from` in a by-reference generator gets "Cannot use "yield
    from" inside a by-reference generator".
- With PhpTypeChecker, these statements and declarations get Zend's
  compile errors. Each was accepted:
  - a `try` without `catch` or `finally` (9827);
  - a `case` outside an enum (9821);
  - a named class, interface, trait or enum declared in a function of a
    class: "Class declarations may not be nested" (9826);
  - a function named `assert` (9826);
  - a static variable declared twice in the code Zend compiles as one
    function: "Duplicate declaration of static variable $a" (9701). That
    code includes a closure's `use` variables, and the file's code across
    its namespaces;
  - a trait used in an interface: "Cannot use traits inside of
    interfaces. T is used in I" (9826);
  - an interface property's modifiers, in Zend's order: "Property in
    interface cannot be final", "Property in interface cannot be
    explicitly abstract. All interface members are implicitly abstract"
    (9828);
  - `static` or `abstract` in a trait alias: "Cannot use "static" as
    method modifier in trait alias" (9828). Any other modifier there gets
    Zend's parse error, e.g. "Cannot use the readonly modifier on a
    method" (9634).
- With PhpTypeChecker, a name taken in a namespace section gets Zend's
  errors (9702), each accepted before:
  - an import of a name that a class, function or constant declared
    before it in the section takes, a conditional or nested declaration
    included, or that an import of its kind took: "Cannot use A\B as Foo
    because the name is already in use", "Cannot use function foo\bar
    as bar…", "Cannot use const foo\bar as bar…";
  - a class or function declared with the name an import took: "Cannot
    redeclare class Foo (previously declared as local import)",
    "Cannot redeclare function bar() (previously declared as local
    import)";
  - a constant declared with the name an import took: "Cannot declare
    const bar because the name is already in use".
  As in Zend, each namespace section starts with no import and no
  declaration, and a constant declared in a namespace written in other
  than lower case is not found by an import.
- With PhpTypeChecker, these declarations get Zend's compile errors. Each
  was accepted:
  - a function the file declares twice at the top level, in a namespace
    or a block included, once its body is compiled: "Cannot redeclare
    function f() (previously declared on line 1)" (9701). Zend names the
    file as well; a parse has no file name.
  - a constant named `true`, `false` or `null`: "Cannot redeclare
    constant 'NULL'" (9701);
  - a namespace named `namespace` (9826);
  - a function named `__autoload` (9826).
- Writes and reads Zend's compiler refuses (ADR-016, 9624), each
  accepted before:
  - an append to `$GLOBALS`, read or written: "Cannot append to
    $GLOBALS". As the operand of `isset()`, `empty()` or `unset()` it
    keeps "Cannot use [] for reading" or "Cannot use [] for unsetting";
  - the value of a destructuring list with a `&` element, at any depth,
    when it is no variable, call or pipe: "Cannot assign reference to
    non referenceable value" (`list(&$a) = [42];`), or when it is a
    nullsafe chain: "Cannot take reference of a nullsafe chain";
  - an append in an argument that is a nullsafe chain, which Zend reads
    whatever the parameter: "Cannot use [] for reading"
    (`f($a?->b[]);`);
  - with PhpTypeChecker, an append in an argument of a call to a
    function the file bound before the call, when its parameter takes
    the argument by value: "Cannot use [] for reading"
    (`function f($a) {} f($b[]);`). A variadic parameter takes the
    arguments past the others; a name that is no parameter's, or the
    variadic one's, and any call Zend binds at run time, stay accepted.
- Destructurings and array literals report in Zend's order
  (`zend_compile_assign()`, `zend_compile_list_assign()`,
  `zend_try_ct_eval_array()`), where one source holds several errors:
  - the value of a destructuring with a `&` element is checked before
    its list: `list(&$GLOBALS) = [1];` and `[&$a, 1] = 42;` get "Cannot
    assign reference to non referenceable value";
  - nothing inside an element an enclosing destructuring refuses is
    reported: `[[&$y] = y] = y;` gets "Assignments can only happen to
    writable values";
  - an array literal used as a value reads, before its elements, the
    appends its constant evaluation reaches, `$GLOBALS[]` included:
    "Cannot use [] for reading" for `[$GLOBALS[]];`. So does the class
    or name of a class constant fetch (`($GLOBALS[])::C`). The branch a
    constant condition drops there is not compiled, so
    `[true ? 1 : $a[]]` is accepted, as in Zend; it was rejected. PHP
    8.4 does not evaluate through a cast, and gives `[(int) $GLOBALS[]]`
    "Cannot append to $GLOBALS"; the parser follows 8.5 and 8.6;
  - a keyed destructuring is told by its first item present, as
    `list_is_keyed()` does: `[, "a" => $b] = $c;` gets "Cannot use
    empty array entries in keyed array assignment".
- Constants Zend folds as it compiles, each accepted before:
  - an array of constants that unpacks a scalar: "Only arrays and
    Traversables can be unpacked, int given" (9601);
  - with PhpTypeChecker, in code outside a constant expression, a method
    name that folds into no string: "Method name must be a string"
    (9831). `::class` of a class in parentheses that folds from a
    constant or an operation gets "Cannot use "::class" on int" (9831),
    and so does any other member of one that is no string;
  - in a constant expression, such a class gets "Illegal class name"
    (9815).
  The parser folds numbers, a sign, `+`, `-`, `*`, `/` and `%` of
  numbers, and `.` of scalars. It skips what Zend leaves to run time,
  such as a division by zero or `%` of a float no integer holds. It
  does not fold `**`, shifts, bitwise and logical operators,
  comparisons, `!`, `~`, `@`, true, false, null or numeric strings as
  operands of arithmetic, nor constants, so it accepts
  `(1 == 1)::class`. Of a static call, the class is checked before the
  method name, in Zend's order.
- With PhpTypeChecker, arguments as Zend compiles them (9823), each
  accepted before:
  - a positional argument after an unpacking: "Cannot use positional
    argument after argument unpacking";
  - an attribute's named argument given twice: "Duplicate named
    parameter $a".
- With PhpTypeChecker, for PHP 8.4 only, `declare(strict_types=1)` after
  an empty statement is an error (9826). A closing tag where a statement
  starts is such an empty statement (GH-19719, fixed in PHP 8.5). The
  parser marks the next statement of the file's top-level list
  `afterEmptyStatement`.
- An import's alias, or the name of an item of a group import, may be a
  type name, `self` or `parent`, as in Zend's grammar (T_STRING).
  `use function X as int;`, `use const X as null;` and
  `use function Foo\{int, self};` compile in PHP and were rejected
  ("Expected alias"). For a class import, PhpTypeChecker reports Zend's
  "Cannot use X as self because 'self' is a special class name" (9831),
  also when the name ends in such a word (`use Foo\Int;`).
- A property hook's body is a function of its own for the writes the
  parser checks (ADR-016):
  - a by-reference get hook that returns a nullsafe chain, or a short
    one (`&get => $this?->y`), gets "Cannot take reference of a nullsafe
    chain". It was accepted.
  - A get hook of a class declared in a by-reference function no longer
    gets that error, which Zend does not report there.
  - A `yield` in a hook no longer makes the function around it a
    generator.
- With PhpTypeChecker, `#[\Attribute]` is checked as Zend checks it
  (9829): on any target but a class ("Attribute "Attribute" cannot target
  function (allowed targets: class)", naming the attribute as written),
  repeated ("Attribute "Attribute" must not be repeated"), and from PHP 8.5
  on an abstract class, an enum, an interface or a trait ("Cannot apply
  #[\Attribute] to trait App\Demo"). `#[\DelayedTargetValidation]` defers
  the target and kind checks to runtime, not the repeat. Each was accepted.
- A call that creates a closure is checked as Zend compiles it
  (`zend_compile_args_ex()`, `zend_compile_method_call()`, 9601). The
  arguments of a partial application (PHP 8.6) get Zend's messages, for
  the first argument out of place: "Variadic placeholder may only appear
  once", "Variadic placeholder must be last", "Cannot use positional
  argument after named argument", "Cannot combine partial application and
  unpacking", "Cannot use argument unpacking after named arguments". They
  had "Invalid partial application argument layout or nullsafe call" or
  "Expected expression, got ','". The parser no longer rejects what Zend
  8.6 compiles: a named placeholder given twice or with a value
  (`f(a: ?, a: 1)`, an error only when the closure is created), the
  partial application of a nullsafe call's result (`$o?->f()(?)`) or of a
  static method of a nullsafe property (`$o?->c::f(?)`), a nullsafe
  operator on `$this`, and any of these errors in an operand Zend does not
  compile (`false && f(..., ...)`). A first-class callable of a nullsafe
  chain (`$o?->f(...)`, `$o?->p->f(...)`), accepted on every target, is
  rejected with Zend's "Cannot combine nullsafe operator with Closure
  creation". A placeholder among the arguments of `new` or of an
  attribute gets Zend's "Cannot create Closure for new expression" or
  "Cannot create Closure as attribute argument".
- With PhpTypeChecker, a partial application of a parent hook call
  (`parent::$x::get(?)`, PHP 8.6) is the closure Zend refuses to create
  ("Cannot create Closure for parent property hook call", 9830); it was
  accepted.
- `#[\Override]` on a constant or an enum case that overrides nothing
  (PHP 8.6) gets Zend's message, naming the class Zend names: "C::X has
  #[\Override] attribute, but no matching parent constant exists", the
  class using the trait for a trait's constant, and an anonymous class as
  Zend names one before its NUL byte (`class@anonymous`, `P@anonymous`).
- In a constant expression (PHP 8.5, 8.6), a callable of an instance
  method gets Zend's "Constant expression contains invalid operations"
  and a number as a function's name "Illegal function name"; a heredoc
  naming the function, which Zend accepts, is no longer rejected.
- With PhpTypeChecker, runtime references to `self`, `parent` and
  `static`, relative or not, need the class scope they name, as Zend
  checks them (`zend_ensure_valid_class_fetch_type()`, 9831): after `new`,
  before `::` of a static call, a class constant or a static property, in
  `X::class` and after `instanceof`, in a named function (one declared in
  a method too: "Cannot use "self" when no class scope is active"), and
  `parent` in a class without a parent. Code at the top level of a file,
  closures and traits stay unchecked, as in Zend. Each was accepted.
- With PhpTypeChecker, a parent hook call (`parent::$x::get()`) is checked
  as Zend recognizes and checks it (9830): outside a class, as a
  first-class callable ("Cannot create Closure for parent property hook
  call"), outside a property hook, for another property or for another
  hook. Zend reads `parent` by its fetch type, so `\parent::$x::get()` is
  such a call and not an invalid class name, and the property's name may
  be a literal (`parent::${'x'}`, `parent::${1}`). A name the parser cannot
  spell as Zend does (a double-quoted string with an escape) leaves the
  call an ordinary static call. Syntax-only parsing is unchanged.

- Property hooks, as Zend 8.4, 8.5 and 8.6 compile them, with Zend's
  messages (ADR-018 amendment, SPEC-002 §4.3, §4.6 to §4.8):
  - a modifier on a hook other than `final`, or `final` twice, is the
    error Zend raises as it parses ("Cannot use the public modifier on a
    property hook", 9633), not a syntax error with another message;
  - a hook name other than `get` or `set`, an empty hook list, a parameter
    list on `get`, a `set` hook without exactly one parameter or with one
    by reference, variadic or with a default, and a hook declared twice
    are rejected as Zend's compiler rejects them (9830); some were syntax
    errors with other messages, the others were accepted. `GET` and `Set`
    are hooks, as in Zend. Without the semantic passes, the parser still
    rejects the names and the empty lists;
  - the type of a set parameter is checked with the classes declared
    before its class, as Zend does when it compiles it
    (`public A $p { set(B $v) {} }` with `A` and `B` unrelated);
  - a source with several errors reports Zend's first one first: the
    checks of a property and its hooks run in Zend's order, and an error
    of the linker no longer comes after, or gives way to, an error the
    type checker reports later in the source;
  - a hook list on a parameter promotes it, with or without a modifier
    (`ParamNode::isPromoted()`), as in Zend;
  - a hook list after the second property of a declaration
    (`public $a, $b { … }`) is a syntax error, as in Zend.
- Modifier lists, as Zend 8.4, 8.5 and 8.6 parse them (SPEC-001, 9634):
  a member's list with a modifier its target refuses (`readonly` or a set
  visibility on a method; `static`, `abstract`, `readonly` or a set
  visibility on a class constant; `static` or `abstract` on a parameter),
  with a second visibility or set visibility, with a modifier twice, or
  with `final` and `abstract` on a method or a property; a class's with a
  modifier twice or `final` with `abstract`; an anonymous class's with
  `abstract`, `final` or `readonly` twice. Each was accepted, or for
  `abstract` with `final` reported by the type checker (9828) only; the
  parse now reports, alone too, the first modifier Zend fails on. `var`
  anywhere but alone before a property is the syntax error Zend raises
  ("Expected variable, got 'static'"), not an accepted property.
- Constant expressions, as Zend compiles them: `new` in a property
  default, a class constant or an enum case ("New expressions are not
  supported in this context"); of an anonymous class, of a dynamic class
  name, of `static`, or with an unpacked argument where Zend allows it;
  `match`, an assignment, `isset`, `empty`, `print`, `exit`, `include`,
  `yield`, `list()`, a static property and the unary operators Zend has
  none of ("Constant expression contains invalid operations") were
  accepted. An arrow function has Zend's message too, and under PHP 8.4
  no longer the PHP 8.5 gate of closures: no version takes one.
- Messages print the class as Zend prints it: "Private constant C::X
  cannot be final as it is not visible to other classes", "Property
  C::$p cannot have type void", "Property C::$p cannot have type
  ?callable" with the whole type, its classes resolved and `self` and
  `parent` as each version prints them (as written in 8.4, the class and
  its parent from 8.5, but in a trait or an anonymous class), "Readonly
  property C::$p must have type"; an anonymous class is named after its
  parent or first interface as Zend names it, in a parse alone too, not
  `class@anonymous`.
- A property and a class constant are checked in Zend's order, up to its
  first error: a property's modifiers, then its type, a constant's type,
  then its modifiers; then the value; then a readonly property's rules
  and an interface constant's visibility. `public void $p = new X` reports
  the type, as Zend does, not the default.
- A by-reference set hook (`&set`) is deprecated from PHP 8.4, as Zend
  deprecates a by-reference function returning void.
- `declare()`, as Zend 8.4, 8.5 and 8.6 compile it (SPEC-001, 9826): a
  directive's value that is not a literal ("declare(ticks) value must be
  a literal", with the name as written) was accepted but for
  `strict_types`: `-1`, `true`, a constant, `new`, an interpolated string
  (literals joined with `.` are one, as in Zend). Each directive is
  checked in Zend's order, so `declare(strict_types=true)` reports the
  literal, not the value. An `encoding` that is not a literal stops the
  parse as in Zend ("Encoding must be a literal", reported by the parse,
  alone too, before any compile error); one after another statement, an
  empty one too, or in a body is not the first statement.
- The structure of a script is checked with the walk, statement by
  statement, as Zend compiles it: a declare before its body, a namespace
  before what follows it, the code after a braced namespace after the
  statement's own errors. The first error is Zend's:
  `function f(void $x) {} declare(strict_types=1);` reports the parameter,
  and `namespace A {} function f(void $x) {}` only the parameter.
- The default value of a readonly property, or of a property of a readonly
  class, under PHP 8.4 and 8.5: with PhpTypeChecker, the parse no longer
  reports "Readonly property default requires PHP 8.6" first. The type
  checker reports Zend's error ("Readonly property C::$p cannot have
  default value") where Zend raises it, after the errors of the type and
  the value: `public readonly int $p = new X` reports the `new`. Without
  the type checker, the parse still reports the PHP 8.6 feature.
- A fully qualified `\self`, `\parent` or `\static` names no class
  ("'\static' is an invalid class name"). It was accepted after `new`,
  in a static call, a class constant and a static property, after
  `instanceof`, in a catch, after `extends` and `implements`, in a trait's
  use, its `insteadof` and its aliases, as an attribute's name, and in a
  constant expression, where Zend's evaluation reports it first. In a type
  the message was "Type declaration 'self' must be unqualified"; it stays
  for `\static` under PHP 8.5 and 8.6, where `static` is a built-in type.
  `\Foo\static`, `\self::class` and `1 instanceof \self` stay accepted,
  as in Zend.
- Names in types, as Zend compiles them (`zend_compile_single_typename()`):
  - under PHP 8.4, `\array` and `\callable` are classes, apart from the
    keywords' types (`array|\array` is no duplicate, `\callable|object`
    is redundant); they were rejected ("Type declaration 'callable' must
    be unqualified"). Under 8.5 and 8.6, they have Zend's error ("Cannot
    use "callable" as a type name as it is reserved");
  - a relative built-in type (`namespace\int`) must be unqualified, as a
    fully qualified one must; it was accepted;
  - `namespace\self`, `namespace\parent` and `namespace\static` need the
    class scope they name, as `self` does, and `namespace\self|self` is a
    duplicate. Under 8.4, `namespace\static` is the class `static`, which
    an intersection takes and `static` does not duplicate; it was rejected
    there. Under 8.5 and 8.6 it must be unqualified;
  - a class name ending in a reserved word, resolved as Zend resolves it,
    was accepted ("Cannot use "N\Foo\int" as a type name as it is
    reserved"); `array` and `callable` are ones from 8.5;
  - in an intersection, `self`, `parent` and `static` outside the class
    scope they need report that first, as in Zend, and `Self` is printed
    as written.
- A relative `namespace\self`, `namespace\parent` or `namespace\static`
  outside a type, as Zend reads it (9831): before `::` of a class
  constant, as an attribute's name and after `new` in a constant
  expression ("'namespace\self' is an invalid class name"), after
  `extends` and `implements` and in a trait's use and its adaptations
  ("Cannot use "self" as class name, as it is reserved"), in a catch ("Bad
  class name in the catch statement"); each was accepted.
  `namespace\self::class` in a constant expression needs the class scope
  `self::class` needs. After `new`, before `::` of a static call or a
  static property, and after `instanceof`, the class scope of `self`,
  `parent` and `static`, relative or not, is not checked yet.
- Constant expressions no longer report what Zend's evaluation drops: the
  branch of `?:` and the side of `??` that a literal, `true`, `false`,
  `null`, `__LINE__` or an empty array decides, and the side of `&&` or
  `||` such a constant decides (`const X = true ? 1 : $x;`,
  `function f($p = 1 ?? $x) {}`). `new` and `match` there were rejected
  by the constant expression checks above, a variable or a call before
  them. Where the parser cannot fold the condition (a persistent constant
  such as `PHP_VERSION_ID`, arithmetic), both sides are checked, as
  before (ADR-016 amendment).
- `[] && …` and `__LINE__ || …`: Zend compiles no side these constants
  decide, and the parser no longer reports what that side would raise.
- `PrettyPrinter` prints hook names, empty hook lists and empty parameter
  lists as the source wrote them.
- Documentation: the README's example of target versions and limits, and
  the examples of comments, PHP 8.6 and class linking in the usage guide,
  lacked imports or a variable and did not run; each is now complete and
  asserts its result. The usage guide's section on resource limits moved to
  the [how-to guide](docs/how-to/parse-untrusted-code.md), with what it
  lacked: cancellation in practice and parsing in a separate process.
- `PrettyPrinter`'s docblock said comments are not kept; the printer
  writes the comments attached to a node (ADR-015) before it.
- SPEC-001 listed diagnostic 9603 as an error; recovery demotes cascades
  to information (ADR-002 §5), as the parser reports them.

### Changed

- Under PHP 8.4 and 8.5, with PhpTypeChecker, the default value of a
  readonly property is reported with 9828 alone (Zend's error), not with
  9631 (the PHP 8.6 feature) before it.
- The modifier lists Zend's grammar refuses are reported by the syntax
  pass, with 9634: `final` with `abstract` on a class, a method or a
  property, which in 4.15.0 the type checker reported with 9828, has the
  new code, and is reported without the type checker too. 9828 keeps the
  modifiers Zend's compiler refuses (SPEC-001).
- CI runs every PHP example of the README, of `docs/` and of the
  docblocks with `kcode docs:examples:run`, in a job of its own that pins
  Devkit 1.6.0, the first release with the command, by version and
  SHA-256; the integration verdict requires it. The other jobs keep
  Devkit 1.4.0.

## [4.15.0] — 2026-12-11

More of Zend's compile-time checks for PHP 8.4, 8.5 and 8.6, with Zend's
messages (codes 9821–9829, constant expressions, operands Zend does not
dereference, `#[\Override]` and the other property-hook checks), the
syntax hot-path work, Devkit 1.4.0 and the mutation evidence of waves 1
to 5: the pull requests merged from #186 to #234.

### Added

- `DiagnosticCode` constants for the compile-time rules listed under
  Fixed: `INVALID_ENUM_MEMBER` (9821), `INVALID_PARAMETER_NAME` (9822),
  `INVALID_ARGUMENT_ORDER` (9823), `INVALID_DECLARATION_TYPE` (9824),
  `INVALID_NEVER_RETURN` (9825), `INVALID_SCRIPT_STRUCTURE` (9826),
  `INVALID_CONTROL_FLOW` (9827), `INVALID_MEMBER_MODIFIER` (9828) and
  `INVALID_ATTRIBUTE_TARGET` (9829). No other public type, method or
  constant changed since 4.14.0.

### Changed

- The security policy lists 4.15 as supported; UPGRADING covers 4.14 to
  4.15.
- Improved indexed native token skipping, span merging and syntax hot paths
  (PRs #191–#195 and #197); preserved defensive checks and existing quality
  gates. The [official post-197 snapshot](docs/benchmarks/jit-engineering-closure/OFFICIAL-CI.md)
  records the independently measured competition and instruction gate.
- Simplified the README and moved detailed consumer guidance to
  [docs/usage.md](docs/usage.md). Historical benchmark evidence remains versioned.
- Toolchain: KaririCode Devkit 1.4.0 (was 1.3.1), checked against its
  published SHA-256 and build attestation; `devkit.php` names the
  `kariricode` quality profile. Tool versions, generated configs and
  mutation evidence are unchanged
  ([record](docs/quality/devkit-migration.md#follow-up-v140)).
- Mutation runs reuse compiled PHPUnit, tool and test code through
  OPcache's file cache; `src/` and `build/` are never cached, and a test
  that fails closed runs before every Infection run of the workflows
  ([ADR-023](docs/ADR/ADR-023-compiled-code-cache-for-mutation-runs.md)).
  Thresholds, timeout, workers, shards and runtime limits are unchanged.
- The parser and lexer termination sentinels also check what their sources
  build: the parser's tree and diagnostics, hashed, and the lexer's tokens.
  When Infection runs one of them first, a mutant that changes that output
  now fails there, not only one that loops (#213). In the full gate they
  killed 740 mutants instead of 290; the campaign's time, read at the same
  runner speeds, did not change measurably
  ([ledger](docs/quality/p0-acceptance-ledger.md)).
- Mutation evidence, wave 1: the 217 mutants the full gate left escaped in
  `PhpTypeChecker`, `HeapFlowState`, `PhpLexer`, `StringInterpolation` and
  `CompileTimeLinker`, and one in `TypeDeclarationRules` on a line the wave
  changed, are classified one by one: 76 killed by five new test classes,
  20 removed with dead or redundant code, one by a fix, and 121 equivalent,
  each with its reason
  ([record](docs/quality/mutation-escaped-record-wave-1.md)).
- Mutation evidence, wave 2: the 149 mutants the full gate left escaped in
  `UserClasses`, `ControlFlowBuilder`, `OverrideConstantRules`,
  `TypeDeclarationRules` and `PhpHeapTransfer` are classified one by one:
  105 killed by four new test classes and new Zend fixtures (8.4, 8.5 and
  8.6), 2 removed with dead code, and 42 equivalent, each with its reason
  ([record](docs/quality/mutation-escaped-record-wave-2.md)).
- Mutation evidence, wave 3: the 147 mutants the full gate left escaped in
  `Variance`, `LexicalContextBuilder`, `DefaultValue`, `NominalTypeResolver`,
  `ReceiverMethodExecution` and `PhpArrayValues` are classified one by one:
  95 killed by new test classes and Zend fixtures (8.4, 8.5 and 8.6), 19
  removed with code that never fired, 5 by fixes, and 28 equivalent, each
  with its reason. Two wave-1 equivalents of `StringInterpolation` were
  wrong and are fixed
  ([record](docs/quality/mutation-escaped-record-wave-3.md)).
- Mutation evidence, wave 4: the 119 mutants the full gate left escaped in
  `PrettyPrinter`, `PartialMethodSignatures`, `PhpSequentialArrayLiteral`,
  `ArraySnapshot`, `ExpressionParser` and `PhpParser` are classified one by
  one: 58 killed by new test classes and Zend fixtures (8.4, 8.5 and 8.6),
  10 removed with code that never fired, 9 by fixes, and 42 equivalent, each
  with its reason ([record](docs/quality/mutation-escaped-record-wave-4.md)).
- Mutation evidence, wave 5: the 102 mutants the full gate left escaped in
  `MethodDispatchResolver`, `ReceiverFlowIndex`, `ControlFlowRules`,
  `NoDiscardFlowRules`, `Inheritance` and `DeclaredPropertyResolver`, and
  three in `MethodLookup` and `ReceiverConstructorEffects` on lines the wave
  changed, are classified one by one: 85 killed by new test classes and Zend
  fixtures (8.4, 8.5 and 8.6), 13 removed with code that never fired, and 7
  equivalent, each with its reason
  ([record](docs/quality/mutation-escaped-record-wave-5.md)).

### Fixed

- The full gate installs one toolchain: `devkit.lock` pins every package
  `kcode init` installs. On `e750ae3` a Symfony release published during the
  run split the toolchain, and the devkit stopped five shards with
  "plan provenance mismatch" before any mutant ran
  ([record](docs/quality/devkit-migration.md#follow-up-pinned-toolchain)).
- Each run of `tools/quality/mutation-opcache.sh` creates its own private
  cache directory and blacklist (#212). With one fixed directory under the
  shared temporary root, a second campaign could rewrite the blacklist of a
  running one and let its `src/` into the cache; local concurrent runs only,
  since every CI job has its own runner temp
  ([ADR-023](docs/ADR/ADR-023-compiled-code-cache-for-mutation-runs.md)).
- A property's set hook typed on one side only is rejected, as Zend
  rejects it: `public int $x { set($v) {} }` and `public $x { set(int $v) {} }`
  ("Type of parameter $v of hook C::$x::set must be compatible with
  property type"); the type checker accepted them. A qualified built-in
  name there (`set(\string $v)`) now gets only its own error, "must be
  unqualified", as in Zend.
- A cancellation inside a heredoc body reports the body's line and column;
  `PhpLexer` reported the opener's.
- Constant expressions reject the class references Zend rejects while it
  compiles, with Zend's messages: `static::class` ("static::class cannot be
  used for compile-time class name resolution"), `(expression)::class`, a
  number as a class ("Illegal class name"), `static::X`, and `self`,
  `parent` or `static` where no class scope is active or the class has no
  parent; also `instanceof` and backtick strings ("Constant expression
  contains invalid operations"). A string, or literals joined with `.`,
  still names a class.
- Defaults in inheritance messages print as Zend prints them: -2^63 folds to
  an integer, a numeric string with leading zeros or a form feed keeps its
  integer value, a class named by a string or by an expression folding into
  one prints its name (`'C'::X` as `C::X`), and heredoc and nowdoc defaults
  print their value; a nowdoc printed its raw source, a heredoc
  `<expression>`.
- A set hook typed `callable` follows the target version: before PHP 8.5 a
  Closure is no callable there, and the class is linked while it compiles,
  as Zend 8.4 links it.
- A heredoc whose closing marker is indented by more than 65,535 characters
  keeps its text. The indentation was removed with a pattern PCRE refuses
  past that length; the literal parts became empty, with warnings.
- The pre-push hook clears Git's repository-local variables before its
  checks run. Pushed from a linked worktree, Git exported that worktree's
  `GIT_DIR`, so the corpus fetch of the instruction gate ran inside the
  pushing repository: it set `core.bare` and moved the worktree's `HEAD`.
- Enforced local Zend compile-time semantic rules across PHP 8.4, 8.5 and 8.6 in
  `PhpTypeChecker` (`9821`–`9829`): `declare(strict_types)` and `namespace`
  placement, enum properties/backing types/cases, reserved/duplicate/variadic/promoted
  parameters and `catch ($this)`, call and attribute argument ordering,
  conflicting member modifiers and duplicate class constants/properties,
  declaration type context/redundancy/DNF/qualification/class-scope constraints,
  `void`/`never` returns and yields, `break`/`continue`/`goto`/default
  control-flow rules, and version-aware built-in attribute targets (respecting
  `#[\DelayedTargetValidation]` on PHP 8.5+).
- `++$x ** 2`, `--$x->y ** 2` and `$a = &$b ** 2` parse as Zend parses
  them, `(++$x) ** 2` and `($a = &$b) ** 2`; the parser took `**` into the
  operand and rejected them ("Cannot increment or decrement this
  expression", "Cannot take a reference to this expression"). The operand of
  a prefix `++`, `--` or `&` is a variable: only dereferences bind to it.
- Attributes before an operand other than a closure or an arrow function
  are a syntax error, as in Zend: `$y = #[A] $x;`, `#[A] f();`,
  `f(#[A] 1);`, `$y = #[A] static::$x;` ("Expected 'function' or 'fn' after
  attributes"); the parser accepted them. An attributed statement such as
  `#[A] function () {} + 1;` gives its groups to the closure, not to the
  whole expression, which the printer printed as `#[A] (function () {} + 1);`,
  a source Zend rejects.
- `new A(...)`, `new class(...) {}` and an attribute argument `(...)` are
  reported with Zend's compile errors ("Cannot create Closure for new
  expression", "Cannot create Closure as attribute argument"), except in an
  operand Zend does not compile; the parser accepted them.
- The warning on a partial application that does not fit the signature
  names the target as declared (`App\Models\Post::Make()`), not by its
  lowercase key.
- `PrettyPrinter` in strict mode throws for an operator it has no symbol
  for; it printed `/* ? */`.
- A call, a subscript, `->`, `?->` or `::` after an operand Zend's grammar
  does not dereference is a syntax error, as in Zend: a closure, a `match`,
  `isset()`, `empty()`, `exit()`, `eval()`, a number, a heredoc, a nowdoc,
  backticks, a postfix `++` or `--`, `exit(...)`, a magic constant called
  or before `::`, and `static` before anything but `::`. `::` after a
  number in parentheses, and before a member other than `class` after an
  array of literals or `true`, `false`, `null` or `__LINE__` in
  parentheses, is Zend's compile error "Illegal class name", except in an
  operand Zend does not compile; `[$a]::C` compiles. The parser accepted
  them all ([ADR-001](docs/ADR/ADR-001-pratt-tdop-expression-engine.md#amendment--operands-of-prefix-variables-and-dereferences-2026-12-10)).
- `void` and `never` outside a standalone type are reported in Zend's words:
  "Void can only be used as a standalone type" and "never can only be used
  as a standalone type", in 8.4, 8.5 and 8.6. The parser said "Type void …"
  and "Type never …", which only `mixed` takes
  ([record](docs/quality/mutation-escaped-record-wave-5.md#3-changes-to-the-source)).
- `#[\Override]` on a property hook that overrides nothing is rejected, as
  Zend rejects it: "C::$p::get() has #[\Override] attribute, but no
  matching parent method exists", in 8.4, 8.5 and 8.6. A hook overrides
  when the parent's property, not private, has its operation: a hook of
  its kind, or a backed property's get, and set unless readonly. Zend
  checks a property's own `#[\Override]` (8.5) first, then its get hook,
  then its set hook; the parser accepted them all. php-src's
  `override_attribute_fail` now gets Zend's verdict
  ([ADR-018](docs/ADR/ADR-018-compile-time-class-linking.md#amendment--override-on-property-hooks-2026-12-11)).
- The property-hook errors use Zend's words: "Hooked properties cannot be
  readonly", "Non-abstract property hook must have a body" and "Type of
  parameter $v of hook C::$x::set must be compatible with property type";
  the parser named only the property, in its own words. A get by
  reference beside a set on a backed property (9810) is checked where Zend
  checks it, as it links the class ("Get hook of backed property C::x with
  set hook may not return by reference"): a class Zend does not link while
  it compiles, one whose parent is declared elsewhere, is no longer
  rejected, and a `&get` a class inherits beside its own `set` is, as is one
  beside a `set` on a property that redeclares a backed property. A hook of
  a static property, or a final hook of a private one, gets Zend's first
  error ("Cannot declare hooks for static property", "Property hook cannot
  be both final and private") rather than the missing body. php-src's
  `get_by_ref_backed`, `invalid_static_prop`, `invalid_final_private` and
  `private_prop_final_hook` now get Zend's error. An
  anonymous class is named in these messages, and in the linker's, as Zend
  names it: its parent's name, else its first interface's, else `class`,
  before `@anonymous`
  ([ADR-018](docs/ADR/ADR-018-compile-time-class-linking.md#amendment--zends-hook-messages-and-anonymous-class-names-2026-12-11)).

## [4.14.0] — 2026-12-06

Comments in the tree, write contexts and compile-time deprecations by
target version, PHP 8.6 as the default target, compile-time class
linking, the conformance corpus, public API tiers, performance locks and
the tracing-JIT work, PRs #148–#185.

### Added

- Comments in the tree: statements, the first node of a class member
  declaration, enum cases, trait uses, parameters, property hooks and
  switch cases keep the comments before them and those after their
  attribute groups. `Node::comments()` returns them as `Comment` values
  (text, line, column, offset, `span()`, `isDoc()`); `Node::docComment()`
  is the last doc comment, as in nikic/php-parser (ADR-015).
- `PrettyPrinter` writes the attached comments back, realigning block
  comments in the doc-comment layout.
- `CommentOracleConformanceTest`: on the package's sources, declaration
  comments and attached comments match nikic/php-parser's.
- PHP 8.6 parameter doc comments: a parameter also keeps the comments
  between its parts and after it, up to the comma, so `docComment()` is
  what `ReflectionParameter::getDocComment()` gives under PHP 8.6 on the
  33 placements of `tests/Fixtures/php86-parameter-doc-cases.php`
  (three pinned divergences); `tools/quality/php86-parameter-doc-oracle.php`
  checks them against Zend 8.6 (ADR-015 amendment).
- Write contexts, checked as PHP's compiler checks them on every target:
  assignment, compound assignment and `??=` targets, `++`/`--`, unset,
  foreach keys and values, destructuring lists, `&` operands, appends,
  closure uses, `global`, `static` and `isset()` (ADR-016).
- PHP 8.6: property writes on objects held in constants, and writes
  through the result of an assignment; Php84 and Php85 report them with
  9631.
- Compile-time deprecations as warnings (9630), for the target versions
  that have them: PHP 8.6 (returns from `finally`, returns and yields in
  constructors and destructors, nullable `__debugInfo()`, the names
  `readonly`, `let` and `is`, class constants called `namespace`), PHP
  8.5 (backticks, non-canonical casts, `case X;`) and earlier versions
  (implicitly nullable and required-after-optional parameters, `_` as a
  class name, `${}` interpolation) (ADR-016).
- `tests/Fixtures/write-context-cases.php` (927 sources) and
  `tests/Fixtures/deprecation-cases.php` (423), recorded from Zend
  8.4.28, 8.5.13 and 8.6.0: the installed Zend lints them in the 8.4 and
  8.5 jobs, the Zend 8.6 job runs their 8.6 columns.
- Conformance corpus (`tools/quality/conformance.php`,
  `docs/quality/conformance.md`): php-src's `.phpt` sources at
  `php-8.6.0`, `php-8.5.13` and `php-8.4.28` and the 100 most popular
  Packagist packages, pinned by commit, compiled by Zend for each target
  (`php -n -l`) and parsed by the parser and nikic/php-parser. The
  Conformance corpus workflow runs it for Zend 8.4, 8.5 and 8.6 when a
  release is published and attaches the report to the release.
- PHP 8.5 attributes on global constants (`#[A] const X = 1;`):
  `ConstNode::attributeGroups()`, printed back; a group on a statement of
  several constants is error 9632, as in Zend; Php84 reports the feature
  with 9631.
- PHP 8.6: `clone()` applies partially (`clone(?)`, `clone($o, ?)`), and a
  pipe result is a writable base below a property or a dimension
  (`(1 |> f(...))->p ??= 2`, GH-22490); Php84 and Php85 report both with
  9631. `write-context-cases.php` records 68 pipe sources from Zend.
- `__halt_compiler()`: both lexers stop three significant tokens after it
  and return the rest of the source as one InlineHtml token, as
  `token_get_all()` does, and the parser builds a `HaltCompilerNode`
  (`NodeKind::HaltCompiler`) whose `remaining()` is that data; the printer
  writes it back. `A::__halt_compiler()` and `$o->__halt_compiler()` stay
  calls (ADR-014 amendment).
- Built-ins by target version: `new BuiltinRegistry($target)` answers the
  global functions, class-likes and constants php-src added or removed
  after PHP 8.4 for the target, whatever PHP runs the analysis (`clamp()`
  is known for Php86 on PHP 8.4, unknown for Php84 on PHP 8.6); without a
  target the running PHP decides, as before. `BuiltinRegistry::deprecatedSince()`
  gives the first target that deprecates a function or constant.
  `BuiltinVersions` holds the data: 71 functions, 58 class-likes and 110
  constants that changed, 100 functions and 45 constants deprecated,
  generated by `tools/quality/builtin-versions.php` from the stubs of
  php-src 8.4.28, 8.5.13 and 8.6.0 and the internal symbols of those Zend
  builds (ADR-004 amendment).
- Independent review of the PHP 8.6 target by differential execution
  (`docs/quality/php86-review.md`): verdicts and deprecations against Zend
  8.4, 8.5 and 8.6 on the conformance corpus, call shapes, placeholders
  and pipes against nikic/php-parser 5.10 (834,112 calls, no structural
  difference), the printer's output under Zend 8.6, and the built-in data
  against phpstan/php-8-stubs, phpstorm-stubs, Psalm and the php.net
  migration guides. `tools/quality/php86-review.php` runs the AST,
  printer and built-in differentials; `conformance.php run --semantic`
  runs `NameBinder` and `PhpTypeChecker` after the parser.
- `Node::extent()`: the source a node takes as an operand, from the
  outermost `(` around it to the matching `)` when it is written in
  parentheses (the `parenthesizedSpan` attribute), `span()` otherwise
  (ADR-001 amendment).
- The PHP 8.5 deprecation of `$http_response_header` (9630, Php85 and
  later): a read of the variable before the function, method, closure or
  hook writes it, in the order Zend compiles the body, with Zend's fetch
  kinds — a parameter of that name, a by-reference argument of a function
  Zend knows, a list item or a `foreach` key write it; `isset()`, `??`,
  `unset()` and compound assignments neither read nor write it.
  `BuiltinReferenceParameters` lists the by-reference parameters of the
  133 internal functions that have one, generated from the php-src stubs
  by `tools/quality/reference-parameters.php` (ADR-016 amendment).
- Compile-time class linking (ADR-018): `PhpTypeChecker` links the
  classes Zend links while it compiles a file — no interface (a
  `__toString()` method adds `Stringable`), no trait and, for a subclass,
  a top-level declaration whose parent is linked — and reports what that
  linking rejects with Zend's message as error 9819
  (`INCOMPATIBLE_INHERITANCE`): incompatible methods, properties,
  constants and hooks, final, static, readonly and visibility rules,
  abstract members left, `#[\Override]` without a parent member, and the
  checks Zend makes on each method and property as it declares it (a set
  visibility needs a type and may not be wider than the visibility,
  `private(set)` makes a property final, the modifiers of hooks, hooks in
  a readonly class, a default on a virtual property, an abstract property
  without an abstract hook, a set visibility on a virtual property with
  one hook) and the signatures of magic methods
  (`zend_check_magic_method_implementation()`: parameter counts and
  types, static or not, return types, no return type on a constructor or
  destructor). An override of an
  internal method whose return type is tentative is deprecated (9630)
  unless `#[\ReturnTypeWillChange]` marks it. The internal classes are
  those of the always-built extensions, per target (154, 165 and 196
  class-likes for 8.4, 8.5 and 8.6), generated from the php-src stubs and
  arginfo by `tools/quality/internal-classes.php` and compared with each
  Zend build's reflection by `tools/quality/internal-classes-check.php`.
  `tests/Fixtures/inheritance-cases.php` (469 sources) is recorded from
  Zend 8.4.28, 8.5.13 and 8.6.0 by `tools/quality/inheritance-oracle.php`,
  which the Zend 8.6 job runs. On the conformance corpus with the
  semantic passes, the invalid php-src sources accepted go from 623, 606
  and 609 to 351, 341 and 342 (Php84, Php85, Php86) and the missing
  deprecations to none; no source Zend compiles is newly rejected. Cost:
  +2.6 % instructions per pass of the semantic pipeline on the three
  benchmark corpora, up to +65 % on a file of simple classes that extend
  one another; parsing alone is unchanged.

- `tools/quality/mago-differential.php`: Mago's verdicts on the
  conformance corpus against Zend's and the parser's, per target and
  origin, with Mago's messages grouped (`docs/quality/mago.md`). Mago is
  a native binary: the maintainer runs it; CI runs only the harness's
  self-test, on a stub.

- Public API tiers (ADR-019): every class, interface, trait and enum is
  tagged `@api` (146, under the compatibility promise), `@experimental`
  (113, the analysis engine) or `@internal` (52). `ApiSurfaceTest` checks
  the tiers and that stable signatures expose only stable types.
  `TokenCursor`, the return type of `Lexer::stream()`, is stable; the
  parser's plumbing methods (`PhpLexer::fragment()`, the
  `StatementContext` methods of `PhpParser`) are `@internal`. The
  compatibility promise and the deprecation policy are in ADR-019;
  `UPGRADING.md` lists what to change from one release to the next.

- `Span::$startOffset` and `Span::$endOffset`, the offsets of a span
  without its positions, and `Span::equals()`, which compares two spans
  by offsets, lines and columns (ADR-020).
- `tools/quality/parser-benchmark.php` times tolerant-php-parser too
  (`tolerant` engine): Microsoft's package or Phpactor's fork, which share
  a namespace, from an isolated install named by `TOLERANT_AUTOLOAD`.

- Performance locks (ADR-021), in the `Performance` workflow: an
  instruction gate that runs this parser and nikic/php-parser under
  Valgrind on three frozen corpora and fails when the ratio of their
  instructions per steady pass grows by more than 1 % over
  `tools/quality/performance-baseline.json`; and a competition that times
  the four complete pure-PHP parsers on PHP 8.4, 8.5 and 8.6, plain, with
  OPcache and with the tracing JIT, and fails a plain or OPcache lane
  where another parser is faster. `tools/quality/parser-instructions.php`,
  `performance-gate.py` and `parser-competition.py`, with self-tests.

- A pre-push hook that requires the instruction gate at push
  (`.githooks/pre-push`, `tools/quality/pre-push.py`, ADR-021
  amendment): a push whose commits change the source, `composer.lock` or
  the performance tools is measured on the frozen corpora and refused when
  the gate fails, or when Valgrind or PHP 8.4 is missing.
  `performance-gate.py measure --nikic-cache` keeps nikic/php-parser's
  counts per PHP binary, harness, version and corpus. The `Performance`
  workflow no longer runs on pull requests; its competition runs on tags,
  weekly and on request.
- A change to the documentation alone (`docs/**` and the root Markdown
  files) runs neither CI nor `Performance`; the pre-push hook runs CI's
  checks of it instead, the conformance suite's documentation tests and
  the secret scan, and refuses the push when they fail (ADR-021
  amendment).

### Changed

- The README states the supported PHP versions and requirements and the
  current verification; the experimental analysis engine is documented in
  `docs/experimental-analysis.md`. `composer.json` suggests only what
  exists: `kariricode/cache` and any PSR-14 dispatcher; the security
  policy lists 4.14 as supported.
- `Span::$blank` is typed `?Span` instead of `?self`, and the inheritance
  shapes' `$parent` and `$prototype` name their class: PHP 8.4 compared
  a property type `self` with `self` on every write. 0.65 % fewer
  instructions under the JIT, 0.48 % to 0.52 % fewer without it
  (SPEC-004 §5.14).
- Faster under PHP's tracing JIT (ADR-022): the syntax pass passes the
  arguments of its private calls and AST node constructors by position, an
  erratum to Spec V4.3.3 §30, since the JIT compiles no named argument; the
  Pratt, statement and type frames restore their state without a `finally`
  block, which kept the JIT out of every frame that reached one; and the
  lexer's projection, the cursor's cascade check and the Pratt frame use
  no `??`, `?->` or `max()` where they run per token. Under the JIT, 5.4 %
  fewer instructions on PHP 8.4 and 3 to 8 % less time on PHP 8.5 and
  8.6; without it, 2.0 to 2.8 % fewer instructions (SPEC-004 §5.13).
- Php86 is the default target of `ParseConfig` and `SemanticContext` (was
  Php85), after the review of `docs/quality/php86-review.md`: by default
  the parser accepts PHP 8.6 syntax and reports PHP 8.6's compile errors
  and deprecations. Pass `targetVersion: PhpVersion::Php85` to keep the
  former behaviour. `PhpGrammar::phpVersionRange()` is `8.4-8.6`. A
  budgeted parse for Php86 does not walk the PHP 8.5 compatibility rules,
  so it asks the cancellation callback less often than one for Php85
  (`BudgetAccountingContractTest` pins both).
- Both lexers key comments by the token after them; the parser claims a
  construct's comments with one array test and reads no token, so budget
  checkpoints are unchanged. Cost: +0.8 % to +1.4 % instructions on the
  three benchmark corpora.
- A node built on a parenthesized expression covers its parentheses, as
  nikic/php-parser positions it: `(new A)->m()` spans from `(`, and
  `$x |> (f(...))` and `new (f())` up to the last `)`; the parenthesized
  expression keeps its own span. `${name}`, `${name[expr]}` and `${expr}`
  in strings span from `${` to `}`. On the conformance corpus the spans of
  calls, fetches, operations, assignments, ternaries and `${…}` variables
  match nikic's (finding S1 of `docs/quality/php86-review.md`, ADR-001
  amendment). Cost: +0.81 % to +1.01 % instructions per pass on the three
  benchmark corpora (SPEC-004 §5.10).
- `KaririCodeCacheBridge` stores trees under the `ast-v6` namespace, so a
  tree cached before comments, PHP 8.6 parameter comments, the write and
  deprecation notes, the spans around parentheses or the reads of
  `$http_response_header` is not served.
- `& variable` takes no operator after it: `$a = &$b + 1` adds to the
  assignment, as in PHP, and `yield &$x` is `(yield) & $x`.
- Write-context checks, deprecation notes and parameter comments cost
  +1.4 % to +1.8 % instructions per pass on the three benchmark corpora
  (SPEC-004 §5.4).
- `PhpParser` tests the start of an untyped parameter with one map lookup.
- The conformance corpus compares with nikic/php-parser 5.10.0 (was 5.9.0),
  the release the PHP 8.6 review ran against.
- The conformance fixes cost +0.17 % to +0.23 % instructions per pass on
  the three benchmark corpora (SPEC-004 §5.5); the third round −0.00 % to
  +0.29 % (SPEC-004 §5.7).
- CI mutates only what a change touched (ADR-017): pull requests and pushes
  mutate the changed lines of the changed sources on one runner, under the
  thresholds of the full gate, and run no mutation when no source changed.
  The six-shard full gate runs on release tags, weekly, on manual dispatch
  and when a change touches the mutation machinery or more than 40 source
  files; a weekly traced pilot refreshes its shard history.
  `composer mutation-changed` runs the selective lane locally.
- The full mutation gate may take 3,600 runner-seconds in all (was 2,400):
  the same tree took 2,139.5 and 3,000.3 runner-seconds in two runs, and
  hosted runners differ in speed by up to two fifths. Its slowest shard
  still has 600 seconds, and it runs ten shards (was six), since
  runners differ enough in speed to put the critical path at the limit:
  six shards reached it on #153, eight reached 590.4 seconds on `main`
  after #169 (ADR-017 amendments). It keeps two Infection workers
  per runner: the devkit consolidates only two-worker shards, so the
  worker input added for a four-worker trial is gone again.
- `NativeTokenStreamTest` compares the projected tokens as one string per
  token instead of with `assertEquals()`: the projection of
  `write-context-cases.php` took 31 of the 42 seconds of the unit and
  integration suites, and the mutants it covers ran into Infection's
  five-second timeout. The two suites now take 6.5 seconds.
- `WriteContextTest`, `InheritanceTest`, `DeprecationTest` and
  `DefaultValueTest` check their fixture cases in batches of 8 or 16
  (`tests/CaseBatches.php`); a batch reports every case of it that fails,
  by its fixture key. The unit and integration suites hold 3,463 tests
  instead of 5,329, and a mutant these classes cover no longer pays for
  building 2,119 one-case data sets: 18 to 26 % less mutation time on the
  five sources measured, with the same detections (ADR-017 amendment).

- A span the parser builds holds its two byte offsets and builds `start`
  and `end` on their first read, from a table of line starts the source
  builds on its first request (ADR-020). Parsing the three benchmark
  corpora takes 0.868 to 0.959 times the time of the fastest other
  complete pure-PHP parser on PHP 8.4, 8.5 and 8.6 (was 1.065 to 1.187),
  and the kept trees of the nikic corpus are 9 % smaller; reading every
  position of a tree costs about 0.4 µs per position on its first read.
  `Span` is `final` but no longer `readonly`, the documented exception to
  ARFA's readonly value objects; compare spans with `equals()`, since `==`
  tells a parsed span from one built from the same positions. Serialized
  spans are unchanged.
- The native projection no longer carries a line column: token positions
  come from the source when read, and comments keep the engine's lines.

- The native projection maps `T_LNUMBER` through its table, reads the
  table once per token, sends qualified names straight to their check
  and asks for the spelled-cast check only after a cast spelling;
  `Deprecations::noteTypeName()` returns at once for an unqualified type
  name longer than three bytes while no import of the namespace names a
  class it lists; the blank span starts with its offsets initialized, so
  each copy writes them through PHP's fast path. 2.2 % fewer instructions
  per steady pass on the three locked corpora; the instruction baseline
  records 0.7143, 0.7158 and 0.7199 of nikic/php-parser's.

### Fixed

- Found by the printer round trip of the PHP 8.6 review: `new (FOO)` keeps
  its parentheses in the tree, so it is no longer `new FOO`; the class of a
  `new` prints as PHP reads it (`new (f())` printed as `new f()()`, a call
  of `new f()`); text before the first opening tag, such as a shebang line,
  prints first, so a `declare(strict_types=1)` after it still compiles.
- Found by the PHP 8.6 review (ADR-016 amendment): a function that
  returns by reference rejects a nullsafe chain it returns or yields, a
  fetch on every target and a call on Php86 (`zend_is_variable_or_call()`,
  PHP 8.6); the deprecations of an enum case called `namespace` (8.6), of
  returning by reference from a void function, and of `_` (8.4), `let`
  and `is` (8.6) as type names, resolved through the imports as Zend
  does; `#[\DelayedTargetValidation]` keeps PHP 8.5 from rejecting
  `#[\Override]` on a constant or enum case; the semantic passes no
  longer check the right side of `false && …`, which Zend does not
  compile.
- A line comment ends at a carriage return, as the Zend scanner ends it:
  on old Mac line endings the code after it is no longer swallowed.
- Writes PHP rejects are errors: `"s"[0] = 1`, `f() = 1`, `$o?->p = 1`,
  `unset(C[0])`, `$y = &C`, `f(&$x)`, `[] = $a`, `isset(f())`, `use
  ($this)`, `static $$v` and the rest of `write-context-cases.php`; before,
  only a direct assignment target was checked.
- `(unset)` is an error, as since PHP 8.0.
- Valid code the conformance corpus found rejected now parses: strings,
  comments and braces nested in `{$...}` and `${...}` (both lexers); the
  binary prefix of `b'...'`, `b"..."` and `b<<<`; variable-variable member
  names (`A::$$b`, `A::${e}()`, `$o->$$b`); `yield` before a binary
  operator; `exit(...)` and `die(...)`; `default,` in a match arm; a
  group-use separator apart from its prefix (`use A\B \{C}`); functions
  named `null`, `true`, `false`, `self` and `parent`; appends returned or
  yielded by functions that return by reference. A bare `yield` prints as
  `(yield)`.
- A `clone()` call with an argument list is not dereferenced: `->`, `?->`,
  `::`, `[` or `(` after it is an error, as in Zend.
- Numbers end where Zend's scanner ends them, in both lexers: `_` only
  between two digits, a radix prefix only before a digit of its radix, an
  exponent only before a digit (`1__0`, `1_`, `0x_1` and `1e` were read
  whole).
- `const`, `use`, namespace declarations and `__halt_compiler()` outside
  the top level are errors, as in Zend: in a function, a block or a
  nested namespace.
- A heredoc's closing label ends it only at the start of a line of its
  text, not inside the code of an interpolation (`${\n FOO\n}`), where a
  heredoc may even reuse the label (flexible-heredoc-complex-test2 and
  test4 of php-src). `${name}` and `${name[...]}` read the name only when
  it touches the braces, as nikic/php-parser reads it.
- The right side of `&&`, `||`, `and` or `or` that a constant left side
  decides (`0 && …`, `true || …`) is parsed and not compiled, as in Zend:
  its compile errors, compile-time deprecations and write checks are not
  reported, its syntax errors are (php-src's `expect_015`). Under an array
  literal, an append there is still `[]` for reading, as Zend's constant
  evaluation of the elements reports it (ADR-016 amendment).
- Zend's parse errors the parser missed are errors: heredoc and nowdoc
  body indentation (9508), `\u{…}` escapes that name no code point
  (9507), octal literals with 8 or 9 (9509), reserved words as global
  constant names (`const die = 5;`), fully qualified and `namespace\`
  names in a namespace declaration or a group use, an empty group use and
  a type inside a typed one, `new` before anything but a class name, a
  variable or `(expr)` (`new namespace::$x`, `new readonly`), a fetch
  after `new` without arguments (`new A->b`, `new A::C`, `new A['k']`),
  `static` in a property type, and an interpolated offset that is no
  name, number or variable (`"$a['k']"`).
- An expression stacks at most 8,192 operators on one path
  (`ErrorRecovery::MAX_CHAIN`): a longer chain, `$a . $b . …`,
  `$o->a()->b()…`, the tail of `clone (…)` or the class reference of
  `new`, is one error, 9625, and the rest of the source is skipped. The
  parser accepted any length, and PHP crashed with a segmentation fault
  when it freed the tree: about 74,000 operators exhaust the default
  8 MiB stack, and about 18,000 a 2 MiB one, the default of a Fiber
  (ADR-012 amendment).
- `KaririCodeCacheBridge` hands the external cache only trees that nest
  at most 512 levels, as `serialize()` counts them
  (`KaririCodeCacheBridge::MAX_DEPTH`); a deeper tree stays in the
  in-process cache. On PHP 8.4.28 `serialize()` stops at about 1,500
  levels in the 2 MiB stack of a Fiber, so a serializing cache threw from
  `put()`, and `unserialize()` refuses more than 4,096, so such an entry
  never read back; arrays nested to the parser's limit are about 3,080
  levels. One valid file of the 46,360 in the corpora nests deeper than
  512, a symfony/routing fixture (890). `put()` walks the tree once
  before it writes: about a sixth of the time the tree took to parse, a
  fifth of its instructions (ADR-012 amendment, SPEC-004 §5.9).

## [4.13.0] — 2026-12-02

Indexed native path and research consolidation, PRs #145–#146.

### Changed

- Sources of up to 64 KiB and 16,384 tokens are lexed through
  `PhpToken::tokenize()` and kept as columns; `TokenCursor::fromColumns()`
  reads them and builds positions and spans on demand. The projection
  declines any source the package lexer could scan differently, and the
  parser then takes the existing paths (ADR-014).
- The Pratt engine and the statement parser dispatch on kind names and
  build leaf operands inline. A streaming cursor still makes the same
  reads, so budget checkpoints are unchanged.
- Inline column reads fall back to `TokenCursor::tokenKind()`,
  `tokenLexeme()` and `rereadTokenLexeme()`, which answer for streamed
  cursors and past a columnar stream's end only. Fast paths that a
  general path repeats (the `clone(...)` infix loop, the plain-variable
  shortcut in `parseVariable()`, the native `T_SL` heredoc check, the
  redundant checks in the projection's name, cast and string scans) are
  removed or folded, so every mutation of them changes behaviour.
- `LspDiagnosticBridge::toLsp()` indexes the source lines only when the
  bag holds diagnostics; the output is unchanged. In the PERF-H.2.6.5E
  qualification (run 46860747788), converting 544 clean files took 93–96%
  less time on every host and encoding, and the other lanes stayed within
  tolerance.

### Added

- `NativeTokenStreamTest`: the projection against `PhpLexer`, and the
  indexed parse against the streaming parse.
- Contract tests for the cursor's kind-level, span and handle reads
  (`TokenCursorReadContractTest`), expression and statement grammar at
  its seams, `TokenClass`, and budget accounting: checkpoint counts and
  least recursion depth per source, equal to the parser before the
  indexed path (`BudgetAccountingContractTest`).
- `ext-tokenizer` in `suggest`; ADR-014 and SPEC-004 §5.2 with the
  equivalence and benchmark evidence.
- PERF-H and PERF-J research records, with their decision ledger and
  archive manifest in `docs/quality/` (#146).

## [4.12.0] — 2026-12-01

Performance round, PRs #141–#144.

### Changed

- Bounded indexed syntax cursor for sources of up to 64 KiB and 16,384
  tokens, with a transactional lexical probe and streaming fallback (#141).
- The Override-constant and partial-application passes run only when
  their candidate nodes exist; NoDiscard indexing is skipped without
  candidate attributes (#141, #142).
- Repeated Override constant and trait lookups are bounded (#143).
- Verified performance research, decision records and bounded
  experimental harnesses consolidated (#144).

## [4.11.0] — 2026-12-01

Consolidated review and distributed mutation testing, PRs #122–#140.

### Added

- Experimental PHP 8.6 partial function application AST, readonly class
  compatibility, constant `#[\Override]` checks and Zend differential
  contracts (#140, consolidating #125–#138).

### Changed

- Native name scanner with bounded fallback, buffered cursor fill and a
  consolidated operator lookup (#140).
- CI runs six independent two-worker Infection shards with measured
  runtime scheduling and an aggregate mutation guard; DevKit 1.3.1
  (#122–#124, #140).

## [4.10.0] — 2026-12-01

P0 certification, mutation contracts and fixes, PRs #101–#121.

### Added

- Mutation boundary contracts for structured control flow, NoDiscard,
  array values, lexical context, the nominal type resolver, the parser
  pipeline and the lexer (#101–#107).
- Mutation execution evidence, JUnit duration profiling and per-test
  coverage evidence (#109–#113).

### Fixed

- Consolidated static-analysis gate (#108); semantic hardening and
  mutation remediation (#114, #115); parser termination, property hook
  spans and fragment resource context (#116–#118); mutation execution
  failures (#120, #121).

### Changed

- CI isolates the PHP 8.4 acceptance and mutation stages (#119).

## [4.9.0] — 2026-11-30

Semantic consolidation and mutation hardening, PRs #78–#100.

### Added

- Semantic consolidation (#78); mutation hardening of the AST, semantic,
  lexer, parser, diagnostic and flow contracts with a 90 % mutation gate
  (#79–#83); structured mutation diagnostics (#84, #88).
- Abstract-domain algebra and fixed-point verification (#89), composite
  heap invariants (#91), reference lifecycle and saturation contracts
  (#94, #97, #98), cache boundary and Unicode position checks (#95),
  semantic dispatch oracles (#96), identifier canonicalization (#99),
  typed binder adoption and declaration AST integrity (#100).

### Fixed

- Open array shape join with independent key tails (#90); `yield from`
  lexing (#93).

## [4.8.0] — 2026-11-30

Nominal resolution, effects and interprocedural analysis, PRs #61–#77.

### Added

- Declared property storage from the class hierarchy (#61), nominal
  declarations and type constraints (#63), instance and static method
  dispatch (#64), contextual property visibility (#65).
- Function and method effect summaries: inferred, transitive,
  conditional and receiver-aware (#62, #66–#71, #74, #77).
- Bounded interprocedural dependency graph (#72), predicate type
  refinement (#73), lexical namespace and callable contexts (#75) and
  receiver inference from heap flow (#76).

## [4.7.0] — 2026-11-30

Array shapes and effects, PRs #56–#60.

### Added

- Required and optional array keys across joins (#56), exact shape
  presence on control-flow edges (#57), bounded dynamic keys with strong
  and weak updates (#58), open shapes across unknown typed writes (#59)
  and sequential literal effects in heap state (#60).

## [4.6.0] — 2026-11-30

Arrays, copy-on-write and nested references, PRs #36–#55.

### Added

- Flat and nested array element references with guarded copy-on-write
  and deferred backing separation (#36–#42, #44–#49).
- Reference-bearing subarrays, unified physical backing and
  reference-aware array literals, unpacking, copies and spreads
  (#50–#55).

## [4.5.0] — 2026-11-30

Abstract memory, aliases, heap and references, PRs #25–#35.

### Added

- Must- and may-alias relations with strong and weak type updates (#25,
  #26); abstract memory locations, a field-sensitive heap, points-to and
  allocation cardinality, transitive escape analysis (#27–#31).
- Flat array values with copy-on-write (#32); reference cells across
  local and heap slots, integrated into composite flow (#33–#35).

## [4.4.0] — 2026-11-30

Control flow, data flow and types, PRs #17–#24.

### Added

- Statement-level control flow graph with foreach, switch, multilevel
  break and continue, and bounded exceptional flow with finally
  (#17–#19).
- Forward data-flow worklist solver, abstract runtime type lattice and
  type transfer functions (#20–#22), with conservative reference and
  side-effect exposure (#23, #24).

## [4.3.0] — 2026-11-30

PHP 8.5 syntax and NoDiscard, PRs #12–#16.

### Added

- PHP 8.5 pipe operator, `(void)` cast and clone-with syntax (#13).
- NoDiscard resolution through namespaces and imports, with intrablock
  object type inference (#15, #16).

### Fixed

- Documentation conformance and declaration AST invariants (#12);
  callable AST traversal, with PHP 8.5 differential and mutation
  coverage (#14).

## [4.2.0] — 2026-11-29

Robustness, resource budgets and the streaming cursor, PRs #3–#11.

### Added

- Opt-in ResourceLimits and shared ResourceBudget for source bytes,
  lexer tokens, observed AST nodes, depth, recursion, elapsed time and
  cancellation; terminal diagnostic 9626 and null AST on exhaustion.
- Optional BudgetAwareBinder and BudgetAwareTypeChecker contracts; native
  semantic traversals participate in cooperative cancellation.
- Deterministic differential and adversarial regression tests, isolated
  Linux fuzzing with watchdogs, and fresh-process streaming memory
  benchmarks with PHP heap and Linux peak RSS measurements.

### Fixed

- Parser recursion, AST transformations, diagnostics and cache (#3);
  namespace traversal regressions and conformance gates (#4).

### Changed

- Internal forward-only token cursor releases consumed history while
  preserving lookahead, previous token and active marks; public cursors
  retain their existing history mode by default.
- Limited parses bypass AST memoisation; invalid window marks and
  reentrant parser calls are rejected explicitly.
- Lex timing measures outer generator work instead of generator creation;
  Parse excludes that duration.
- CI runs security and SBOM checks independently of earlier quality
  failures and publishes benchmark results.
- ADR-013, README, SPEC-003, SPEC-004, security policy, contributor guide
  and QD-V433 describe the new behaviour and dated evidence.

## [4.1.0] — 2026-11-28

First release published from this repository. It was prepared in two
passes — the review of 2026-09-29, which closed the known limitations of
4.0.1 and whose lists start at "Breaking" below, and the conformance pass
of 2026-11-28 to KaririCode Specification V4.3.3, summarised first. The
review lists keep the codes of the time: add 500 (ADR-011).

### Spec V4.3.3 conformance (2026-11-28)

**Breaking**

- Diagnostic codes move by +500 into block 9500–9999 of the ecosystem
  registry, prefix PS: lexer 9500–9599, syntax 9600–9699, binder
  9700–9799, type checker 9800–9899, grammar and plugins 9900–9989,
  pipeline exceptions 9990–9999 (ADR-011, SPEC-001).
- `ParserException` is the marker interface every exception implements,
  with `$errorCode`. The one concrete exception is `ConfigurationException`
  (Configuration family), with `duplicateGrammar()` (PS_9900) and
  `missingStatementContext()` (PS_9990, formerly `internalError()`);
  messages start with `[PS_<code>]`. `LexerException`, `SyntaxException`,
  `SemanticException`, `TypeException` and `unsupportedPhpVersion()`,
  which nothing threw, are removed (ADR-011).
- Requires `kariricode/contract` ^2.11 and `kariricode/exception` ^2.0.2.
  `composer.lock` is committed; the tools left `require-dev`;
  `extra.kariricode` declares ARFA 1.3 level 1, ASVS 5.0 level 2, Spec
  4.3.3 and `PS 9500–9999` (ADR-010).
- `BuiltinRegistry` is an instance: `has()` is an instance method and
  `register()` is gone; `NameBinder` owns one (ADR-012).
- `ParseConfig::$phpVersion`, `$incremental` and `$symbolResolver`, which
  nothing read, are removed; so are `TokenBuffer`, which nothing used,
  `TokenCursor::skipTrivia()` and `TokenKind::Whitespace`, `Comment` and
  `DocComment`, which the lexer never emits (ADR-012).
- `KaririCodeEventDispatcherBridge::emitPassCompleted()` takes a
  `PassKind` and dispatches `Event\PassCompleted`.
- `ErrorRecovery::recover()` takes the expected kinds as
  `list<TokenKind>`.
- Diagnostic messages no longer end with their position.

**Fixed**

- 50,000 nested parentheses killed the process with a segmentation fault;
  nesting deeper than 1024 levels is now one error, 9625, and the rest of
  the source is skipped.
- `AstCache` served the tree of another source with the same xxh3 hash;
  it is keyed by the source text. `KaririCodeCacheBridge` wrote
  `parser:<xxh3>` keys, which PSR-16 caches reject; they are
  `parser.<sha224>`.
- `NodeTraverser` discarded replacements below the root, so
  `NameResolver`'s annotations never reached the result; `NameResolver`
  mapped function and constant imports onto class names.
- `DefaultDiagnosticFormatter` printed the position twice; it prints the
  span's position once, the column counted from 1.
- The lexer rejected `<>`, read `<?=` as `<?` and `=`, `<?PHP` as a short
  tag and `.5` as a concatenation and an integer, and left the newline
  that follows a close tag in the inline HTML, which PHP does not output.
- Trait conflict rules (`insteadof`, `as`) were skipped and lost on
  reprint; the printer dropped the `&` of `fn&()` and printed
  `use function a, function b;`.
- `KaririCodeDataFlowBridge` streamed through a cursor that kept every
  token.
- The identifier pattern of `ExpressionParser` accepted a trailing
  newline (`$` instead of `\z`).

**Added**

- `Event\PassCompleted`, `KaririCodeEventDispatcherBridge::emitResult()`,
  `PhpLexer::tokens()`, `TokenKind::OpenTagWithEcho`,
  `TraitPrecedenceNode`, `TraitAliasNode`,
  `DiagnosticCode::NESTING_TOO_DEEP` and `ErrorRecovery::MAX_DEPTH`.
- `Exception\PsCode` and `Exception\ConfigurationException`.
- `tests/Integration/ConstructsOracleTest` with
  `tests/Fixtures/constructs.php`: one of every PHP 8.4 construct, its
  recorded tree, and a reprint judged by nikic/php-parser.
  Snapshots of the fixture's tokens and reprint and of every diagnostic of
  the invalid snippets; interpolation and inline HTML compared with
  nikic/php-parser at run time; set-hook decisions taken from `php -l`.
  `tests/Conformance/ArfaConformanceTest` and `CodeBlockRegistryTest`;
  unit tests for the bridges, the traverser, the formatter, the symbol
  table, the grammars, the cursor and the incremental helper. 306 tests.
- `SECURITY.md`, `CONTRIBUTING.md`,
  `docs/quality/QD-V433-COMPLIANCE.md`, ADR-010, ADR-011 and ADR-012.

**Changed**

- The quality gates run through KaririCode Devkit with the root configs:
  `composer check` (PER-CS 3.0, PHPStan max with the strict, PHPUnit and
  cognitive rules on `src` and `tests`, Psalm level 1, the complexity
  budgets of §13 with a baseline of accepted breaches, the three suites,
  mutation testing with MSI ≥ 80), `composer security` and `composer
  sbom`; CI runs them on PHP 8.4 and the suites on PHP 8.5 with the lowest
  dependencies (ADR-010).
- The lookup tables of `PhpGrammar`, `KeywordMap`, `BindingPower`,
  `SynchronizationSet` and `IncrementalParser` are typed class constants:
  no type keeps mutable static state.
- Type docblocks follow the comment criteria C1–C5 of §17; calls with
  three or more arguments name them (§30), except the printf family and
  `Token::isOneOf()`.
- The oracle suites run as integration tests; `tests/Conformance` holds
  the Spec checks.
- ADR-001–009 follow the canonical layout, with the amendments of
  ADR-012; SPEC-001, SPEC-002, SPEC-003 and the README describe 4.1.0.

### Breaking
- `LspDiagnosticBridge::toLsp()` takes the source text and a `PositionEncoding` (default UTF-16, LSP 3.17 `PositionEncodingKind`); it emitted byte offsets as LSP characters.

### Added
- String interpolation in the AST: `InterpolatedStringNode` (`NodeKind::Interpolation`) with decoded literal parts and embedded expressions for `"…"`, heredoc (flexible indentation) and backticks, following the Zend scanner (simple, offset, property, curly and dollar-brace syntax). `PhpLexer::fragment()` lexes `{$expr}` in PHP mode.
- `StaticVariableNode` for the items of `static $a = 1, $b;`.
- Optimize pass (ADR-009): with `ParseConfig(optimize: true)` syntactically clean ASTs are memoised by source; Lex/Parse are skipped on a hit, Bind/TypeCheck still run. `PhpParser` accepts an `AstCache`.
- `PositionEncoding` enum (`utf-8`, `utf-16`, `utf-32`).
- `BuiltinRegistry::has($name, includeRuntime: true)`: reflection fallback for internal symbols of the running PHP.
- Diagnostics 9123 (empty array element outside destructuring) and 9124 (invalid assignment target).
- `tools/quality/`: corpus-parse, differential, roundtrip, recovery (mutation benchmark), builtin-coverage; composer script `quality`; `nikic/php-parser` in `require-dev`, used only as oracle.
- Tests: 190 tests / 576 assertions (was 147 / 454).

### Fixed
- Invalid code accepted without any error: 5.3 % of single-token mutants (seed 20260929). Names were consumed without validation (function, method and class names, aliases and group-use items, `declare` keys, type atoms, the `class` keyword after modifiers, class-constant names; a trailing comma in `declare()`); also `;` in class bodies, properties without a modifier, `namespace ;`, assignment to non-assignable expressions and empty array elements outside destructuring. Now 100 % detected on the four development seeds and 99.8 % (1,198 / 1,200) on two untouched holdout seeds, with no new false positive on the corpus.
- `BuiltinRegistry::has()`/`kind()` answered `false` for every symbol unless a `NameBinder` had been constructed first.
- The registry holds 293 symbols, not "~500" (4.0.0 entry below and ADR-004 corrected).

### Changed
- `StaticVarNode` items are `StaticVariableNode`s (were `AssignNode`/`VariableNode`).
- Interpolating strings are `InterpolatedStringNode`s; backtick literals always are (nikic `ShellExec`).
- SPEC-003 uses the canonical ARFA 1.3 §6 levels (Core / Reactive / Full); the declared level stays 1.
- Docs: ADR-002 §7 (measured recovery), ADR-004 §2, §4.4, §5 (measurement replaces the unverifiable Packagist statistic), ADR-009 (new), SPEC-001, SPEC-003, README.

## [4.0.1] — 2026-09-29

Review with real execution: PHP 8.4.12, PHPUnit 11.5, PHPStan 2 (level 9),
nikic/php-parser as reference oracle, 2,703 real PHP files.

### Fixed
- `PhpLexer.php` did not compile: `// Close tag ?>` ended PHP mode, so no code path of 4.0.0 could run.
- `DiagnosticBag` was never handed to `TokenCursor`; `expect()` never reported.
- `PhpTypeChecker` called the non-existent `PropertyNode::markVirtual()`.
- 13 of 17 declaration node classes were never constructed. Interfaces, traits, enums, enum cases, methods, properties with hooks, parameters, types, attributes, class constants and trait uses are now parsed into their nodes.
- Precedence vs PHP 8: `.` below `+`/`-` and `<<`/`>>`; postfix `++`/`--`; `!` below `instanceof`, `~`/casts/`@` above it; assignment binds to the nearest variable (`!$a = f()`); chained `instanceof` accepted.
- Lexer: casts, flexible heredoc/nowdoc, `#` comments, `#[` attributes, backticks, UTF-8 identifiers, `die`, column tracking after multi-line strings.
- Hook rules: 9310 only for backed properties; interface properties no longer flagged 9314; 9312 (conservative) and 9313 (warning) implemented.
- `PrettyPrinter` changed program meaning: dropped source parentheses, printed `($this->cb)()` as a method call, lost dynamic member names.
- Cascade window counted diagnostics as well as tokens; it now counts consumed tokens only.
- `ErrorRecovery`: N_shifts = 3 (Corchuelo et al.), probes read ahead with `peek()`.
- E-011 (throw-site construction in `GrammarRegistry`) and E-008 (17 section markers).
- Removed a stray `{src/{Contract,…}` directory and a `suggest` entry for a non-existent ClassDiscoveryBridge.

### Added
- Statements: alternative syntax (`endif`, `endforeach`, …), `else if`, labels, namespace `const`, `use function`/`use const`, group use, comma lists in `for`, multi-catch.
- Expressions: closures and arrow functions with real parameters and bodies, `static fn`, anonymous classes (incl. `readonly`), dynamic member names, `@`, reference `&`, named arguments, spread, first-class callable `f(...)`.
- Diagnostics 9120 (nested ternary) and 9122 (chained non-associative operator).
- Tests: 147 tests / 454 assertions (was 31): oracle-verified precedence, invalid syntax, hook rules vs the PHP compiler, round-trip idempotence, executable ARFA errata.
- `phpstan.neon` (level 9); composer scripts `test`, `test-conformance`, `analyse`, `check`.

### Changed
- `ForStmtNode` clauses are lists; `ExitNode` operand is optional; `ArrayLiteralNode` items may be `null` (skipped slots); `ParamNode` and `ClassConstantNode` carry attribute groups, `ParamNode` a write visibility; `ClassNode::children()` includes `extends`.
- `NameBinder::isKnownSymbol()` is public API; 9121 and 9200 are reserved and not emitted.
- Docs: ADR-001 (precedence), ADR-002 (ECOOP 2020, N_shifts = 3, unsourced statistics removed), SPEC-001, SPEC-003, README.

## [4.0.0] — 2026-03-08

### Added
- 5-pass ARFA 1.3 pipeline: Lex → Parse → Bind → TypeCheck → Optimize
- Pratt TDOP expression engine with 17 PHP precedence levels (ADR-001)
- CPCT+-inspired 3-phase error recovery: insert/delete/replace probes (ADR-002)
- Full PHP 8.4 property hooks grammar: get/&get/set, private(set), interface properties (ADR-003, SPEC-002)
- Built-in symbol registry with Tier-1 curated subset (293 symbols; "~500" in the original entry was wrong — see 4.1.0) (ADR-004)
- Generator-backed streaming lexer with O(1) memory (SPEC-003 §P2)
- Incremental parser with boundary expansion (SPEC-003 §P3)
- DiagnosticBag O(1) per-pass bucket architecture (ADR-007)
- TokenBuffer circular ring buffer for CPCT+ probes (ADR-008)
- AstCache with xxh3 hashing and O(1) LRU eviction
- 76 AST node types: 32 Expr + 25 Stmt + 17 Decl + 2 base
- NodeTraverser, NodeDumper, PrettyPrinter visitor infrastructure
- 4 ecosystem bridges: Cache, DataFlow, EventDispatcher, LSP
- Error code range 9000–9999 with per-pass sub-ranges (SPEC-001)
- GrammarRegistry for extensible grammar plugins (SPEC-003 §P4)
- Per-pass timing in ParseResult for observability (SPEC-003 §P5)

### Breaking
- Requires PHP 8.4+ (property hooks, asymmetric visibility, typed constants)
- New namespace: `KaririCode\Parser` (supersedes V3.1 structure)
