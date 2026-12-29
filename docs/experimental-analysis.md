# Experimental analysis engine

Besides the binder and the type checker that `PhpParser` runs when they
are injected, the `KaririCode\Parser\Core\Semantic` namespace holds an
analysis engine for static analysers: control flow, data flow, abstract
types, aliases and references, an abstract heap, array shapes, function
and method effects, a call graph and nominal resolution. These types are
tagged `@experimental`: they are public, but a minor release may change
them (ADR-019). `PhpTypeChecker` uses the NoDiscard rules among them; the
rest runs only when a caller invokes it. Each part states what it proves,
the preconditions the caller certifies and its limits.

## Structured control-flow graph (experimental)

`ControlFlowBuilder::build($block)` creates a statement-level graph from a
parsed `BlockNode` (for example, a function body), with immutable vertices,
labelled successor edges, entry and exit, and structural reachability.
It supports blocks, if/elseif/else, while/do-while/for/foreach, switch,
break and continue with implicit or positive decimal literal levels, return,
explicit throw, direct exit and try/catch/finally. For loops preserve initializer, condition and
update order. Foreach evaluates the iterable once, then represents advancement
and key/value binding on Iterate/Exhausted edges. Switch evaluates the
selector once, tests non-default cases in source order, and preserves body
fallthrough without retesting cases; default is selected only after all tests
miss. Switch counts as a level for break and continue. Unreachable statements remain
represented. The builder accepts a shared `ResourceBudget` and limits
structural recursion to 256 levels and graph expansion to 20,000 vertices/work steps.

Exceptional control flow uses ordered CatchMatch/CatchMiss edges, conservative
Exception edges inside protected regions, and continuation-specific copies of
finally bodies. Normal completion, return, throw and transfers leaving a try
or catch execute finally before reaching their destinations. An abrupt transfer
inside finally overrides the pending continuation; direct exit bypasses finally.
Catch type matching is symbolic, not a runtime type test. Each finally copy can
refer to the same AST node: graph vertex IDs, not AST object identity, distinguish
continuations. Consumers must interpret Exception edges as possible failures,
not as proof of an exception.

Unsupported statements (including goto/labels, declarations and unsupported or
out-of-range transfer levels) return `null`.
Switch-targeting continue follows the break destination; the runtime PHP warning
is not emitted by this graph builder.
Expressions are opaque: implicit exceptions are conservatively approximated at
vertices inside protected regions, not individually modelled. Short-circuit
evaluation, embedded throw/exit, generator suspension, constant condition
folding and interprocedural effects are not modelled. Reachability is structural, not a
proof of runtime execution. The graph is not yet connected to the NoDiscard
or type-inference passes and must not be used as a complete PHP CFG.

## Forward data-flow analysis (experimental)

`DataFlowSolver::solve(graph: $graph, domain: $domain, initial: $state)`
computes input states at reachable CFG vertices using a deduplicated worklist.
Implement `DataFlowDomain<T>` with immutable object states, edge-sensitive
transfer, monotone join (associative, commutative and idempotent), and semantic
equivalence. Returning `null` from transfer marks an infeasible edge; an
empty abstract state is a distinct value. The solver revisits vertices when
joined inputs change and returns the fixed-point map keyed by graph vertex ID.
Missing keys denote unreachable or infeasible vertices. `DataFlowOptions`
bounds processed vertices and edges (100,000 steps by default) and accepts a
shared `ResourceBudget`. Exhaustion or an invalid reachable endpoint returns
`null`, never partial facts; budget cancellation propagates its exception.
Convergence requires a finite-height domain and monotone operations. Domain
callbacks must be deterministic and terminate; the solver does not sandbox or
preempt them. This is a forward analysis engine, not a PHP-specific type
lattice. Expression effects, alias analysis and NoDiscard integration remain
separate work.

## Abstract type lattice (experimental)

`AbstractType` models unions of disjoint PHP runtime value categories (null,
false, true, integer, float, string, array, resource and object), optionally
refining objects to a finite set of exact, resolved runtime class names.
`unknown()` is top, `bottom()` is the empty value set, `join()` is union,
`meet()` is intersection, and `isSubtypeOf()` tests set inclusion. Class names
are case-insensitive and normalized without a leading namespace separator.
Exact classes denote concrete runtime identity, not nominal PHP declarations:
intersecting different exact classes yields bottom; superclass and interface
relationships are not inferred. `exactClass()` returns a name only when the
entire value set consists of one exact class.

`TypeEnvironment` stores immutable, sparse variable facts. Missing facts are
unknown, not evidence of undefined variables. Assignment replaces a fact,
forget removes it, join combines facts pointwise, and narrow intersects a
fact with a constraint (returning null for an infeasible state). Variable
names include the dollar prefix and remain case-sensitive. A reachable state
cannot contain a bottom fact. These operations provide a domain for future
CFG transfer functions; they do not yet implement PHP nominal intersection
or DNF types, reference aliasing, coercion, expression evaluation or NoDiscard
integration. Convergence requires a finite set of class names and variable
keys in the analysis; consumers must retain resource bounds.

## PHP type transfer functions (experimental)

`PhpTypeTransfer` implements `DataFlowDomain<TypeEnvironment>` for the
statement-level CFG. `PhpExpressionTypes` evaluates simple scalar literals,
local variable reads and object construction; exact class identities require
a caller-supplied lexical resolver. Without one, construction produces the
unrestricted object category. Plain local assignments propagate facts, and
strict null comparisons and literal true/false/null conditions refine or
prune edges. Joins and loops are handled by `DataFlowSolver`. Unknown effects,
reference assignments, dynamic targets and exceptional handler entry discard
tracked facts; constructors discard previous facts before recording the
normal result. Large or non-decimal integer literals are conservatively
classified as integer-or-float. Analysis assumes reference-free locals,
no hidden writes through destructors or aliases, and a trustworthy lexical
resolver. This is not a general sound PHP analysis for arbitrary code; alias
tracking, nested expression effects, nominal types, parameter/return summaries
and integration into NoDiscard diagnostics remain pending. Results describe
input states per CFG vertex; the shared exit may also include exceptional paths.

