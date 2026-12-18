<?php

declare(strict_types=1);

// Gate: per-file node counts equal nikic/php-parser for 60+ categories,
// and interpolated-string parts (decoded literals + expression kinds)
// equal nikic's InterpolatedString / ShellExec parts, string by string.
// Usage: php tools/quality/differential.php [root]

require __DIR__ . '/bootstrap.php';

use KaririCode\Parser\Core\AST\Expr\{BinaryNode, InterpolatedStringNode, LiteralNode, UnaryNode};
use KaririCode\Parser\Core\AST\Node as K;
use KaririCode\Parser\Enum\TokenKind;
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\ValueObject\ParseConfig;
use PhpParser\Node;
use PhpParser\NodeFinder;

$nikicMap = ['Stmt_Class' => 'Class','Stmt_Interface' => 'Interface','Stmt_Trait' => 'Trait','Stmt_Enum' => 'Enum','Stmt_EnumCase' => 'EnumCase',
    'Stmt_Function' => 'Function','Stmt_ClassMethod' => 'Method','PropertyItem' => 'Property','Const' => 'Const','Param' => 'Param','PropertyHook' => 'PropertyHook',
    'Expr_Closure' => 'Closure','Expr_ArrowFunction' => 'ArrowFunction','Expr_Match' => 'Match','Expr_New' => 'New','Expr_MethodCall' => 'MethodCall',
    'Expr_NullsafeMethodCall' => 'MethodCall','Expr_StaticCall' => 'StaticCall','Expr_FuncCall' => 'FuncCall','Stmt_If' => 'If','Stmt_ElseIf' => 'If',
    'Stmt_Foreach' => 'Foreach','Stmt_For' => 'For','Stmt_While' => 'While','Stmt_Do' => 'DoWhile','Stmt_Switch' => 'Switch','Stmt_Case' => 'Case',
    'Stmt_TryCatch' => 'Try','Stmt_Catch' => 'Catch','Stmt_Return' => 'Return','Stmt_Echo' => 'Echo','AttributeGroup' => 'AttrGroup','Attribute' => 'Attr',
    'Expr_Assign' => 'Assign','Expr_AssignRef' => 'Assign','Expr_Ternary' => 'Ternary','Expr_BinaryOp_Coalesce' => 'Coalesce','Expr_Instanceof' => 'Instanceof',
    'Expr_Yield' => 'Yield','Expr_YieldFrom' => 'Yield','Expr_Isset' => 'Isset','Expr_Empty' => 'Empty','Expr_Exit' => 'Exit','Expr_Print' => 'Print',
    'Expr_Include' => 'Include','Expr_Clone' => 'Clone','UseItem' => 'Use','Stmt_Namespace' => 'Namespace','Stmt_TraitUse' => 'TraitUse',
    'Stmt_Global' => 'Global','Stmt_Static' => 'StaticVar','StaticVar' => 'StaticVarItem','Stmt_Unset' => 'Unset','Stmt_InlineHTML' => 'InlineHtml','Expr_Array' => 'Array','Expr_List' => 'Array',
    'Expr_PropertyFetch' => 'PropFetch','Expr_NullsafePropertyFetch' => 'PropFetch','Expr_ArrayDimFetch' => 'Dim','Expr_ClassConstFetch' => 'ClassConst','Expr_StaticPropertyFetch' => 'ClassConst',
    'Expr_PreInc' => 'IncDec','Expr_PostInc' => 'IncDec','Expr_PreDec' => 'IncDec','Expr_PostDec' => 'IncDec','Expr_BooleanNot' => 'Not','Expr_ErrorSuppress' => 'Silence',
    'Scalar_InterpolatedString' => 'Interpolated','Expr_ShellExec' => 'Interpolated'];
foreach (['Plus','Minus','Mul','Div','Mod','Concat','BitwiseAnd','BitwiseOr','BitwiseXor','ShiftLeft','ShiftRight','Pow','Coalesce'] as $o) {
    $nikicMap['Expr_AssignOp_' . $o] = 'Assign';
}
$oursMap = ['Class_' => 'Class','Interface_' => 'Interface','Trait_' => 'Trait','Enum_' => 'Enum','EnumCase' => 'EnumCase','Function_' => 'Function','Method' => 'Method',
    'Property' => 'Property','ClassConstant' => 'Const','Const_' => 'Const','Param' => 'Param','PropertyHook' => 'PropertyHook','Closure' => 'Closure','ArrowFunction' => 'ArrowFunction',
    'Match_' => 'Match','New_' => 'New','MethodCall' => 'MethodCall','NullsafeMethodCall' => 'MethodCall','StaticCall' => 'StaticCall','FunctionCall' => 'FuncCall','If_' => 'If',
    'Foreach_' => 'Foreach','For_' => 'For','While_' => 'While','DoWhile' => 'DoWhile','Switch_' => 'Switch','SwitchCase' => 'Case','Try_' => 'Try','Catch_' => 'Catch',
    'Return_' => 'Return','Echo_' => 'Echo','AttributeGroup' => 'AttrGroup','Attribute' => 'Attr','Assign' => 'Assign','Ternary' => 'Ternary','Coalesce' => 'Coalesce',
    'Yield_' => 'Yield','YieldFrom' => 'Yield','Isset_' => 'Isset','Empty_' => 'Empty','Exit_' => 'Exit','Print_' => 'Print','Include_' => 'Include','Use_' => 'Use',
    'Namespace_' => 'Namespace','TraitUse' => 'TraitUse','Global_' => 'Global','Static_' => 'StaticVar','StaticVariable' => 'StaticVarItem','Unset_' => 'Unset','InlineHtml' => 'InlineHtml',
    'ArrayLiteral' => 'Array','List_' => 'Array','PropertyAccess' => 'PropFetch','NullsafePropertyAccess' => 'PropFetch','ArrayAccess' => 'Dim','ClassConstAccess' => 'ClassConst',
    'StaticPropertyAccess' => 'ClassConst','Interpolation' => 'Interpolated'];

