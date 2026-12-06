<?php
// Owner capability: move, isMoved, PHP alias semantics (design §4.3, §5, §9.2).
declare(strict_types=1);
require __DIR__ . '/_lib.php';

use Ownership\OwnedVec;

const MOVED = 'Ownership\MovedValueException';
const CONFLICT = 'Ownership\BorrowConflictException';

// ---- design §4.2 happy path
$owner = OwnedVec::fromArray([1, 2, 3]);
$r1 = $owner->borrow();
$r2 = $owner->borrow();
same('§4.2 r1 sum', 6, $r1->sum());
same('§4.2 r2 get(0)', 1, $r2->get(0));
$r1->release();
$r2->release();
$w = $owner->borrowMut();
try {
    $w->push(4);
    same('§4.2 sum after push', 10, $w->sum());
} finally {
    $w->release();
}
$next = $owner->move();
same('§4.2 old owner isMoved', true, $owner->isMoved());
same('§4.2 new owner isMoved', false, $next->isMoved());
same('§4.2 new owner holds payload', [1, 2, 3, 4], (fn ($o) => $o->borrow()->toArray())($next));
check('move returns a different object', $next !== $owner);

// ---- every op on a moved owner throws MovedValueException, except isMoved
$ops = [
    'move' => fn ($o) => $o->move(),
    'borrow' => fn ($o) => $o->borrow(),
    'borrowMut' => fn ($o) => $o->borrowMut(),
    'count' => fn ($o) => $o->count(),
    'get' => fn ($o) => $o->get(0),
    'get out of range' => fn ($o) => $o->get(99),
    'sum' => fn ($o) => $o->sum(),
];
foreach ($ops as $name => $op) {
    throws("moved owner: $name", fn () => $op($owner), MOVED, 'moved');
}
same('moved owner: isMoved still works', true, $owner->isMoved());
// Moved stays moved (I5): repeated attempts don't revive it.
for ($i = 0; $i < 3; $i++) { try { $owner->move(); } catch (Ownership\MovedValueException) {} }
same('moved owner never revives', true, $owner->isMoved());
same('new owner unaffected by failed ops on old', 10, $next->sum());

// ---- §4.3 alias semantics: $alias = $a is not a move; move invalidates every alias
$a = OwnedVec::fromArray([1, 2, 3]);
$alias = $a;
$inArray = ['k' => $a];
$ref = &$a;
$obj = new stdClass();
$obj->h = $a;
$captured = fn () => $a->sum();
$staticHolder = (function ($x) { static $keep; $keep = $x; return fn () => $keep; })($a);
check('alias is the same object (===)', $alias === $a && spl_object_id($alias) === spl_object_id($a));
$b = $a->move();
foreach ([
    '$alias' => fn () => $alias->borrow(),
    'array element' => fn () => $inArray['k']->borrow(),
    '& reference' => fn () => $ref->borrow(),
    'object property' => fn () => $obj->h->borrow(),
    'closure capture (by value)' => $captured,
    'static variable' => fn () => $staticHolder()->borrow(),
    'by-value parameter' => (fn ($p) => fn () => $p->count())($alias),
] as $label => $f) {
    throws("alias after move: $label", $f, MOVED);
}
same('alias isMoved', true, $alias->isMoved());
same('new owner $b valid', 6, $b->sum());

// Moving through an alias moves the shared object.
$c = OwnedVec::fromArray([5]);
$cAlias = $c;
$d = $cAlias->move();
same('move via alias marks original moved', true, $c->isMoved());
same('moved-to owner valid', 5, $d->get(0));

// Move chains: each hop leaves the previous owner moved; payload intact.
$h0 = OwnedVec::fromArray(range(1, 100));
$hops = [$h0];
for ($i = 0; $i < 50; $i++) { $hops[] = end($hops)->move(); }
$allMoved = true;
foreach (array_slice($hops, 0, -1) as $h) { $allMoved = $allMoved && $h->isMoved(); }
check('move chain: every previous owner moved', $allMoved);
same('move chain: last owner has payload', 5050, end($hops)->sum());

// ---- move while borrowed is a conflict and changes nothing
$m = OwnedVec::fromArray([1, 2]);
$r = $m->borrow();
throws('move while shared-borrowed', fn () => $m->move(), CONFLICT, 'cannot move');
same('still not moved after refused move', false, $m->isMoved());
same('reader still works after refused move', 3, $r->sum());
$r->release();
$w = $m->borrowMut();
throws('move while exclusively borrowed', fn () => $m->move(), CONFLICT, 'cannot move');
same('writer still works after refused move', 2, $w->count());
$w->release();
$m2 = no_throw('move succeeds after release', fn () => $m->move());
same('moved payload intact', [1, 2], (function () use ($m2) { $r = $m2->borrow(); return $r->toArray(); })());

// Leases taken from the new owner are independent of the old (moved) object.
$n = OwnedVec::fromArray([9]);
$n2 = $n->move();
$lr = $n2->borrow();
unset($n);
same('lease from new owner survives destruction of the moved-from object', 9, $lr->get(0));
$lr->release();

// ---- unset one owner alias: the other alias remains usable (§9.2)
$u = OwnedVec::fromArray([1, 2, 3]);
$u2 = $u;
$lease = $u->borrow();
unset($u);
same('other owner alias usable after unset', 6, $u2->sum());
same('lease still active after unsetting one owner alias', 3, $lease->count());
$lease->release();

// ---- owner-level reads follow borrow rules
$o = OwnedVec::fromArray([4, 5]);
$r = $o->borrow();
same('owner count while shared', 2, $o->count());
same('owner get while shared', 5, $o->get(1));
same('owner sum while shared', 9, $o->sum());
$r->release();
$w = $o->borrowMut();
throws('owner count while exclusive', fn () => $o->count(), CONFLICT);
throws('owner get while exclusive', fn () => $o->get(0), CONFLICT);
throws('owner sum while exclusive', fn () => $o->sum(), CONFLICT);
$w->release();
// The temporary borrow of an owner-level read never leaks.
$o->count(); $o->sum(); try { $o->get(99); } catch (OutOfBoundsException) {}
$w = no_throw('borrowMut after owner-level reads (no leaked temporary borrow)', fn () => $o->borrowMut());
$w?->release();
done();
