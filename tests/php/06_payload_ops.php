<?php
// Payload operations through leases (design §4.5, §6.3, §9.2).
declare(strict_types=1);
require __DIR__ . '/_lib.php';

use Ownership\OwnedVec;

const OOB = 'OutOfBoundsException';
const OVF = 'OverflowException';
const INV = 'InvalidArgumentException';
const LIM = 'Ownership\LimitExceededException';

function contents(OwnedVec $o): array
{
    $r = $o->borrow();
    try { return $r->toArray(); } finally { $r->release(); }
}

$o = OwnedVec::fromArray([10, 20, 30]);

// ---- get / set bounds
$r = $o->borrow();
same('get(0)', 10, $r->get(0));
same('get(2)', 30, $r->get(2));
foreach ([-1, 3, PHP_INT_MAX, PHP_INT_MIN] as $i) {
    throws("read get($i) out of bounds", fn () => $r->get($i), OOB, "index $i out of bounds for length 3");
    throws("owner get($i) out of bounds", fn () => $o->get($i), OOB);
}
$r->release();
$w = $o->borrowMut();
same('write lease get(1)', 20, $w->get(1));
foreach ([-1, 3, PHP_INT_MAX, PHP_INT_MIN] as $i) {
    throws("set($i) out of bounds", fn () => $w->set($i, 1), OOB);
}
same('payload unchanged by failed sets', [10, 20, 30], $w->toArray());
$w->set(0, PHP_INT_MIN);
$w->set(2, PHP_INT_MAX);
same('set extremes', [PHP_INT_MIN, 20, PHP_INT_MAX], $w->toArray());

// ---- push / pop
$w->push(-5);
same('push appends', 4, $w->count());
same('pop returns last', -5, $w->pop());
same('pop returns previous', PHP_INT_MAX, $w->pop());
$w->pop(); $w->pop();
same('emptied', 0, $w->count());
throws('pop on empty', fn () => $w->pop(), OOB, 'cannot pop: vec is empty');
throws('get on empty', fn () => $w->get(0), OOB);
same('sum of empty is 0', 0, $w->sum());
same('toArray of empty', [], $w->toArray());
$w->push(1);
same('push after empty pop', [1], $w->toArray());
$w->release();

// ---- checked sum overflow (both directions, and intermediate)
foreach ([
    'positive overflow' => [PHP_INT_MAX, 1],
    'negative overflow' => [PHP_INT_MIN, -1],
    'intermediate overflow even if total fits' => [PHP_INT_MAX, 1, -2],
] as $label => $vals) {
    $ov = OwnedVec::fromArray($vals);
    throws("owner sum: $label", fn () => $ov->sum(), OVF, 'integer overflow in sum');
    $rl = $ov->borrow();
    throws("read lease sum: $label", fn () => $rl->sum(), OVF);
    $rl->release();
    $wl = $ov->borrowMut();
    throws("write lease sum: $label", fn () => $wl->sum(), OVF);
    $wl->release();
    same("payload unchanged after overflow ($label)", $vals, contents($ov));
}
same('sum at exact boundary', PHP_INT_MAX, OwnedVec::fromArray([PHP_INT_MAX - 1, 1])->sum());
same('sum MIN+MAX', -1, OwnedVec::fromArray([PHP_INT_MIN, PHP_INT_MAX])->sum());

// ---- append: validates everything before mutating
$o = OwnedVec::fromArray([1, 2, 3]);
$w = $o->borrowMut();
$w->append([4, 5]);
same('append valid list', [1, 2, 3, 4, 5], $w->toArray());
$w->append([]);
same('append empty list is a no-op', 5, $w->count());
$y = 7;
$bad = [
    'string in the middle' => [6, 7, 'x', 8, 9],
    'float in the middle' => [6, 7, 8.0, 9],
    'null at the end' => [6, 7, null],
    'bool' => [6, true],
    'nested array in the middle' => [6, [7], 8],
    'object in the middle' => [6, new stdClass(), 8],
    'reference in the middle' => [6, &$y, 8],
    'numeric string' => [6, '7'],
    'non-list keys (gap)' => [0 => 6, 2 => 7],
    'non-list keys (string)' => ['a' => 6],
    'non-list keys (starts at 1)' => [1 => 6],
];
foreach ($bad as $label => $vals) {
    throws("append rejects: $label", fn () => $w->append($vals), INV);
    same("payload unchanged after rejected append ($label)", [1, 2, 3, 4, 5], $w->toArray());
}
throws('append(non-array) is TypeError', fn () => $w->append(new ArrayObject([1])), 'TypeError');
same('payload unchanged after TypeError', 5, $w->count());

// append limit: payload at 5, appending 999,996 would exceed 1,000,000.
$big = range(1, 999_996);
throws('append beyond limit', fn () => $w->append($big), LIM, '1000001 exceeds the limit of 1000000');
same('payload unchanged after limit failure', [1, 2, 3, 4, 5], $w->toArray());
array_pop($big);
no_throw('append up to exactly the limit', fn () => $w->append($big));
same('count at limit', 1_000_000, $w->count());
throws('push at limit', fn () => $w->push(1), LIM);
throws('append [] at limit is fine, [1] is not', fn () => $w->append([1]), LIM);
no_throw('append [] at limit', fn () => $w->append([]));
same('count still at limit', 1_000_000, $w->count());
// Input > limit on its own is rejected before element validation.
$tooBig = range(0, 1_000_000);
$tooBig[3] = 'bad';
throws('append input longer than the limit -> LimitExceeded first', fn () => $w->append($tooBig), LIM);
unset($big, $tooBig);
for ($i = 0; $i < 999_995; $i++) { $w->pop(); }
same('back to original after pops', [1, 2, 3, 4, 5], $w->toArray());

// append of a snapshot of itself (no aliasing problem: input is a PHP copy)
$w->append($w->toArray());
same('append own snapshot', [1, 2, 3, 4, 5, 1, 2, 3, 4, 5], $w->toArray());
$w->release();

// ---- toArray is a snapshot (design §4.5)
$o = OwnedVec::fromArray([1, 2, 3]);
$r = $o->borrow();
$snap = $r->toArray();
$snap[0] = 100;
$snap[] = 4;
same('mutating snapshot does not change payload', [1, 2, 3], $r->toArray());
$r->release();
$w = $o->borrowMut();
$snap2 = $w->toArray();
$w->set(0, 50);
$w->push(60);
same('mutating payload does not change earlier snapshot', [1, 2, 3], $snap2);
check('snapshot is a list', array_is_list($w->toArray()));
$w->release();
// prior writes are retained after release and visible to owner-level reads
same('owner sees writes after release', 50 + 2 + 3 + 60, $o->sum());

// ---- precedence: lease state before argument validation (§6.3)
$o = OwnedVec::fromArray([1]);
$w = $o->borrowMut();
$w->release();
throws('released lease: append with invalid input reports ReleasedLease', fn () => $w->append(['x']), 'Ownership\ReleasedLeaseException');
throws('released lease: set out of range reports ReleasedLease', fn () => $w->set(99, 1), 'Ownership\ReleasedLeaseException');
$w = $o->borrowMut();
unset($o);
throws('dropped owner: append with invalid input reports OwnerDropped', fn () => $w->append(['x']), 'Ownership\OwnerDroppedException');
throws('dropped owner: append over the limit reports OwnerDropped', fn () => $w->append(range(0, 1_000_000)), 'Ownership\OwnerDroppedException');
done();
