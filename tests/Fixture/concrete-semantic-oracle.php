<?php

declare(strict_types=1);

/**
 * Controlled, finite native oracle fixtures. The same function bodies are
 * parsed and analysed without their final observation return statements.
 * No arbitrary source input, IO, reflection callbacks or eval.
 *
 * @return array<string, mixed>
 */
function kcode_oracle_plain_copy(bool $flag): array
{
    $a = [1, 2];
    $b = $a;
    $b[0] = false;
    $x = $a[0];
    $y = $b[0];

    return ['a' => $a, 'b' => $b, 'x' => $x, 'y' => $y];
}

/** @return array<string, mixed> */
function kcode_oracle_live_reference(bool $flag): array
{
    $a = [1, 2];
    $r = &$a[0];
    $b = $a;
    $b[0] = false;
    $b[1] = true;
    $x = $a[0];

    return ['a' => $a, 'b' => $b, 'r' => $r, 'x' => $x];
}

/** @return array<string, mixed> */
function kcode_oracle_separate_then_detach(bool $flag): array
{
    $a = [1, 2];
    $r = &$a[0];
    $b = $a;
    $b[1] = true;
    unset($r);
    $a[0] = false;
    $x = $b[0];

    return ['a' => $a, 'b' => $b, 'x' => $x];
}

/** @return array<string, mixed> */
function kcode_oracle_dead_reference(bool $flag): array
{
    $a = [1];
    $r = &$a[0];
    unset($r);
    $b = $a;
    $b[0] = false;
    $x = $a[0];

    return ['a' => $a, 'b' => $b, 'x' => $x];
}

/** @return array<string, mixed> */
function kcode_oracle_branch_rebind(bool $flag): array
{
    $a = [1];
    $r = &$a[0];
    $s = 2;
    if ($flag) {
        $r = &$s;
    }
    $r = false;
    $x = $a[0];

    return ['a' => $a, 'r' => $r, 's' => $s, 'x' => $x];
}

/** @return array<string, mixed> */
function kcode_oracle_optional_key(bool $flag): array
{
    $a = [1];
    $r = &$a[0];
    if ($flag) {
        $a[1] = true;
    }
    $r = false;
    $x = $a[0];

    return ['a' => $a, 'r' => $r, 'x' => $x];
}

/** @return array<string, mixed> */
function kcode_oracle_normalized_key(bool $flag): array
{
    $a = [1];
    $r = &$a[0];
    $a['0'] = false;

    return ['a' => $a, 'r' => $r];
}

/** @return array<string, mixed> */
function kcode_oracle_nested_extract(bool $flag): array
{
    $a = ['outer' => ['inner' => ['x' => 1]]];
    $r = &$a['outer']['inner']['x'];
    $b = $a['outer']['inner'];
    $b['x'] = false;

    return ['a' => $a, 'b' => $b, 'r' => $r];
}

/** @return array<string, mixed> */
function kcode_oracle_unsupported_pending_detach(bool $flag): array
{
    $a = [1];
    $r = &$a[0];
    $b = $a;
    unset($r);
    $b[0] = false;

    return ['a' => $a, 'b' => $b];
}