$count = static function (K $n, array &$c) use (&$count, $oursMap): void {
    $k = $oursMap[$n->kind()->name] ?? null;
    if ($n instanceof BinaryNode && $n->operator() === TokenKind::KwInstanceof) {
        $k = 'Instanceof';
    }
    if ($n instanceof UnaryNode) {
        $k = match ($n->operator()) {
            TokenKind::KwClone => 'Clone', TokenKind::Increment, TokenKind::Decrement => 'IncDec', TokenKind::BoolNot => 'Not', TokenKind::At => 'Silence', default => null,
        };
    }
    if ($k !== null) {
        $c[$k] = ($c[$k] ?? 0) + 1;
    }
    foreach ($n->children() as $ch) {
        $count($ch, $c);
    }
};
$ourStrings = static function (K $n, array &$out) use (&$ourStrings): void {
    if ($n instanceof InterpolatedStringNode) {
        $out[] = implode('|', array_map(static fn(K $p): string => $p instanceof LiteralNode && $p->literalKind() === TokenKind::EncapsedStringPart ? 'L:' . bin2hex($p->value()) : 'E', $n->parts()));
    }
    foreach ($n->children() as $ch) {
        $ourStrings($ch, $out);
    }
};

$np = nikic();
$kp = new PhpParser();
$finder = new NodeFinder();
$files = corpus($argv[1] ?? null);
$n = 0;
$withDiff = 0;
$tot = [];
$examples = [];
$strings = 0;
$stringMismatch = 0;
$parserRejected = 0;
$stringExample = null;

foreach ($files as $f) {
    $src = (string) file_get_contents($f);
    try {
        $ast = $np->parse($src) ?? [];
    } catch (Throwable) {
        continue;
    }
    ++$n;
    $a = [];
    foreach ($finder->find($ast, static fn(): bool => true) as $x) {
        $b = $nikicMap[$x->getType()] ?? null;
        if ($b !== null) {
            $a[$b] = ($a[$b] ?? 0) + 1;
        }
    }
    $result = $kp->parse($src, new ParseConfig(bind: false, typeCheck: false));
    if ($result->hasErrors() || $result->ast === null) {
        ++$parserRejected;
        fwrite(STDERR, "Parser rejected oracle-accepted file: {$f}\n");
        continue;
    }
    $kast = $result->ast;
    $b = [];
    $count($kast, $b);
    $diff = false;
    foreach (array_unique([...array_keys($a), ...array_keys($b)]) as $k) {
        $d = ($b[$k] ?? 0) - ($a[$k] ?? 0);
        if ($d !== 0) {
            $diff = true;
            $tot[$k][0] = ($tot[$k][0] ?? 0) + 1;
            $tot[$k][1] = ($tot[$k][1] ?? 0) + $d;
            $examples[$k] ??= $f;
        }
    }
    $withDiff += $diff ? 1 : 0;

    $theirs = [];
    foreach ($finder->find($ast, static fn(Node $x): bool => $x instanceof Node\Scalar\InterpolatedString || $x instanceof Node\Expr\ShellExec) as $s) {
        $theirs[] = implode('|', array_map(static fn(Node $p): string => $p instanceof Node\InterpolatedStringPart ? 'L:' . bin2hex($p->value) : 'E', $s->parts));
    }
    $ours = [];
    $ourStrings($kast, $ours);
    $strings += count($theirs);
    if ($theirs !== $ours) {
        ++$stringMismatch;
        $stringExample ??= $f;
    }
}

printf("differential: %d files | node-count mismatches in %d files\n", $n, $withDiff);
ksort($tot);
foreach ($tot as $k => [$fc, $delta]) {
    printf("  %-13s files=%-4d net=%+d  e.g. %s\n", $k, $fc, $delta, $examples[$k]);
}
printf("interpolated strings: %d compared | files whose parts differ: %d%s\n", $strings, $stringMismatch, $stringExample ? "  e.g. {$stringExample}" : '');
printf("oracle-accepted files rejected by parser: %d\n", $parserRejected);
exit($n > 0 && $parserRejected === 0 && $withDiff === 0 && $stringMismatch === 0 ? 0 : 1);