## Conservative reference and effect barrier (experimental)

Dynamic variable names, reference assignments, closures with potential captures,
unknown calls, constructor arguments, global/static bindings and other unmodelled
operations permanently invalidate precise local facts for that analysis path.
The `TypeEnvironment::hasUnknownAliases` flag is preserved through assignments,
narrowing, branch joins and loop iterations. If any incoming path is exposed,
its join remains exposed. Exceptional edges also use this conservative state.
This is a may-exposure barrier, not a points-to graph or exact alias analysis.
Argument-free construction may establish a result type only before exposure;
initial locals must be reference-free, with no hidden writes by destructors,
external aliases or other ambient effects. NoDiscard integration is unchanged.

The barrier also conservatively covers iterator and switch comparison edges;
known break/continue transfers preserve facts. `quarantine()` and
`isQuarantined()` are aliases for `invalidateAliases()` and `hasUnknownAliases`;
`withoutFacts()` clears facts without resetting the exposure flag. A bottom
constraint remains infeasible even after exposure.

## Local alias relations (experimental)

`LocalAliasRelations` models reference-slot relationships separately from value
types. Reference binding detaches the target's prior relationships and copies
the source's definite and possible relationships. Detaching a name preserves
the other aliases. At a control-flow join, must-alias is intersected and
may-alias is unioned; may-alias is deliberately not transitive across paths.
`affectedByWrite()` returns possible targets and `definiteWriteTargets()`
returns definite targets, including the written slot itself. Reflexivity does
not prove a variable is defined. Names are case-sensitive. This finite domain
assumes initially independent named local slots and no unmodelled reference
exposure. It is not a heap points-to analysis and does not replace the existing
effect barrier or enable diagnostics. Storage is quadratic in the number of
related names; integration must impose an explicit resource limit.

## Alias-aware local type updates (experimental, opt-in)

`TypeEnvironment` now combines value facts with local reference relations.
A write replaces the type of every definite alias (strong update) and joins
its old type with the written type for possible aliases (weak update).
Narrowing refines definite aliases only; rebinding and detaching change the
slot relationship without writing to its former aliases. Clearing value facts
preserves known relationships. Joins retain must/may relations and quarantine
states exceeding 1,024 possible distinct alias pairs; the same limit applies
after reference binding. `PhpTypeTransfer(trackLocalReferences: true)` enables
simple named-local reference assignment and unset. The default remains the
previous conservative policy. Both modes quarantine unknown effects, including
calls, external references, dynamic targets and unsupported expressions.
Assumptions about initially independent locals, ambient effects and destructors
remain in force. This is not heap analysis and is not wired into diagnostics.

## Abstract memory locations and heap (experimental)

`HeapRegion` distinguishes allocation-site object regions and abstract array
storage regions; sites must be stable, source/context-qualified identifiers.
`MemoryLocation` identifies canonical properties (including the declaring class
for private slots) or exact integer/string array keys. Array key normalization
uses native PHP integer width. A region is a summary, not proof of a singleton.
`AbstractHeap` stores value types per cell, with unknown on missing cells.
Writes default to weak updates; strong updates require explicit caller proof
that the target cell represents a single concrete location. A weak write to
an unknown cell stays unknown. Joins keep facts known on both paths, and
`forgetRegion()` drops every field in one region without affecting other
regions. Unknown external effects may invalidate the entire heap. Beyond
1,024 known cells, saturation permanently disables precise heap facts.
This domain is not connected to the AST transfer functions or NoDiscard.
Points-to relations, allocation multiplicity proofs, property resolution,
array copy-on-write, references to heap cells, escapes, magic methods and
interprocedural effects remain the responsibility of future integrations.

## Points-to and allocation multiplicity (experimental)

`PointsToSet` distinguishes known possible heap regions, possible non-heap
values and unknown targets. A set widens to unknown beyond 32 distinct regions.
`PointsToState` maps named local slots to these sets, and independently tracks
cumulative allocation upper bounds (none, at most one, many) by region. Each
allocation increments its site's bound; control-flow joins take the maximum,
not the sum. Thus two alternative paths executing a site once do not imply
multiple allocations, but a repeated loop allocation does. Copying a binding
is not an allocation. Assignments can use caller-supplied `LocalAliasRelations`
for strong updates of definite aliases and weak updates of possible aliases.
Missing bindings denote unknown. `uniqueObjectRegion()` identifies a candidate
single concrete object only when the value has exactly one possible region,
no non-heap possibility, and at most one recorded allocation at that site.
It does not establish safe field writes: array copy-on-write, escapes, magic
methods, property slots and heap-cell aliases require separate proofs.
States saturate beyond 1,024 tracked bindings or allocation sites. All sites
must be fresh at entry, and callers must record every allocation, maintain
sound reference relations and invalidate on unknown effects. This domain is
not yet wired into AST transfers or the diagnostic pipeline.

## Heap escape analysis (experimental)

`EscapeState` is an immutable may-escape connection graph. `expose()` records
possible external roots (e.g. return values, unknown calls or global stores)
provided by a caller; `link()` records possible region containment, including
objects in properties or array elements. Reachability follows directed edges
from roots, terminates on cycles, and includes links added after exposure.
Joins union roots and edges before reachability, conservatively allowing paths
assembled from different branches. Edges are retained even after overwrites.
`invalidateEscapedHeap()` forgets facts in reachable regions while preserving
unrelated cells. Unknown exposures or unknown containment targets saturate the
state; saturation invalidates the whole heap. The graph is limited to 1,024
roots and 1,024 edges. This domain assumes initially local regions and complete
caller-supplied escape/containment events; it is not yet connected to AST
transfers, parameter summaries, external alias analysis or diagnostics.

## Composite heap flow (experimental, opt-in)

