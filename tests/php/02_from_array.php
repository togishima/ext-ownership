<?php
// fromArray validation matrix (design §4.5, §9.2; P0 carry-overs (a) raw zval
// validation and (b) no owner left behind on failure).
declare(strict_types=1);
require __DIR__ . '/_lib.php';

use Ownership\OwnedVec;

const INV = 'InvalidArgumentException';
const LIM = 'Ownership\LimitExceededException';

/**
 * The handle id the next new object would get. If a failed call leaked an
 * object (e.g. a half-built OwnedVec), its slot stays occupied and this
 * value changes.
 */
function next_object_id(): int
{
    $probe = new stdClass();
    $id = spl_object_id($probe);
    unset($probe);
    return $id;
}

// ---- accepted inputs
$ok = [
    'empty list' => [],
    'one int' => [7],
    'negative and extremes' => [PHP_INT_MIN, -1, 0, 1, PHP_INT_MAX],
    'explicit 0..n-1 keys' => [0 => 5, 1 => 6, 2 => 7],
    'numeric-string keys normalized by PHP' => ['0' => 1, '1' => 2],
];
foreach ($ok as $label => $arr) {
    $o = no_throw("accept: $label", fn () => OwnedVec::fromArray($arr));
    if ($o) {
        same("accept: $label count", count($arr), $o->count());
        same("accept: $label content", array_values($arr), $o->borrow()->toArray());
    }
}
// A list that was a hash once (array_values / unset+reindex) is still a list.
$a = [3 => 1, 4 => 2];
$a = array_values($a);
$av = OwnedVec::fromArray($a);
same('accept: array_values() result', [1, 2], $av->borrow()->toArray());
// Gotcha (by design): a temporary owner dies right after ->borrow() returns,
// so a chained call on its lease sees OwnerDropped.
throws('chained fromArray()->borrow()->toArray() on a temporary owner', fn () => OwnedVec::fromArray([1])->borrow()->toArray(),
    'Ownership\OwnerDroppedException');
// A packed array built by appends.
$p = [];
for ($i = 0; $i < 1000; $i++) { $p[] = $i; }
same('accept: 1000 appended ints sum', 499500, OwnedVec::fromArray($p)->sum());

// ---- rejected element kinds (each at index 1, after a valid int)
$fh = fopen('php://memory', 'r');
$rejected = [
    'float' => [1, 2.5],
    'integral float 1.0' => [1, 1.0],
    'float -0.0' => [1, -0.0],
    'INF' => [1, INF],
    'NAN' => [1, NAN],
    'numeric string "2"' => [1, '2'],
    'numeric string " 2"' => [1, ' 2'],
    'string' => [1, 'x'],
    'empty string' => [1, ''],
    'bool true' => [1, true],
    'bool false' => [1, false],
    'null' => [1, null],
    'nested array' => [1, [2]],
    'empty nested array' => [1, []],
    'object stdClass' => [1, new stdClass()],
    'object OwnedVec' => [1, OwnedVec::fromArray([2])],
    'closure' => [1, fn () => 2],
    'enum-like int-backed object' => [1, new ArrayObject([2])],
    'resource' => [1, $fh],
];
foreach ($rejected as $label => $arr) {
    throws("reject element: $label", fn () => OwnedVec::fromArray($arr), INV, 'element at index 1');
}
fclose($fh);

// References: by-ref element to an int, to a non-int, and a self reference.
$x = 2;
$r1 = [1, &$x];
throws('reject element: reference to int', fn () => OwnedVec::fromArray($r1), INV, 'a reference');
$arr = [1, 2, 3];
$alias = &$arr[2];
throws('reject element: element made a reference by $alias = &$arr[2]', fn () => OwnedVec::fromArray($arr), INV, 'index 2 is a reference');
unset($alias);
// After the other side of the reference is gone the slot is still IS_REFERENCE
// (refcount 1). The raw check does not look through it: still rejected.
throws('reject element: leftover refcount-1 reference after unset($alias)', fn () => OwnedVec::fromArray($arr), INV, 'index 2 is a reference');
// foreach by reference leaves every element a reference.
$fr = [1, 2];
foreach ($fr as &$v) {}
unset($v);
throws('reject element: leftovers of foreach-by-reference', fn () => OwnedVec::fromArray($fr), INV, 'index 0 is a reference');

