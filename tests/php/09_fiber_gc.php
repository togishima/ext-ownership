<?php
// Fibers and GC cycles (design §4.4 "Fiber suspension keeps the borrow", §9.2).
declare(strict_types=1);
require __DIR__ . '/_lib.php';

use Ownership\{OwnedVec, OwnedVecHelper, VecReadLease, VecWriteLease};

const CONFLICT = 'Ownership\BorrowConflictException';

// ---- Fiber suspends during write; another Fiber attempts read -> conflict until release
$o = OwnedVec::fromArray([1, 2, 3]);
$writer = new Fiber(function () use ($o) {
    $w = $o->borrowMut();
    $w->push(4);
    Fiber::suspend('suspended-with-writer');
    $w->push(5);
    $w->release();
    Fiber::suspend('released');
});
same('writer fiber suspended', 'suspended-with-writer', $writer->start());
$reader = new Fiber(function () use ($o) {
    try { $o->borrow(); return 'acquired'; } catch (Ownership\BorrowConflictException) { return 'conflict'; }
});
$reader->start();
same('other fiber read while writer suspended -> conflict', 'conflict', $reader->getReturn());
throws('main read while writer suspended -> conflict', fn () => $o->borrow(), CONFLICT);
throws('main write while writer suspended -> conflict', fn () => $o->borrowMut(), CONFLICT);
throws('move while writer suspended -> conflict', fn () => $o->move(), CONFLICT);
same('writer fiber resumed and released', 'released', $writer->resume());
$reader2 = new Fiber(fn () => $o->sum());
$reader2->start();
same('read after writer released sees both writes', 15, $reader2->getReturn());

// ---- Fiber suspends during shared borrow: multiple reads allowed, write denied
$readers = [];
for ($i = 0; $i < 3; $i++) {
    $f = new Fiber(function () use ($o) {
        $r = $o->borrow();
        Fiber::suspend($r->count());
        return $r->sum();
    });
    same("reader fiber $i suspended with lease", 5, $f->start());
    $readers[] = $f;
}
same('main can read while readers suspended', 15, $o->sum());
throws('write denied while reader fibers suspended', fn () => $o->borrowMut(), CONFLICT);
foreach ($readers as $i => $f) {
    $f->resume();
    same("reader fiber $i finished", 15, $f->getReturn());
}
unset($f, $readers); // fiber objects keep their (finished) frames; lease locals are gone already
$w = no_throw('write allowed once all reader fibers finished', fn () => $o->borrowMut());
$w?->release();

// ---- helper scope across suspension: lease kept until the callback returns
$f = new Fiber(fn () => OwnedVecHelper::withWrite($o, function (VecWriteLease $w) {
    Fiber::suspend();
    $w->push(6);
    return $w->count();
}));
$f->start();
throws('withWrite scope suspended -> read conflict', fn () => $o->borrow(), CONFLICT);
$f->resume();
same('withWrite in fiber finished', 6, $f->getReturn());
$r = no_throw('lease released after fiber helper returned', fn () => $o->borrow());
$r?->release();

// ---- destroying a suspended fiber releases its lease (frame destroyed)
$f = new Fiber(function () use ($o) { $w = $o->borrowMut(); Fiber::suspend(); $w->push(99); });
$f->start();
throws('suspended fiber holds writer', fn () => $o->borrow(), CONFLICT);
unset($f);
$r = no_throw('destroying suspended fiber released the writer', fn () => $o->borrow());
same('suspended fiber never wrote', 6, $r?->count());
$r?->release();

// ---- lease handed out of a fiber via suspend outlives the fiber
$f = new Fiber(function () use ($o) { Fiber::suspend($o->borrow()); });
$lease = $f->start();
unset($f);
same('lease passed out of a fiber is still active', 6, $lease->count());
throws('...and still blocks writers', fn () => $o->borrowMut(), CONFLICT);
$lease->release();

// ---- owner local to a fiber, lease passed out, fiber destroyed -> OwnerDropped
$f = new Fiber(function () { $own = OwnedVec::fromArray([1]); Fiber::suspend($own->borrow()); });
$escaped = $f->start();
same('lease from fiber-local owner works while fiber suspended', 1, $escaped->get(0));
unset($f);
throws('fiber destroyed -> its local owner dropped -> OwnerDropped', fn () => $escaped->get(0), 'Ownership\OwnerDroppedException');

// ---- exception inside a fiber unwinds and releases
$f = new Fiber(function () use ($o) { $w = $o->borrowMut(); throw new RuntimeException('in fiber'); });
try { $f->start(); } catch (RuntimeException) {}
unset($f);
$r = no_throw('exception in fiber released its writer', fn () => $o->borrow());
$r?->release();

// ---- GC cycles with handles (design §9.2: "GC cycle outside native payload")
gc_collect_cycles();
gc_disable();
// owner in a self-referencing structure
$g = OwnedVec::fromArray([1, 2]);
$lease = $g->borrow();
$node = new stdClass();
$node->self = $node;
$node->owner = $g;
unset($g);
same('owner kept alive by cyclic structure before GC', 2, $lease->count());
unset($node);
same('owner still alive (cycle not yet collected)', 2, $lease->count());
gc_enable();
$collected = gc_collect_cycles();
check('cycle collected', $collected >= 1, "collected=$collected");
throws('after GC: lease sees OwnerDropped', fn () => $lease->count(), 'Ownership\OwnerDroppedException');

// write lease in a closure cycle: released only by GC
$h = OwnedVec::fromArray([1]);
gc_disable();
$holder = new stdClass();
$holder->w = $h->borrowMut();
$holder->fn = function () use ($holder) { return $holder; };
unset($holder);
throws('writer in uncollected cycle still blocks', fn () => $h->borrow(), CONFLICT);
gc_enable();
gc_collect_cycles();
$r = no_throw('after GC: writer in collected cycle auto-released', fn () => $h->borrow());
$r?->release();

// array & self-reference cycle holding a lease
$arr = [$h->borrowMut()];
$arr[] = &$arr;
unset($arr);
gc_collect_cycles();
$r = no_throw('array reference cycle holding a writer collected and released', fn () => $h->borrow());
$r?->release();
same('owner usable after all collections', 1, $h->sum());
done();