`PhpHeapTransfer` implements `DataFlowDomain<HeapFlowState>` and composes
local types, points-to facts, abstract heap cells and the escape graph.
It handles simple independent local assignments, local copies, CFG guards,
certified object allocations, certified ordinary property writes and simple
returns. Sites are scope-qualified source offsets. Reallocation forgets the
region's fields; repeated allocations lose singleton eligibility. Field writes
are strong only for an unescaped singleton receiver, otherwise weak or rejected.
Returns expose their possible regions and conservatively forget escaped facts.
Joins and saturation are propagated across the product. The default proof
policy denies allocations and property writes; a trusted caller must certify
exact class identity, no hidden writes, no reference exposure, ordinary field
access, no coercion and no magic/hook/destructor effects. Unsupported operations,
unknown escapes, references, calls, arrays and exceptional edges invalidate the
product. This deliberately restricted analysis does not model array copy-on-write,
heap-cell references or general effect summaries, and
is not enabled in default parser or NoDiscard diagnostics.

## Certified property reads and heap points-to facts (experimental)

Heap cells now retain both value types and possible target regions. The
existing `AbstractHeap::write()` accepts an optional `points` argument;
omitting it conservatively writes unknown points-to information. Both facts
are joined, forgotten, and saturated together, retaining the same cell budget.
`readPoints()` exposes the points-to component. `HeapTransferPolicy` accepts
an independent `readProof` callback certifying accessible initialized ordinary
storage, canonical declaring class and absence of hidden read effects.
`PhpHeapTransfer` handles `$local = $object->property` for a certified static
property on a single known, unescaped region. Reads of unknown cells yield
unknown facts rather than inventing an object identity. Multiple receiver
regions, dynamic/nullsafe access and uncertified reads remain unsupported.
Overwrites and reallocation invalidate obsolete cell facts; historical escape
edges remain conservative and are not retracted. PHP references to heap cells,
array storage and property reads in arbitrary nested expressions remain pending.

## Flat array value and copy-on-write analysis (experimental)

`ArraySnapshot` represents a flat, immutable array value with a definite key
set and type/points-to facts per element. `ArrayValueState` stores snapshots by
independent local variable. Copying a local array shares its abstract value;
writing an exact key creates a new snapshot only for the written local, while
object-valued elements preserve their allocation regions. Joins retain snapshots
only when both paths have identical key sets; order is not modelled. Native PHP
key normalization applies. The composite CFG supports flat literal arrays,
local copies, exact offset reads/writes and return exposure of contained objects.
The supported key syntax is small nonnegative decimal integers, simple single
quoted strings and initial implicit list positions. Missing keys, dynamic keys,
append, nested arrays, reference cells, unpack, calls and unsupported values
invalidate conservatively. No physical refcounts are simulated. Limits are 128
cells per snapshot and 128 tracked arrays; overflow invalidates the product.
Array values stored into object properties remain unsupported. No diagnostics
are enabled. The earlier heap domain still handles ordinary objects.

## Generalized reference cells (experimental)

`ReferenceSlot` identifies a local variable or a resolved heap cell with
collision-free canonical identities. `ReferenceCellState` tracks type and
points-to values and must/may reference relations across these slots. Binding
changes the destination's relation without writing its former aliases; detach
removes one slot; writes strongly update definite aliases and weakly update
possible aliases. Ordinary value copies are distinct from reference binding,
including copies of object identities. An array copy consumer must supply
logical storage identities and prove which elements share reference cells;
no automatic copy-time reference sharing is inferred here. Heap regions must
represent individual resolved slots, not summary allocations. Unknown effects
and limits of 1,024 reference pairs or known facts saturate the domain. Joins
combine possible aliases and intersect definite aliases. This standalone
layer is not wired into HeapFlowState or PHP AST transfer yet; the existing
conservative barriers remain in force for heap references and array references.

## Composite local reference transfers (experimental, opt-in)

`PhpHeapTransfer(trackLocalReferences: true)` models named local `=&` and
local `unset`. `TypeEnvironment` owns the shared local alias relation;
`HeapFlowState` uses the same relation for type, points-to and array snapshot
writes (strong for definite aliases, weak for possible aliases). Reference
rebinding changes only the target slot, while ordinary assignment writes its
reference group. Object allocation preserves the allocation count and updates
aliases; writes to array offsets update definitely aliased array variables,
not independent value copies. Possible array aliases retain a snapshot only
when both the old and written values have compatible definite shapes. Local
unset detaches the slot and clears its facts without changing the group.
The default mode remains unchanged. This is the local integration stage;
`ReferenceCellState` remains standalone for generalized heap-cell references.
Property/offset reference binding, reference-returning functions, by-reference
parameters, nested arrays, reference cells inside copies, external effects and
unresolved aliases still require separate modelling or conservative invalidation.
No diagnostics are enabled.

## Certified object-property reference transfers (experimental)

The existing `PhpHeapTransfer(trackLocalReferences: true)` additionally accepts
`HeapTransferPolicy(referenceProof: ...)` for ordinary initialized untyped
object fields on singleton, unescaped regions. `ReferenceSlot::heapStorageName()`
provides an internal non-lexical name; the same must/may relation used by local
aliases is used for property slots, rather than maintaining competing values
in a second reference store. `HeapFlowState` synchronizes registered fields
from the shared type and points-to facts after every transfer. Direct writes,
local alias writes and rebindings therefore agree with the heap. Repeated
allocation of a registered region, escape, unknown/array-valued cells and joins
with differing registered slot sets invalidate conservatively. At most 128
registered properties are tracked. Property-to-local, local-to-property and
property-to-property bindings are supported under the proof contract; normal
property read/write proofs remain required for ordinary access. Array element
references, typed/readonly/hooked properties, property unset, uncertain object
identity and automatic proof inference are not supported. Standalone
`ReferenceCellState` remains available; the composite uses its shared alias
relation and canonical slot identity rather than duplicating its facts.

