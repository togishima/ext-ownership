<?php
// Lease lifecycle: release, aliases, closure capture/escape, owner destruction,
// implicit release on destruction (design §5, §6.3 precedence, §9.2).
declare(strict_types=1);
require __DIR__ . '/_lib.php';

use Ownership\{OwnedVec, VecReadLease, VecWriteLease};

const RELEASED = 'Ownership\ReleasedLeaseException';
const DROPPED = 'Ownership\OwnerDroppedException';
const CONFLICT = 'Ownership\BorrowConflictException';

function read_ops(): array
{
    return [
        'count' => fn ($l) => $l->count(),
        'get' => fn ($l) => $l->get(0),
        'get out of range' => fn ($l) => $l->get(-1),
        'sum' => fn ($l) => $l->sum(),
        'toArray' => fn ($l) => $l->toArray(),
    ];
}

function write_ops(): array
{
    return read_ops() + [
        'set' => fn ($l) => $l->set(0, 9),
        'set out of range' => fn ($l) => $l->set(99, 9),
        'push' => fn ($l) => $l->push(9),
        'append' => fn ($l) => $l->append([9]),
        'append invalid input' => fn ($l) => $l->append(['x']),
        'pop' => fn ($l) => $l->pop(),
    ];
}

// ---- released lease: every op throws ReleasedLeaseException
$o = OwnedVec::fromArray([1, 2, 3]);
$r = $o->borrow();
$r->release();
foreach (read_ops() as $name => $op) {
    throws("released read lease: $name", fn () => $op($r), RELEASED, 'released');
}
$w = $o->borrowMut();
$w->release();
foreach (write_ops() as $name => $op) {
    throws("released write lease: $name", fn () => $op($w), RELEASED, 'released');
}
same('payload untouched by ops on released write lease', [1, 2, 3], (function () use ($o) { $r = $o->borrow(); $a = $r->toArray(); $r->release(); return $a; })());

// ---- release idempotence; double release never corrupts the counter
$r1 = $o->borrow();
$r2 = $o->borrow();
$r1->release();
$r1->release();
$r1->release();
throws('double-released reader did not drop the other reader\'s count', fn () => $o->borrowMut(), CONFLICT);
$r2->release();
$w = no_throw('writer after both readers released (once each)', fn () => $o->borrowMut());
$w->release();
$w->release();
// A stale release on an old write lease must not release a newer writer.
$w2 = $o->borrowMut();
$w->release();
throws('stale release does not free the current writer', fn () => $o->borrow(), CONFLICT);
same('current writer still active', 3, $w2->count());
$w2->release();
// release() on a released lease returns null and throws nothing.
same('release on released lease returns null', null, $w2->release());

// ---- lease aliases: release through any alias invalidates all
$r = $o->borrow();
$alias = $r;
$box = ['lease' => $r];
$holder = new stdClass(); $holder->l = $r;
$fnUse = function () use ($r) { return $r->sum(); };
$fnArrow = fn () => $r->count();
$box['lease']->release();
foreach ([
    'variable alias' => fn () => $alias->sum(),
    'original' => fn () => $r->get(0),
    'object property' => fn () => $holder->l->count(),
    'closure use()' => $fnUse,
    'arrow fn capture' => $fnArrow,
] as $label => $f) {
    throws("lease alias after release: $label", $f, RELEASED);
}

// ---- closure escape: a lease captured by a closure that outlives the scope
function make_reader_closure(OwnedVec $o): Closure
{
    $lease = $o->borrow();
    $f = fn () => $lease->sum();
    $lease->release();
    return $f;
}
$esc = make_reader_closure($o);
throws('escaped closure over released lease', $esc, RELEASED);
// An escaped *unreleased* lease keeps the borrow (it is a live capability).
function leak_writer(OwnedVec $o): Closure
{
    $w = $o->borrowMut();
    return function (int $v) use ($w) { $w->push($v); return $w->count(); };
}
$push = leak_writer($o);
throws('escaped live writer keeps exclusivity', fn () => $o->borrow(), CONFLICT);
same('escaped live writer still works', 4, $push(4));
unset($push); // last reference to the closure -> lease destroyed -> auto-release
$r = no_throw('closure destroyed -> lease auto-released', fn () => $o->borrow());
same('write through escaped closure retained', 4, $r?->get(3));
$r?->release();
// Lease stored in a static/global outlives the function; it stays valid until released.
function stash(?VecReadLease $l = null): ?VecReadLease { static $s; if ($l) { $s = $l; } return $s; }
stash($o->borrow());
same('lease in static var is still active', 4, stash()->count());
stash()->release();
throws('lease in static var after release', fn () => stash()->count(), RELEASED);

