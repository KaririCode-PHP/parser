"""Runner-only experiment: use existing type-check traversal to gate absent-feature passes.

The original passes remain unchanged and their relative order is preserved.
Resource-budgeted calls execute every original pass, with no early skipping.
"""
from pathlib import Path
p = Path('src/Semantic/PhpTypeChecker.php')
s = p.read_text()
changes = [
    ('        $this->visit(node: $ast, bag: $bag, context: [false, false], budget: $context->budget);\n        OverrideConstantRules::check(ast: $ast, bag: $bag, context: $context);\n        if ($context->targetVersion === PhpVersion::Php86) {',
     '''        // 1 = possible Override constant, 2 = partial application.
        // Budgeted path never elides a pass or its checkpoints.
        $features = $context->budget === null ? 0 : 3;
        $this->visit(node: $ast, bag: $bag, context: [false, false], budget: $context->budget, features: $features);
        if (($features & 1) !== 0) {
            OverrideConstantRules::check(ast: $ast, bag: $bag, context: $context);
        }
        if ($context->targetVersion === PhpVersion::Php86 && ($features & 2) !== 0) {'''),
    ('private function visit(Node $node, DiagnosticBag $bag, array $context, ?ResourceBudget $budget): void',
     'private function visit(Node $node, DiagnosticBag $bag, array $context, ?ResourceBudget $budget, int &$features): void'),
    ('        [$inInterface, $inHook] = $context;',
     r'''        if (($features & 1) === 0
            && ($node instanceof \KaririCode\Parser\AST\Decl\ClassConstantNode || $node instanceof \KaririCode\Parser\AST\Decl\EnumCaseNode)
            && $node->attributeGroups() !== []) {
            $features |= 1;
        }
        if (($features & 2) === 0 && $node instanceof \KaririCode\Parser\AST\Expr\PartialApplicationNode) {
            $features |= 2;
        }
        [$inInterface, $inHook] = $context;'''),
    ('$this->visit(node: $child, bag: $bag, context: [$childInInterface, $childInHook], budget: $budget);',
     '$this->visit(node: $child, bag: $bag, context: [$childInInterface, $childInHook], budget: $budget, features: $features);'),
]
for old, new in changes:
    if s.count(old) != 1:
        raise SystemExit('Unexpected typechecker source')
    s = s.replace(old, new)
p.write_text(s)
