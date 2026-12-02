"""Generate fused unbudgeted PHP84 compatibility traversal from original rules."""
from pathlib import Path
import sys
root=Path(sys.argv[1])
p=root/"src/Parser/PhpParser.php"
a=(root/"src/Parser/Php84CompatibilityRules.php").read_text()
b=(root/"src/Parser/Php85CompatibilityRules.php").read_text()
start=a.index("    private static function feature(")
end=a.index("    private static function report(",start)
helpers=a[start:end]
# Preserve initializer recursion, including its original early return for closures.
assert helpers.count("self::report(")==3
assert helpers.count("self::checkInitializer(")==1
header=a[:a.index("/**\n * Rejects")]
assert "use KaririCode\\Parser\\AST\\Decl;" in header
fused=header+r"""/**
 * Research-only fused traversal. PHP84 diagnostics are emitted immediately;
 * PHP85 diagnostics are deferred in original preorder until PHP84 completes.
 */
final class InternalFusedCompatibility
{
    public static function check(Node $node, DiagnosticBag $bag): void
    {
        $bag->clearCascade();
        $pending = [];
        self::walk($node, $bag, $pending);
        $bag->clearCascade();
        foreach ($pending as [$subject, $feature]) {
            $bag->error(
                code: DiagnosticCode::UNSUPPORTED_LANGUAGE_FEATURE,
                pass: PassKind::Parse,
                message: $feature . ' requires PHP 8.6',
                span: $subject->span(),
            );
        }
    }

    /** @param list<array{Node, string}> $pending */
    private static function walk(Node $node, DiagnosticBag $bag, array &$pending): void
    {
        $feature = self::feature($node);
        if ($feature !== null) {
            self::report(node: $node, bag: $bag, feature: $feature);
        }
        foreach (self::initializers($node) as $initializer) {
            if ($initializer !== null) {
                self::checkInitializer(node: $initializer, bag: $bag, budget: null);
            }
        }
"""
# Keep all PHP85 rules in their original order, before child traversal.
begin=b.index("        if ($node instanceof PartialApplicationNode)")
end=b.index("        foreach ($node->children()",begin)
local=b[begin:end]
for name in ["PartialApplicationNode","VariadicPlaceholderNode"]:
    local=local.replace("instanceof "+name,"instanceof Expr\\"+name)
for name in ["PropertyNode","ClassNode"]:
    local=local.replace("instanceof "+name,"instanceof Decl\\"+name)
import re
local,n=re.subn(r"self::report\(node: \$node, bag: \$bag, feature: ('[^']+')\);",r"$pending[] = [$node, \1];",local)
assert n==3
old="            self::checkReadonlyClass($node, $bag);"
assert local.count(old)==1
local=local.replace(old,r"""            foreach ($node->members() as $member) {
                if ($member instanceof Decl\PropertyNode && !$member->isReadonly() && $member->default_() !== null) {
                    $pending[] = [$member, 'Readonly class property default'];
                }
            }""")
fused+=local+r"""        foreach ($node->children() as $child) {
            self::walk($child, $bag, $pending);
        }
    }

"""+helpers+a[a.index("    private static function report("):]
# Only select for clean unbudgeted trees. Bound deferred diagnostics via
# original capacity: once 201 events occur, abandon speculative fusion and
# replay original passes from a fresh bag (no writes to real bag yet).
# For this prototype, instead use original traversal for nonempty bag;
# bound eligible source bytes and defer no more than 201 events. Since
# all emitted errors are primary after clearCascade, extra events cannot
# affect observable diagnostic state once the cap is exceeded.
fused=fused.replace("$pending[] = [", "if (count($pending) < 201) $pending[] = [")
# Generated code is ephemeral; no committed public API change.
target=root/"src/Parser/InternalFusedCompatibility.php"
assert not target.exists()
target.write_text(fused)
s=p.read_text()
start=s.index("            if ($config->targetVersion === PhpVersion::Php84)")
end=s.index("            $timings = $this->runSemantic",start)
old=s[start:end]
assert "Php84CompatibilityRules::check" in old and "Php85CompatibilityRules::check" in old
new=r"""            if ($budget === null && $config->targetVersion === PhpVersion::Php84
                && $this->bag->isEmpty()) {
                InternalFusedCompatibility::check($ast, $this->bag);
            } else {
"""+ "".join("    "+line if line.strip() else line for line in old.splitlines(keepends=True))+"            }\n\n"
p.write_text(s[:start]+new+s[end:])