// ---- last lease object destroyed without release -> next acquire succeeds
foreach ([
    'unset' => function (OwnedVec $o) { $w = $o->borrowMut(); unset($w); },
    'reassignment' => function (OwnedVec $o) { $w = $o->borrowMut(); $w = null; },
    'function scope end' => function (OwnedVec $o) { $o->borrowMut(); /* result discarded */ },
    'exception unwinding' => function (OwnedVec $o) {
        try { (function () use ($o) { $w = $o->borrowMut(); throw new LogicException('x'); })(); } catch (LogicException) {}
    },
    'array element unset' => function (OwnedVec $o) { $a = [$o->borrowMut()]; unset($a[0]); },
] as $label => $scenario) {
    $scenario($o);
    $w = no_throw("lease destroyed by $label -> borrowMut succeeds", fn () => $o->borrowMut());
    $w?->release();
}
// Read leases too: count goes back to zero only when every reader is gone.
$rs = [$o->borrow(), $o->borrow(), $o->borrow()];
array_pop($rs);
throws('2 of 3 readers still alive', fn () => $o->borrowMut(), CONFLICT);
$rs = [];
$w = no_throw('all reader objects destroyed -> borrowMut', fn () => $o->borrowMut());
$w?->release();

// ---- owner destruction invalidates live leases (OwnerDroppedException)
$own = OwnedVec::fromArray([1, 2, 3]);
$lr = $own->borrow();
$lr2 = $own->borrow();
unset($own);
foreach (read_ops() as $name => $op) {
    throws("owner dropped, read lease: $name", fn () => $op($lr), DROPPED, 'owner has been dropped');
}
no_throw('release on owner-dropped lease is a no-op', fn () => $lr->release());
// Precedence (§6.3): once released, ReleasedLease wins over OwnerDropped.
throws('released + owner dropped -> ReleasedLease first', fn () => $lr->count(), RELEASED);
throws('unreleased sibling still OwnerDropped', fn () => $lr2->count(), DROPPED);

$own = OwnedVec::fromArray([1, 2, 3]);
$lw = $own->borrowMut();
$own = null; // reassignment destroys the only owner reference
foreach (write_ops() as $name => $op) {
    throws("owner dropped, write lease: $name", fn () => $op($lw), DROPPED);
}
$lw->release();
throws('write lease released after drop -> ReleasedLease', fn () => $lw->push(1), RELEASED);

// Owner kept alive by an alias: dropping one alias does not invalidate leases.
$own = OwnedVec::fromArray([7]);
$keep = [$own];
$l = $own->borrow();
unset($own);
same('lease valid while another owner alias lives', 7, $l->get(0));
$keep = [];
throws('lease invalid once the last owner alias is gone', fn () => $l->get(0), DROPPED);

// Owner moved, then the new owner dropped: leases from the new owner fail.
$a = OwnedVec::fromArray([1]);
$b = $a->move();
$l = $b->borrow();
unset($b);
throws('lease from moved-to owner after its drop', fn () => $l->sum(), DROPPED);
same('moved-from owner still reports moved', true, $a->isMoved());

// Owner destroyed by end of function scope while the lease escapes.
function lease_of_temp(): VecWriteLease { $o = OwnedVec::fromArray([1]); return $o->borrowMut(); }
$orphan = lease_of_temp();
throws('lease escaping its owner\'s scope -> OwnerDropped', fn () => $orphan->push(2), DROPPED);

// ---- exception trace args can extend lifetimes (ADR 0001 §5.3)
// With zend.exception_ignore_args=0 a lease passed as an argument to a
// throwing function is kept alive by the exception's trace until the
// exception is freed; with =1 it is not.
$o2 = OwnedVec::fromArray([1]);
function boom(VecWriteLease $w): never { throw new RuntimeException('boom'); }
try { boom($o2->borrowMut()); } catch (RuntimeException $ex) {}
$held = false;
try { $o2->borrow()->release(); } catch (Ownership\BorrowConflictException) { $held = true; }
$expectHeld = ini_get('zend.exception_ignore_args') === '0';
same('lease in exception trace args kept alive iff exception_ignore_args=0', $expectHeld, $held);
unset($ex);
$r = no_throw('after the exception is freed, the lease is released', fn () => $o2->borrow());
$r?->release();
done();