## Exact flat-array element references (experimental)

With local reference tracking enabled, an initialized literal offset of an
independent local flat array can be registered as a logical reference slot.
Ordinary offset reads and writes synchronize with local and certified property
aliases via the existing type and points-to relations. Copies preserve
definitely live shared reference groups, but copy ordinary elements by value.
A lone reference slot is copied by value. PHP may defer copy-on-write separation
until a later write. A separate bounded relation records possibly shared array
backing, independent of reference-cell aliases. A direct exact offset write
removes the writer's pending backing relationships; indirect writes through
local or property references do not. CFG joins conservatively retain possible
sharing. Rebinding and unset reject only alias groups that touch pending backing;
unrelated reference groups can still change. Access by reference to an array
owner with pending backing remains unsupported. Whole-array value replacement and local unset release independent logical
slots when their alias groups cannot touch pending backing. Copying a
reference-bearing array over another such array remains unsupported. It also rejects
aliased array containers, uncertain alias cardinality at copy, dynamic or
missing reference offsets, nested arrays, and exposure of a reference-bearing
array. When no pending shared backing remains, exact element unset detaches the slot. Mismatched
reference layouts at CFG joins invalidate conservatively. Reference tracking
is bounded to 128 logical array element slots and 1,024 pending backing pairs per state. No diagnostics or
quality gate changes are introduced.

## Bounded nested array values (experimental)

Reference-free nested arrays support literal construction, local value copies,
subarray extraction and exact offset reads and writes through existing array
parents. Updates rebuild the immutable path; contained object identities and
transitive escape information are retained. Compatible nested shapes join
recursively; incompatible children lose their snapshot. Each root is limited
to eight array levels, 128 entries per array and 512 logical tree entries.
Dynamic keys, append, missing intermediate parents, nested unset and nested
reference binding remain unsupported. Mixed nested arrays and tracked flat
reference slots are rejected. No diagnostics or gate changes are enabled.

## Nested reference paths (experimental)

Exact initialized non-array leaves of independent local nested arrays can
be bound to local, certified property and other supported reference slots.
Canonical slot names normalize each path component; root metadata records
paths without embedding references in reusable child snapshots. Direct
leaf writes and indirect writes through aliases use the existing composite
type and points-to facts. The total reference-slot budget is unchanged.
Copies and extraction of reference-bearing trees, subtree replacement,
array-owner discard, nested unset, and dynamic or missing offsets remain
conservative. Copies made before reference creation retain value semantics.

## Recursive reference retirement (experimental)

Exact nested unset and replacement of non-reference paths retire only
reference slots at or below the normalized path. Whole-owner removal or
replacement retires all its logical slots. Remaining aliases retain their
values and identity, and re-creation of a removed path starts with a fresh
slot. Retirement is rejected for groups that can touch pending copy backing.
Nested reference-bearing value copies, mixed flat/nested reference layouts,
array-valued reference cells, uncertain paths and implicit intermediate
array creation remain unsupported.

## Nested reference-bearing value copies (experimental)

A whole-root copy of a nested reference-bearing array is supported when
every tracked leaf belongs to a definitely live reference group (at least
two definite aliases and no extra possible aliases). The copy gets fresh
canonical path slots joined to the same reference groups, while ordinary
leaves remain independent. Backing relations remain pending per reference-bearing parent path until a
direct write proves separation of that parent. While pending, only existing non-array
leaf writes and operations on unrelated alias groups are supported. Alias
retirement, owner or subtree replacement, new reference binding in pending
owners, subarray extraction and return remain unsupported.

## Recursive backing separation (experimental)

Pending backing for nested reference-bearing copies is tracked independently
for each normalized parent path, with the existing shared 1,024-pair budget.
Direct exact leaf writes discharge sharing along that path's ancestors, not
siblings. Indirect writes do not discharge physical sharing. Joins retain
possible sharing from either predecessor. Alias retirement can proceed for
groups whose reference-bearing parent backing has separated; structural
replacement, owner discard and new reference registration still require
all relevant owner backing to be clear. Extraction of reference-bearing
subarrays and implicit parent creation remain unsupported.

## Unified reference layout (experimental)

Each root snapshot now stores one canonical map from logical reference slot
to normalized nonempty path. First-level and nested projections are derived
from this map. Initialized non-array reference leaves can coexist at
different depths, with shared registration, synchronization, retirement and
copy preparation. A nested write separates root backing as well as the
reference-bearing ancestor parents along its path. A root write does not
discharge sibling nested backing. Dynamic paths, array-valued reference
cells, extraction of reference-bearing subarrays and uncertain reference
copies remain unsupported.

## Selective subtree lifecycle (experimental)

Exact structural edits may proceed while other branches of the same owner
retain pending backing. The analyzer computes the difference of canonical
reference layouts and checks every retired slot against the original
pending groups, including cross-owner aliases, before discharging any
backing. Successful writes and removal of existing paths separate only
their ancestor backing. Unsetting an absent leaf is not used as evidence
of separation. Whole-owner retirement and new reference registration
retain their conservative owner-wide guards.

## Reference-aware subarray extraction (experimental)

An exact subarray assignment projects the selected subtree's canonical paths
and rebinds definitely live reference leaves to fresh destination slots.
Untracked sibling subtrees can be copied independently. Cross-depth backing
relations are conservatively pinned within the existing pair budget; direct
writes do not discharge these pins. Alias retirement and further whole-root
copies of pinned owners remain unsupported. Reference-bearing extraction
from an owner with existing pending backing, self-extraction, uncertain
or lone reference groups, and embedding reference-bearing subtrees remain
unsupported. The public backing query conservatively reports possible
sharing between pinned owners.

## Cross-path backing resolution (experimental)

Subarray extraction now records pairs of canonical physical parent backing
identities (owner plus normalized parent path), independent of reference
cell identities. Exact direct writes separate the root and ancestor
backing on the written side, including cross-depth pairs. Other parent
paths, indirect writes and possible sharing on alternate control-flow
paths remain protected. The pair budget and conservative join are
unchanged. Further whole-root copies and reference-bearing extraction
are still restricted until the source's cross-path sharing has cleared.

