"""Experimental shared registration pass. Original per-rule lookup and visit
algorithms are unchanged. This is not the production semantic index."""
from pathlib import Path

def edit(path, pairs):
    p = Path(path)
    s = p.read_text()
    for old, new in pairs:
        if s.count(old) != 1:
            raise SystemExit(f'Unexpected source in {path}: {old[:90]}')
        s = s.replace(old, new)
    p.write_text(s)

edit('src/Semantic/NoDiscardRules.php', [
    ('public static function check(Node $ast, DiagnosticBag $bag, ?ResourceBudget $budget): void',
     'public static function check(Node $ast, DiagnosticBag $bag, ?ResourceBudget $budget, ?NoDiscardIndex $prebuilt = null): void'),
    ('''        $index = new NoDiscardIndex();

        foreach (self::sections(ast: $ast, budget: $budget) as [$namespace, $nodes]) {
            self::indexSection(nodes: $nodes, scope: new NoDiscardScope($namespace), index: $index, budget: $budget);
        }''',
     '''        $index = $prebuilt ?? new NoDiscardIndex();
        if ($prebuilt === null) {
            foreach (self::sections(ast: $ast, budget: $budget) as [$namespace, $nodes]) {
                self::indexSection(nodes: $nodes, scope: new NoDiscardScope($namespace), index: $index, budget: $budget);
            }
        }'''),
])
edit('src/Semantic/PartialSignatureRules.php', [
    ('public static function check(Node $ast, DiagnosticBag $bag, ?ResourceBudget $budget): void',
     'public static function check(Node $ast, DiagnosticBag $bag, ?ResourceBudget $budget, ?array $prebuilt = null): void'),
    ('''        $index = [];
        $methods = new PartialMethodSignatures();
        foreach (self::scopedNodes($ast, $budget) as [$node, $scope]) {
            if ($node instanceof Decl\\FunctionNode) {
                $name = $scope->declaredFunction($node->name());
                $index[$name] = array_key_exists($name, $index) ? null : $node;
            } elseif ($node instanceof Decl\\ClassNode) {
                $methods->register(class: $node, scope: $scope, budget: $budget);
            }
        }''',
     '''        if ($prebuilt !== null) {
            [$index, $methods] = $prebuilt;
        } else {
            $index = [];
            $methods = new PartialMethodSignatures();
            foreach (self::scopedNodes($ast, $budget) as [$node, $scope]) {
                if ($node instanceof Decl\\FunctionNode) {
                    $name = $scope->declaredFunction($node->name());
                    $index[$name] = array_key_exists($name, $index) ? null : $node;
                } elseif ($node instanceof Decl\\ClassNode) {
                    $methods->register(class: $node, scope: $scope, budget: $budget);
                }
            }
        }'''),
])
edit('src/Semantic/PhpTypeChecker.php', [
    ('''        if ($context->targetVersion === PhpVersion::Php86 && ($features & self::PARTIAL_APPLICATION) !== 0) {
            PartialSignatureRules::check(ast: $ast, bag: $bag, budget: $context->budget);
        }
        if ($context->targetVersion !== PhpVersion::Php84) {
            NoDiscardRules::check(ast: $ast, bag: $bag, budget: $context->budget);
        }''',
     '''        $shared = null;
        if ($context->targetVersion === PhpVersion::Php86 && ($features & self::PARTIAL_APPLICATION) !== 0) {
            if ($context->budget === null) {
                $shared = SharedCallableDeclarations::build($ast);
            }
            PartialSignatureRules::check(ast: $ast, bag: $bag, budget: $context->budget, prebuilt: $shared === null ? null : [$shared->functions, $shared->methods]);
        }
        if ($context->targetVersion !== PhpVersion::Php84) {
            NoDiscardRules::check(ast: $ast, bag: $bag, budget: $context->budget, prebuilt: $shared?->noDiscard);
        }'''),
])
