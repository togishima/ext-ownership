<?php
// Borrow state machine from PHP (design §5 table, §9.2 rows 1-4).
declare(strict_types=1);
require __DIR__ . '/_lib.php';

use Ownership\OwnedVec;

const CONFLICT = 'Ownership\BorrowConflictException';

$o = OwnedVec::fromArray([1, 2, 3]);

// 2 readers -> writer: conflict
$r1 = $o->borrow();
$r2 = $o->borrow();
throws('2 readers -> borrowMut', fn () => $o->borrowMut(), CONFLICT, 'cannot borrow mutably: value is borrowed');
same('readers unaffected by refused writer', [6, 6], [$r1->sum(), $r2->sum()]);
// one released, one left -> still conflict
$r1->release();
throws('1 reader left -> borrowMut', fn () => $o->borrowMut(), CONFLICT);
// readers -> move: conflict
throws('reader -> move', fn () => $o->move(), CONFLICT);
// last reader released -> writer succeeds
$r2->release();
$w = no_throw('last reader released -> borrowMut', fn () => $o->borrowMut());

// writer -> reader / writer / move: conflict
throws('writer -> borrow', fn () => $o->borrow(), CONFLICT, 'value is mutably borrowed');
throws('writer -> borrowMut', fn () => $o->borrowMut(), CONFLICT, 'already mutably borrowed');
throws('writer -> move', fn () => $o->move(), CONFLICT, 'cannot move');
$w->push(4);
same('writer still active after refused acquisitions', 10, $w->sum());
$w->release();
$r = no_throw('writer released -> borrow', fn () => $o->borrow());
same('write visible to the next reader', [1, 2, 3, 4], $r?->toArray());
$r?->release();

// Many readers, then all released, then a writer.
$readers = [];
for ($i = 0; $i < 100; $i++) { $readers[] = $o->borrow(); }
throws('100 readers -> borrowMut', fn () => $o->borrowMut(), CONFLICT);
foreach ($readers as $rr) { $rr->release(); }
$w = no_throw('100 readers released -> borrowMut', fn () => $o->borrowMut());
$w?->release();

// Read lease from one owner does not affect another owner.
$p = OwnedVec::fromArray([1]);
$q = OwnedVec::fromArray([2]);
$rp = $p->borrow();
$wq = no_throw('borrows are per owner', fn () => $q->borrowMut());
$wq?->release();
$rp->release();

// Exclusivity is per capability, not per variable: a write lease aliased in
// two variables is still one writer.
$w = $o->borrowMut();
$w2 = $w;
throws('aliased writer: second borrowMut still refused', fn () => $o->borrowMut(), CONFLICT);
$w2->push(5);
same('write through alias visible through original', 5, $w->get(4));
$w2->release();
throws('release through alias releases original', fn () => $w->get(0), 'Ownership\ReleasedLeaseException');
$r = no_throw('borrow after aliased writer released', fn () => $o->borrow());
$r?->release();
done();
