"""Runner-only experiment: per-pass bounded memo for repeated method resolution.

Do not change the budgeted path or the original ancestry resolution. Cache
positive and negative results, invalidate on every registration (even a
duplicate). No state shared between ASTs, and no unbounded cache.
"""
from pathlib import Path

def inject(path, signature, needle, call, return_type, method):
    p = Path(path)
    s = p.read_text()
    field = '    private array $classes = [];'
    if s.count(field) != 1 or s.count(signature) != 1 or s.count(needle) != 1:
        raise SystemExit(f'Unexpected source: {path}')
    s = s.replace(field, field + '\n\n    private array $resolutionMemo = [];')
    s = s.replace(signature, signature + '\n        $this->resolutionMemo = [];')
    s = s.replace(needle, needle.replace(call, call.replace(method, 'memoizedMethod', 1)))
    anchor = '    private function ' + method + '('
    if s.count(anchor) != 1:
        raise SystemExit(f'Missing original resolution: {path}')
    if method == 'findMethod':
        helper = '''    private function memoizedMethod(string $class, string $method, ?ResourceBudget $budget): ?array
    {
        if ($budget !== null) {
            return $this->findMethod(class: $class, method: $method, budget: $budget);
        }
        $key = $class . "\\\\0" . $method;
        if (array_key_exists($key, $this->resolutionMemo)) {
            return $this->resolutionMemo[$key];
        }
        $result = $this->findMethod(class: $class, method: $method, budget: null);
        if (count($this->resolutionMemo) < 4096) {
            $this->resolutionMemo[$key] = $result;
        }

        return $result;
    }

'''
    else:
        helper = '''    private function memoizedMethod(string $class, string $member, bool $static, ?ResourceBudget $budget): ?array
    {
        if ($budget !== null) {
            return $this->find(class: $class, member: $member, static: $static, budget: $budget);
        }
        $key = $class . "\\\\0" . $member . "\\\\0" . (int) $static;
        if (array_key_exists($key, $this->resolutionMemo)) {
            return $this->resolutionMemo[$key];
        }
        $result = $this->find(class: $class, member: $member, static: $static, budget: null);
        if (count($this->resolutionMemo) < 4096) {
            $this->resolutionMemo[$key] = $result;
        }

        return $result;
    }

'''
    # PHP double-quoted string must contain the literal escape \0,
    # not a backslash followed by zero.
    helper = helper.replace('\\\\0', '\\0')
    s = s.replace(anchor, helper + anchor)
    p.write_text(s)

inject('src/Semantic/NoDiscardMethodIndex.php',
       'public function register(Decl\\ClassNode $node, NoDiscardScope $scope, ?ResourceBudget $budget): void\n    {',
       '$candidate = $this->findMethod(class: $class, method: strtolower($method), budget: $budget);',
       'findMethod(class: $class, method: strtolower($method), budget: $budget)',
       '?array', 'findMethod')
inject('src/Semantic/PartialMethodSignatures.php',
       'public function register(Decl\\ClassNode $class, NoDiscardScope $scope, ?ResourceBudget $budget): void\n    {',
       'return $this->find(class: $scope->attributeName($name), member: strtolower($member), static: $node->isStatic(), budget: $budget);',
       'find(class: $scope->attributeName($name), member: strtolower($member), static: $node->isStatic(), budget: $budget)',
       '?array', 'find')
