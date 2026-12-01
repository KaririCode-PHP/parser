"""Deterministic dense Override workloads; no source execution."""
from pathlib import Path
import sys

root = Path(sys.argv[1])
root.mkdir(parents=True, exist_ok=True)
for n in (16, 32, 64, 128):
    base = '<?php namespace Dense; class Base { ' + ''.join(f'public const C{i} = {i}; ' for i in range(n)) + '} '
    trait = 'trait T { ' + ''.join(f'#[\\Override] public const C{i} = {i}; ' for i in range(n)) + '} '
    parent = 'class ParentClass extends Base { use T; } '
    child = 'class Child extends ParentClass { ' + ''.join(f'#[\\Override] public const C{i} = {i}; ' for i in range(n)) + '}'
    (root / f'composition-{n}.php').write_text(base + trait + parent + child)
    direct = 'class Child extends Base { ' + ''.join(f'#[\\Override] public const C{i} = {i}; ' for i in range(n)) + '}'
    (root / f'direct-{n}.php').write_text(base + direct)
(root / 'unknown.php').write_text('<?php trait T { use Missing; #[\\Override] const X = 1; } class C extends Unknown { use T; }')
(root / 'cycle.php').write_text('<?php trait A { use B; #[\\Override] const X = 1; } trait B { use A; } class C { use A; }')
(root / 'duplicates.php').write_text('<?php trait A { #[\\Override] const X = 1; } trait B { const X = 2; } class C { use A,B; }')
(root / 'private.php').write_text('<?php class A { private const X = 1; } class B extends A { #[\\Override] public const X = 2; }')
(root / 'alias.php').write_text('<?php namespace A { trait T { #[\\Override] const X = 1; } } namespace B { use A\\T as Alias; class C { use Alias; } }')
