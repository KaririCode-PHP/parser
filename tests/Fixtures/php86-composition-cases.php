<?php

declare(strict_types=1);

return [
    'unused trait' => ['trait T { #[\Override] const X = 1; }', true],
    'trait without inherited constant' => ['trait T { #[\Override] const X = 1; } class C { use T; } C::X;', false],
    'trait matching parent' => ['class P { const X = 1; } trait T { #[\Override] const X = 2; } class C extends P { use T; } C::X;', true],
    'trait matching interface' => ['interface I { const X = 1; } trait T { #[\Override] const X = 2; } class C implements I { use T; } C::X;', true],
    'trait nested in trait' => ['trait T { #[\Override] const X = 1; } trait U { use T; } class C { use U; } C::X;', false],
    'trait nested matching parent' => ['class P { const X = 1; } trait T { #[\Override] const X = 2; } trait U { use T; } class C extends P { use U; } C::X;', true],
    'same class direct trait constant' => ['trait T { const X = 1; } class C { use T; #[\Override] const X = 1; } C::X;', false],
    'inherited trait constant' => ['trait T { const X = 1; } class P { use T; } class C extends P { #[\Override] const X = 2; } C::X;', true],
    'private inherited trait constant' => ['trait T { private const X = 1; } class P { use T; } class C extends P { #[\Override] const X = 2; } C::X;', false],
    'conditional class missing' => ['if (true) { class C { #[\Override] const X = 1; } } C::X;', false],
    'conditional class not executed' => ['if (false) { class C { #[\Override] const X = 1; } }', false],
    'conditional parent matched' => ['if (true) { class P { const X = 1; } class C extends P { #[\Override] const X = 2; } } C::X;', true],
    'anonymous class missing' => ['$c = new class { #[\Override] const X = 1; };', false],
    'anonymous class matching parent' => ['class P { const X = 1; } $c = new class extends P { #[\Override] const X = 2; };', true],
    'anonymous class before a parent' => ['$x = new class {}; class P {} class C extends P { #[\Override] const X = 1; } C::X;', false],
    'trait constant after a declared one' => ['trait T { const A = 1; #[\Override] const B = 2; } class C { use T; const A = 1; } C::B;', false],
    'second interface matching' => ['interface I1 { const X = 1; } interface I2 {} class C implements I1, I2 { #[\Override] const X = 2; } C::X;', true],
];