## Selective reference registration (experimental)

Registration of an initialized scalar or object leaf now checks the
pending backing of its own canonical parent, including root, nested
and cross-depth sharing, instead of rejecting all references in an
owner with any pending backing. The same predicate identifies pending
reference slots. Existing group guards still reject reference binding
that touches another pending alias group. Registration itself does not
discharge backing facts; this is deliberately conservative. Unknown
paths, array-valued cells and aliased owners remain unsupported.

## Reference-aware subarray insertion (experimental)

Exact offset assignments can insert a reference-bearing local array or a
known projected source subarray into a distinct independent local owner.
The destination path is installed with value-only cells, old descendant
slots are retired using the existing lifecycle guards, and definitely
live source reference groups are bound to rebased destination slots.
Cross-path physical parent sharing is recorded separately and discharged
by direct writes. Both owners must have no tracked pending backing before
insertion. Array-valued reference cells, self-insertion, implicit
intermediate creation, uncertain or lone source references, and embedding
reference-bearing values in array literals remain unsupported. Source
liveness is checked after retirement to reject groups that lost their last
external alias during replacement.

## Unified physical backing domain (experimental)

Root, nested and cross-path sharing now use one immutable may/must
relation over canonical parent identities. Same-path copies propagate
all possible neighbors, including backing shared through an extraction
or insertion. Direct writes detach the appropriate ancestor identities;
joins retain possible pairs from either predecessor. The shared
1,024-pair budget is unchanged. Whole-root copies of owners with
cross-path sharing are supported subject to the existing live-reference
and independent-target guards. Insertion and extraction still require
independent owners without pending backing; new shapes and implicit
intermediate creation remain conservative.

## Reference-aware array literals (experimental)

Local assignments of bounded literals may embed known reference-bearing
local arrays and exact projected subarrays, including repeated operands
and recursively nested literals. The planner builds a value-only tree
and a list of deferred copies. All source owners are validated before
binding; destination slots are installed before any physical sharing
edges are published so repeated operands preserve one reference group
and distinct parent identities. Existing key, depth and cell limits
remain in force. Duplicate keys in the reference-aware fallback,
unpacking, explicit by-reference items, effectful operands, pending
source backing, self-embedding and overwriting reference-bearing
destination owners remain unsupported.

## Explicit reference array literals (experimental)

Opt-in reference analysis supports explicit by-reference items of fresh
local literals, including nested and repeated references to initialized
non-array locals, exact array elements and policy-certified properties.
The planner records operand ASTs and placeholder cells; the transfer
resolves sources before assigning the destination and binds canonical
leaf slots afterwards. Fresh literal construction introduces no
physical backing copy edges. Unknown or array-valued sources, pending
reference groups, self-reference, duplicate keys, and literals mixing
explicit reference items with reference-bearing subtree copies are
conservatively rejected. Existing depth, size and policy constraints
remain unchanged.

## Reference-aware array unpacking (experimental)

Fresh local literals can unpack known independent arrays or exact
subarrays with established iteration order. Numeric keys are appended
according to PHP's next-index rule; string keys retain their names
and later entries replace earlier values and deferred references.
Definitely live flat reference cells are bound without a physical
root-copy edge, while nested reference-bearing children retain their
rebased backing edges. Lone flat references are copied by value.
Joins with different iteration orders retain exact offset facts but
reject subsequent unpacking. Unknown order, pending source backing,
self-unpacking, explicit by-reference items mixed with unpacking,
inline spread operands and nested spread expressions remain unsupported.

## Mixed reference literal evaluation (experimental)

Fresh local literals can combine explicit references, embedded known
reference-bearing arrays and ordered spread operands. The planner retains
surviving explicit operands and projected copies; the transfer resolves
explicit sources before destination installation, binds logical cells,
and publishes physical backing only after binding. To keep deferred
evaluation sound, mixed offset references require an already registered,
definitely live group with no additional possible aliases; creating new
offset references in a literal with copied arrays is conservatively
rejected. Overwriting an earlier explicit item during spread is rejected
rather than discarding a possible reference-creation effect. Existing
owner, key, order, depth and budget guards remain in force. Nested spread
and effectful operands are not supported.

## Bounded array shape analysis (experimental)

Known array snapshots are closed shapes with required, optional and absent
keys. Control-flow joins retain the union of possible keys, join values
conditional on presence, and mark keys optional when absent on either
incoming path. Exact reads and reference registration still require
definite presence. Exact writes promote optional keys to required; unset
removes keys. Nested snapshots preserve shape information recursively.
Optional cells count towards the existing size/depth budget and contained
object escape facts. Iteration order is not inferred for optional shapes.
Different reference layouts still invalidate; optional reference cells,
dynamic keys and open shapes remain unsupported.

Presence refinement is available for single exact `isset()` and `empty()`
checks, their direct negation, and certified native `array_key_exists()`.
Known required array parents are supported for nested paths. Positive
presence checks promote optional cells without changing backing or iteration
order; negative checks preserve the distinction between absence and null.
The type domain cannot distinguish every truthy scalar from every falsy
scalar, so broad categories remain conservative. Reference-bearing or
aliased owners are not narrowed; dynamic offsets, multi-operand `isset`,
unknown parents and uncertified function calls remain unsupported.


## Bounded dynamic array keys (experimental)

Independent locals assigned supported literal integer or string keys (or copied
from such locals) retain up to eight normalized key candidates through joins.
A singleton resolves as an exact offset, including known nested paths, literal
keys and presence guards. A finite flat read requires every candidate to be
present; a finite flat write joins independent reference-free alternatives.
Reference binding discards key facts; unknown assignments, unsupported literals,
ambiguous nested paths and unbounded keys are conservative. No arbitrary source
expressions are evaluated. Numeric strings use native PHP array-key normalization.