// Reference to a variable that is later changed: a rejected input is never
// read through the reference.
$y = 5;
$withRef = [&$y];
throws('reject element: first element is a reference', fn () => OwnedVec::fromArray($withRef), INV, 'index 0 is a reference');

// ---- non-list keys
$keys = [
    'starts at 1' => [1 => 10, 2 => 20],
    'gap' => [0 => 10, 2 => 20],
    'out of order' => [1 => 10, 0 => 20],
    'negative key' => [-1 => 10],
    'string key' => ['a' => 10],
    'string key after valid' => [0 => 10, 'b' => 20],
    'non-canonical numeric string key "01"' => ['01' => 10],
    'hole after unset' => (function () { $a = [1, 2, 3]; unset($a[1]); return $a; })(),
    'unset first' => (function () { $a = [1, 2, 3]; unset($a[0]); return $a; })(),
];
foreach ($keys as $label => $arr) {
    throws("reject keys: $label", fn () => OwnedVec::fromArray($arr), INV, 'not a list');
}

// ---- wrong argument type stays an engine TypeError (not InvalidArgumentException)
foreach (['int' => 1, 'string' => '[1]', 'null' => null, 'object' => new ArrayObject([1]), 'iterator' => new ArrayIterator([1])] as $label => $v) {
    throws("fromArray($label) is TypeError", fn () => OwnedVec::fromArray($v), 'TypeError');
}

// ---- capacity limit: exactly 1,000,000 accepted, 1,000,001 rejected
$max = range(1, 1_000_000);
$o = no_throw('accept: exactly 1,000,000 elements', fn () => OwnedVec::fromArray($max));
same('1,000,000 elements count', 1_000_000, $o?->count());
same('1,000,000 elements sum', 500000500000, $o?->sum());
unset($o);
$max[] = 1_000_001;
throws('reject: 1,000,001 elements', fn () => OwnedVec::fromArray($max), LIM, '1000001 exceeds the limit of 1000000');
// Length is checked before content: a too-long array with bad elements is a limit error.
$max[5] = 'bad';
throws('limit checked before element validation', fn () => OwnedVec::fromArray($max), LIM);
unset($max);

// ---- failure leaves nothing behind (P0 carry-over (b))
// A failed fromArray returns no object, and the object slot it allocated is
// released immediately: the next object reuses the same handle id.
$before = next_object_id();
for ($i = 0; $i < 3; $i++) {
    try { OwnedVec::fromArray([1, 'x']); } catch (InvalidArgumentException) {}
    try { OwnedVec::fromArray(range(0, 1_000_000)); } catch (Ownership\LimitExceededException) {}
    try { OwnedVec::fromArray([1 => 1]); } catch (InvalidArgumentException) {}
}
same('no object slot retained after failed fromArray (handle id reused)', $before, next_object_id());
// The variable assigned from a throwing call keeps its old value.
$keep = 'sentinel';
try { $keep = OwnedVec::fromArray([1, 1.5]); } catch (InvalidArgumentException) {}
same('assignment target untouched by failed fromArray', 'sentinel', $keep);
// No partial state reachable via a cycle collection either.
same('gc_collect_cycles finds nothing after failures', 0, gc_collect_cycles());

// ---- copy isolation (design §4.5): later changes to the input don't leak in
$in = [1, 2, 3];
$o = OwnedVec::fromArray($in);
$in[0] = 100;
$in[] = 4;
same('input mutation after import does not affect payload', [1, 2, 3], $o->borrow()->toArray());
// Input array is unchanged by import (refcount/COW untouched, no conversion).
$in2 = [1, 2];
OwnedVec::fromArray($in2);
same('input array unchanged after import', [1, 2], $in2);
// Rejected input is not modified (no coercion in place).
$in3 = [1, '2', 3.0];
try { OwnedVec::fromArray($in3); } catch (InvalidArgumentException) {}
same('rejected input not coerced in place', [1, '2', 3.0], $in3);
done();
