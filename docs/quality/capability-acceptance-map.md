# Capability acceptance map

Spec V4.3.3 — initial audit at `4652de33285b50ed08a01013cd2a30ac557cae9e`.

A capability may be present, restricted/experimental, integrated in the default pipeline, or certified. Presence is not certification. Sources and tests below are representative traceability anchors, not exhaustive method-level coverage. Every P0 obligation remains open until the evidence required by the [ledger](p0-acceptance-ledger.md) is produced on the target revision.

| Domain | Existing source anchors | Representative tests / PRs | Gap and closure evidence |
|---|---|---|---|
| P0-EVIDENCE | README, QD, SPEC-003, ledger, this map | ArfaConformanceTest; PRs #109–113, #122–124 | Reconcile revision-specific counts, link anchors, verify conformance and merge; maintainer records evidence. |
| P0-MUTATION | ConstantExpressionRules, ControlFlowBuilder, HeapFlowState, PhpHeapTransfer, ArraySnapshot, NoDiscardRules, NominalTypeResolver (src/Semantic) | MutationSemanticContractsTest, ControlFlowBoundaryContractsTest, NoDiscardBoundaryContractsTest, NominalResolverBoundaryContractsTest; #79–121 | Independent oracle per reproduced defect, exact mutant IDs/diffs and reviewed equivalence evidence; semantic maintainer. |
| P0-STABILITY | infection.json5; tools/quality/mutation-replay.py, mutation-timeout-benchmark.py; DevKit evidence adapter | test-mutation-replay.py, test-mutation-timeout-benchmark.py; #88, #109–113, #122–124 | Replay and classify missing population and outcome differences, strict manifest, no unexplained residuals; quality maintainer. |
| P0-AST | src/AST, src/Visitor/PrettyPrinter.php; tools/quality/node-kind-census.php | MutationAstContractsTest, PropertyHookSpanCertificationTest, ConstructsOracleTest, RoundTripTest, PrinterSemanticRoundTripTest; #100, #115–118 | Complete census/alternative representations, valid spans, traversal and corpus round-trip; parser maintainer. |
| P0-PHP85 | src/Enum/PhpVersion.php, src/Grammar/PhpGrammar.php, src/Parser/PhpParser.php, src/Semantic/PhpTypeChecker.php | ZendPhpVersionTest, PhpTargetVersionTest, TargetVersionCertificationTest, ParserGrammarCertificationTest, Php85ConstantExpressionTest, Php85PromotionAndNoDiscardTest; #13–16 | Exhaustive scoped feature matrix and versioned positive/negative Zend differential corpus; grammar maintainer. |
| P0-PHP86 | Same grammar and target contracts; Php86 not present at audit | Extend target/version oracle fixtures, not yet implemented | Inventory normative changes before claiming support; PFA and other features; target rejection/acceptance, printer and CI; grammar maintainer. |
| P0-ALGEBRA | AbstractType, TypeEnvironment, LocalAliasRelations, AbstractHeap, PointsToState, EscapeState, ArraySnapshot, HeapFlowState, DataFlowSolver | AbstractDomainAlgebraTest, AbstractMemoryAlgebraTest, CompositeHeapAlgebraTest, OpenArrayShapeAlgebraTest, ArrayShapeCertificationTest; #89–91, #97–98 | Monotonicity, joins, partial joins, reduction, widening/saturation and order-independent fixed points with concrete PHP oracles; semantic maintainer. |
| P0-RESOURCE | src/Lexer/PhpLexer.php, src/Parser/ResourceBudget.php, src/ValueObject/ResourceLimits.php, src/Optimization/AstCache.php; tools/quality/fuzz-isolated.php, streaming-memory.php, semantic-performance.php | ResourceLimitsTest, TerminationBudgetCertificationTest, SemanticTerminationCertificationTest, CacheBoundaryContractsTest, UnicodePositionContractsTest; #3–12, #116–121 | Host isolation and nonpreemptible operations, bounded progress and repeatable measurements; runtime maintainer. |
| P0-RELEASE | .github/workflows/ci.yml, tools/quality/p0-certification.py, QD | ArfaConformanceTest, CodeBlockRegistryTest, test-p0-certification.py | Verified required checks and exact revision certification, upstream registry, independent G3 review and release approval; administrator and independent reviewer. |

Roles describe accountability, not assignments to specific people or claims of review.

## Existing semantic capabilities: integration boundaries

| Capability | Source / test anchors | Current boundary |
|---|---|---|
| Statement control flow | ControlFlowBuilder, DataFlowSolver; ControlFlowGraphTest, ExceptionalControlFlowTest, DataFlowSolverTest | Expression-level evaluation order, goto/labels and complete exceptional flow remain incomplete. |
| Memory and references | HeapFlowState, PhpHeapTransfer, ReferenceCellState, ReferenceSlot; CompositeLocalReferenceTransferTest, PropertyReferenceTransferTest, ReferenceLifecycleContractsTest | Certified ordinary property/array access, bounded aliases, unknown effects invalidate; no general magic/hook or typed-reference proof. |
| Array shapes and COW | ArraySnapshot, ArrayValueState, NestedArrayBacking, PhpArrayValues, PhpArrayUnpacking, PhpReferenceArrayLiteral; ArrayElementReferenceTransferTest, ArrayShapeCertificationTest, OpenArrayShapeAlgebraTest | Bounded shape/key/reference layouts; comprehensive soundness and saturation obligations open. |
| Lexical and nominal resolution | NameBinder, SymbolTable, LexicalContextIndex, NominalTypeResolver, MethodDispatchResolver; LexicalContextIndexTest, TypedSymbolResolutionTest, NominalTypeResolutionTest | Default binder is not a complete project index; conditional declarations, closures, dynamic loading and ambient effects need separate proofs. |
| Interprocedural analysis | CallGraphBuilder, InferredFunctionIndex, ReceiverMethodEffects, PredicateRefiner, SpecializedFunctionEffects; InterproceduralCallGraphTest, AutomaticFunctionEffectsTest, ReceiverMethodEffectsTest, SemanticDispatchOracleTest | Bounded opt-in summaries, exact/certified targets; incomplete recursive, exceptional and cross-file effects. |
| NoDiscard | PhpTypeChecker, NoDiscardRules, NoDiscardFlowRules; NoDiscardInterproceduralFlowTest, NoDiscardNamespaceTest, NoDiscardMethodTest | Conventional checks in injected type checker; flow analysis is explicit and restricted, not automatically enabled. |
| Syntax transformation | src/AST, PrettyPrinter, AST cache; ConstructsOracleTest, PrinterSemanticRoundTripTest | No lossless CST or format-preserving edit contract. IncrementalParser is a textual boundary heuristic. |

Future stable domain IDs, acceptance criteria and dependencies are maintained in the [P0–P2 planning checklist](https://github.com/KaririCode-PHP/parser/blob/planning/parser-evolution-checklist/docs/quality/parser-evolution-checklist.md). Preserve the existing public AST and parser contracts. Do not expand semantic claims merely because a class or regression test exists.