## Bounded open array shapes (experimental)

An unknown flat offset write is supported for a proven integer or string local
key and a known independent reference-free array. Integer-only tails cannot
collide with non-numeric string keys; string keys may normalize to integers.
Existing required keys remain required, matching values are weakly joined, and
additional keys are optional with independent integer and string tail cells.
Exact writes override the matching summary; exact removal and negative guards
retain bounded exclusions. Joins combine each normalized key category separately
and consult both input shapes when merging explicit cells. Each tail counts
against the tree-cell budget. Open shapes cannot establish
iteration order, and unknown reads, ambiguous references, unknown nested writes
and array-valued unknown writes remain unsupported. Tail objects participate in
escape analysis.

## Sequential literal effects (experimental)

The heap transfer evaluates supported effectful literals into a pair of a fresh
snapshot and a successor state. Independent plain local assignments are allowed
without an ordering promise. If a written local occurs more than once in the
literal, a caller must supply a deterministic `literalOrderProof` for the
selected runtime. The PHP language does not promise a general operand evaluation
order (https://www.php.net/manual/en/language.operators.precedence.php).
Effectful literals accept exact literal keys, bounded nested literals, plain
independent local assignments and ordered reference-free unpacking. Effects of
overwritten items survive; the outer assignment commits last. Unknown calls,
compound assignments, alias writes, effectful dynamic keys and mixed reference
literals remain conservative. Existing pure reference/unpack planners are kept.

## Declared property resolution (experimental)

`DeclaredPropertyResolver::fromGlobalBlock()` accepts a closed, compiler-valid
set of unconditional global class declarations supplied by the caller; no
namespace imports, external parents, trait composition or promoted properties
are inferred. Supply the resolver as `HeapTransferPolicy::declaredProperties`
(named constructor argument). It replaces per-access property proof callbacks
rather than falling back to them on a rejected access. Canonical declaring
class identity and case-sensitive property names are preserved across known
inheritance. Public ordinary non-static storage is eligible; writes reject
readonly/asymmetric restrictions and any possible scalar coercion. Supported
simple and nullable scalar types are checked against abstract value types.
Reads require a tracked heap fact on every incoming path. Defaults and
constructors are not evaluated; allocation and ambient-effect proofs remain
required. Typed references, hooks, magic accessors, private/protected storage,
unknown ancestors, dynamic properties and unresolved nominal types are denied.

## Certified function effect summaries (experimental)

`HeapTransferPolicy::functionSummaryProof` supplies a complete, deterministic
summary for a resolved direct function call. The caller certifies the actual
signature, absence of coercion and unlisted effects, and that reference writes
are unconditional on normal return without retaining the reference. Summaries
accept positional local/literal arguments of proven compatible types; scalar
returns, pre-call by-value argument projections, independent scalar reference
writes and argument escape effects are supported. The normal successor retains
unrelated facts. Possible exceptional successors invalidate; an explicit
nonthrowing certificate can prune the exceptional edge of a supported call.
No automatic inference from function bodies, name-only assumptions, global
writes, variadic/named arguments, callbacks or arbitrary nested expressions.

## Nominal type resolution (experimental)

`NominalTypeIndex::fromBlock()` indexes compiler-valid unconditional class and
interface declarations in global or namespace sections, including ordinary and
grouped class imports. Unknown parents, unknown declarations, cycles and
exhausted budgets produce an indeterminate subtype result instead of a negative
proof. `NominalTypeResolver` checks every possible disjoint runtime category and
exact object class against nullable, union, intersection and DNF constraints;
`self`, `parent` and explicitly certified late-static context are resolved
lexically. No coercion or enumeration of unknown subclasses is assumed.
`DeclaredPropertyResolver::fromIndex()` uses the index for inherited storage
and nominal property write constraints. The initial index accepts class and
interface declarations, imports, no-ops and `declare` without a body only; enums, traits, conditional declarations, functions and
external package discovery remain unsupported. Iterable object and callable
constraints are not proved. The existing global property factory is unchanged.

## Method dispatch resolution (experimental)

`MethodDispatchResolver` resolves direct named instance calls on up to 16 exact
receiver classes using the nominal index. The result preserves every receiver's
selected implementation and called class; shared implementations are distinguishable
from unique late-static contexts. Lexically scoped private dispatch and proved
protected relationships are supported. `finalInstance()` accepts a caller-certified
nominal class bound and proves a final public instance method without enumerating
subclasses. Static calls resolve imported class names, `self`, `parent` and `static`,
with forwarding called-class context kept separately. Unresolved receiver alternatives,
traits, magic fallback, null-safe/dynamic calls, unknown ancestors, abstract methods
and mismatched instance/static invocation modes are rejected. This is a target
resolution API, not a proof of argument binding, effects, or safe execution;
heap transfers and NoDiscard are unchanged.

## Contextual property visibility (experimental)

`DeclaredPropertyResolver::fromIndex($index, $scope)` accepts a caller-certified
lexical class scope (null means global). A known private declaration in an
ancestor lexical scope wins over a same-named child declaration on that object;
private slots retain distinct declaring-class identities. Protected access
requires a proved hierarchy relationship. Read and set visibility are checked
separately; references require write access and remain limited to untyped
ordinary storage. Existing initialization and allocation proofs still apply.
Unknown scopes are rejected. Readonly writes, property hooks, traits, magic
access, dynamic properties, promoted storage and typed references remain
conservative. No inference of lexical scope from executable method bodies or
special handling of `$this` is added by this API.

## Automatic function effect inference (experimental)

`InferredFunctionIndex::fromGlobalBlock()` infers bounded summaries from
compiler-valid unconditional global function declarations. The caller certifies
that these declarations are loaded and that ambient/destructor effects are
absent. Supply `HeapTransferPolicy(inferredFunctions: $index)` to resolve
explicitly fully-qualified calls without per-call proof callbacks. Inference
supports straight-line simple local assignments, scalar literals, by-value
argument projections, unconditional scalar reference replacements and implicit
or explicit returns with compatible builtin/nullable/union signatures. It
rejects coercion, unknown locals, unresolved calls, branches, loops, global or
property writes, reference returns, optional/variadic arguments and nominal
signature constraints. The existing call evaluator checks actual argument types,
arity and alias safety. Inferred summaries certify nonthrowing completion only
within these preconditions; external callbacks are not used as fallback when
an inferred index is configured.

## Inferred method effects (experimental)

`HeapTransferPolicy(inferredMethods: new InferredMethodEffects($index, $context))`
combines nominal dispatch with straight-line symbolic body inference. The caller
certifies loaded declarations, lexical context and absence of ambient/destructor
effects. Direct local instance receivers and named static calls are supported.
Every possible implementation must have an inferred summary and accept the
actual arguments. Each alternative is evaluated from the original state; normal
successors and returned cells are joined, key facts retained only when equal.
An unsupported target invalidates the transfer, not just that alternative.
Methods using `$this`, receiver or static storage, nested calls, generators and
other unsupported expressions are not summarized. No method-body property
writes or implicit receiver escape are inferred yet. This does not enable
NoDiscard diagnostics automatically.

## Receiver-aware method effects (experimental)

For an exact local receiver in a unique unescaped object region, method
inference also interprets bounded straight-line writes to ordinary `$this`
properties and returns of `$this`, known scalar properties or scalar arguments.
Scalar by-value positional arguments are captured before execution. The
selected method's declaring class supplies lexical property visibility and
nominal return constraints (including `self` and `static`). Writes require
noncoercive types and reject reference-backed slots. Returning `$this` preserves
its points-to identity. No partial state is published when any operation or
return is unsupported. Receiver-dependent polymorphic calls, nested calls,
readonly initialization, hooks, typed references, non-scalar parameters and
property values remain conservative. Ambient/destructor and loaded-declaration
certification are still required.

## Transitive function effects (experimental)

The inferred global function index now propagates summaries synchronously from
an empty set for at most 16 rounds (256 declarations). Direct fully-qualified
calls in statements, local assignments and returns compose previously proved
nonthrowing summaries. Positional simple operands are captured before effects;
scalar reference replacements are propagated to local slots, and by-value
return projections preserve caller argument identity. Duplicate operands
involving reference writes, incompatible types, escapes, nested argument
calls, missing targets and reachable recursion remain unsupported. Unresolved
functions never become proof seeds and do not poison independent functions.
Method-to-method and receiver-dependent transitive inference remain separate
future work.

## Conditional control-flow effect inference (experimental)

The automatic inference retains the linear fast path and uses the existing
statement CFG for bounded `if`/`elseif`/`else` bodies. Each feasible abstract
path has a separate symbolic frame; all normal returns must satisfy the
signature. Scalar returns and compatible reference effects join across paths;
identical argument projections retain identity. An unchanged scalar reference
path contributes its accepted input type to the final value bound (no concrete
write is asserted). Known true/false/null conditions can prune dead branches.
Unknown conditions, unsupported reachable effects, uninitialized locals,
missing declared returns, incompatible non-scalar projections, cycles and
exhausted work budgets reject the entire summary. Loops, try/catch, switch,
non-scalar conditions and receiver-dependent CFG effects remain unsupported.

## Transitive receiver method effects (experimental)

Receiver-aware straight-line transfers now compose direct `$this` method
calls, including lexical private helpers, inherited/overridden methods and
internal fluent chains proved to return the same receiver. Scalar positional
arguments are captured in the caller frame before callee effects; each callee
gets its own lexical property scope. A direct static leaf call can use a
nonthrowing receiver-independent inferred summary, with `self`, `parent` and
`static` resolved in the caller's context. The entire transfer fails if any
nested effect is unproved. Active method cycles, more than 16 active methods
or 256 shared interpretation steps, foreign receivers, reference parameters,
non-scalar argument cells and unsupported control flow remain conservative.
External fluent chains and transitive static-to-static calls are not included.

## Interprocedural call graph (experimental)

`CallGraphBuilder::build($functions, $nominal, $receiverProof)` indexes global
function declarations and concrete method bodies from the nominal index. It
records explicit syntactic call sites, exhaustive known target identities or
unresolved sites, reverse dependencies and strongly connected components.
Named static calls use lexical class context; instance receivers require a
final-class `$this` or a caller-certified exhaustive abstract receiver type.
Unknown targets, nested callable scopes, constructors, eval and include are
marked unresolved. Implicit runtime callbacks and reachability are not proved.
Known SCCs are not proof that no additional cycles exist. The graph is bounded
by 256 callables, 8192 AST visits and 1024 sites; exhaustion rejects the graph.
Global summary propagation now retries only callers of newly inferred summaries
when the graph is available, preserving synchronous 16-round semantics. A graph
budget failure falls back to the original bounded full scan.

## Predicate-based type refinement (experimental)

`PredicateRefiner` is shared by local type and heap transfers. It supports
strict null/boolean comparisons, direct fully-qualified native category
predicates, negation and short-circuit conjunction/disjunction. Native identity
requires ordinary enabled PHP builtins; unqualified calls and unsupported
expressions quarantine facts. Configure `NominalPredicateRefinement` with a
certified nominal index and lexical class-name context to narrow exact receiver
alternatives on `instanceof`. Unknown hierarchy relations remain possible on
both edges, and unrestricted object types never become exact classes. Boolean
nesting is bounded to eight levels. Function-body symbolic predicate refinement,
relative class names, arbitrary literal-value comparisons and automatic lexical
context remain separate work.

## Receiver-aware conditional control flow (experimental)

Receiver method execution now uses the existing acyclic conditional CFG for
`if`/`elseif`/`else` bodies, with separate immutable heap states per path.
Scalar parameter and initialized ordinary scalar property conditions, including
one logical negation, are checked for feasibility. Normal returns join heap and
returned cells, preserving a shared receiver identity. Conditional writes retain
unchanged paths; a read or return must be proved on every reachable path.
Nested method transfers share the original 256-step budget and 16-call depth;
at most 64 pending paths are allowed. Unsupported reachable expressions,
missing returns, unknown property reads, loops and other unsupported structured
control flow reject the complete transfer. No branch-local predicate narrowing
or receiver-dependent polymorphic dispatch is inferred by this extension.

Receiver CFG paths additionally carry independent scalar parameter frames.
Qualified native predicates, strict boolean/null comparisons and short-circuit
logic refine those frames without modifying caller locals. Repeated guards
retain their correlation along a path. Direct property truth tests retain the
previous behavior; compound property predicates remain conservative.

## Automatic lexical context resolution (experimental)

`LexicalContextIndex::fromBlock()` extracts source-ordered namespace/import
contexts and unconditional named functions, classes, interfaces and methods.
Class and function aliases are case-insensitive; constant imports preserve
case. Qualified names use class/namespace aliases; unqualified function and
constant names retain ordered namespace/global fallback candidates. Scope
annotations use original AST node identity. Named method scopes are extracted;
late-static class is exact only for a final class. Closures, anonymous classes,
traits, enums and conditional/nested declarations are not annotated or indexed.
`CallGraphBuilder::fromUnit()` consumes the lexical index and nominal declarations
without manually supplying function identities or class scope. Ambiguous fallback
calls remain unresolved. Existing explicit-context APIs retain their behavior.
Bounds: 8192 annotated nodes, depth 64, 256 callables and 256 nominal declarations,
256 imports per section. Runtime declaration loading, dynamic rebinding and
receiver-value proofs are still independent obligations.

## Automatic receiver type inference (experimental)

Opt in with `CallGraphBuilder::fromUnit($unit, inferReceivers: true)` to infer
receiver alternatives from converged heap-flow states without per-site proof
callbacks. This requires the same certified loaded declarations, enabled native
predicates and absence of hidden ambient/destructor/rebinding effects as the
heap domain. An explicit receiver callback takes precedence. Ordinary local
copies, conditional joins, nominal predicates, known heap reads and supported
method return projections can contribute exact receiver facts. Allocation
proofs are limited to named constructor-free and destructor-free known class
lineages with ordinary properties without explicit defaults, no traits or
unsupported members. Required non-reference final-class parameters can seed exact types, but open
class bounds never imply exact runtime identity. Optional, variadic and
reference parameters are not inferred; an implicit nullable default must not
be mistaken for a non-null parameter. Unknown effects quarantine
subsequent facts; only direct local-receiver calls with simple operands are
annotated. Points-to facts are retained separately, not used to invent exact
classes. Per callable: 256 CFG vertices, 2048 solver steps, 16 parameters and
16 exact receiver alternatives. Unsupported bodies and exhausted budgets
produce no inferred facts. Unresolved sites remain visible in the call graph.

## Interprocedural predicate specialization (experimental)

`InferredFunctionIndex::fromGlobalBlock($block, specialize: true)` enables
per-call specialization for compatible scalar by-value positional arguments.
Entry contracts use the actual argument type; branch-local facts are refined
by the shared predicate domain (strict null/boolean comparisons, explicitly
qualified native category checks and bounded short-circuit logic). Specialized
calls can compose other specialized global functions with a shared 32-attempt,
16-active-call budget. Unknown conditions and reachable unproved effects reject
the specialized summary. A previously certified generic summary is a safe
fallback; reference parameters, non-scalar operands and incompatible types
never gain precision from this option. The default generic behavior is unchanged.
Nominal predicates, method specialization and caller postcondition refinement
are not yet included. Native predicates must be enabled and unmodified.

## Polymorphic receiver effects and method specialization (experimental)

Receiver-dependent dispatch now explores a bounded Cartesian product of exact
class and finite allocation-region alternatives (at most 32). Each alternative
uses an independent restricted state and the results join; any unproved target
rejects the entire transfer. This intentionally loses class/region correlations
rather than inventing them. Independent receiver locals, unescaped singleton
object regions and ordinary properties remain mandatory. Enable scalar
receiver-independent method specialization with `InferredMethodEffects(index:
$index, specialize: true)`; generic summaries remain the conservative fallback.

`InferredFunctionIndex::fromUnit($unit, specialize: true)` also uses lexical
function identities for imported aliases, qualified names and namespace-relative
calls. Unqualified namespace/global fallback stays unresolved. Calls outside
the original indexed AST must be explicitly fully qualified. Generic lexical
propagation keeps the bounded synchronous scan until a lexical graph schedule
is available.

Constructor effect inference is enabled via `ReceiverConstructorEffects` in the
heap policy (also used by automatic receiver discovery). Public named ordinary
constructors with scalar positional value parameters can initialize fresh
receiver properties using the restricted receiver interpreter. Arguments are
captured before allocation/assignment. Unknown effects, reference parameters,
promotion, defaults, inaccessible constructors, destructors, repeated allocation
regions and unsupported bodies fail closed. No constructor runs in PHP itself.

Two-sided predicate postconditions are inferred for single-return wrappers of
explicit native type predicates with one required mixed by-value parameter.
When the wrapper appears directly in a caller condition, the true and false
edges narrow its initialized tracked local operand. Reference/typed parameters,
unknown effects, ambiguous identity, untracked locals and stored predicate
results are not certified. General relational postconditions are not modeled.

For certified PHP 8.5 units, `NoDiscardRules::checkFlow($unit, $bag)` is an
explicit second pass after the existing NoDiscard checks. It uses inferred call
graph targets and warns only for directly discarded calls when every resolved
target has a valid NoDiscard annotation. It skips unknown/mixed targets,
first-class callable creation, consumed returns and nullsafe calls, and avoids
duplicating legacy warnings at the same span. It does not change default parser
cost or infer NoDiscard from purity. It is limited to named callable bodies.
