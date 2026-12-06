<?php
// Composer helpers Ownership\OwnedVecHelper::withRead / withWrite (design §4.4, §9.2).
declare(strict_types=1);
require __DIR__ . '/_lib.php';

use Ownership\{OwnedVec, OwnedVecHelper, VecReadLease, VecWriteLease};

const CONFLICT = 'Ownership\BorrowConflictException';
const RELEASED = 'Ownership\ReleasedLeaseException';

check('helper autoloads from php/src via PSR-4', class_exists(OwnedVecHelper::class));
check('helper is final and not instantiable', (new ReflectionClass(OwnedVecHelper::class))->isFinal()
    && !(new ReflectionClass(OwnedVecHelper::class))->isInstantiable());
$m = new ReflectionMethod(OwnedVecHelper::class, 'withRead');
same('withRead signature', 'Ownership\OwnedVec,callable->mixed',
    implode(',', array_map(fn ($p) => (string) $p->getType(), $m->getParameters())) . '->' . $m->getReturnType());

$o = OwnedVec::fromArray([1, 2, 3]);

// ---- return values and lease kinds
same('withRead returns callback value', 6, OwnedVecHelper::withRead($o, fn (VecReadLease $r) => $r->sum()));
same('withWrite returns callback value', 4, OwnedVecHelper::withWrite($o, function (VecWriteLease $w) { $w->push(4); return $w->count(); }));
same('write persisted after withWrite', 10, $o->sum());
same('withRead returning null', null, OwnedVecHelper::withRead($o, fn ($r) => null));
check('callback receives the right lease class',
    OwnedVecHelper::withRead($o, fn ($r) => $r instanceof VecReadLease) && OwnedVecHelper::withWrite($o, fn ($w) => $w instanceof VecWriteLease));

// ---- release after normal return
$w = no_throw('borrowMut after withRead (released)', fn () => $o->borrowMut());
$w?->release();
$w = no_throw('borrowMut after withWrite (released)', fn () => $o->borrowMut());
$w?->release();

// ---- nested: reads nest, write inside read conflicts
same('nested withRead', 20, OwnedVecHelper::withRead($o, fn ($a) => OwnedVecHelper::withRead($o, fn ($b) => $a->sum() + $b->sum())));
throws('withWrite inside withRead conflicts', fn () => OwnedVecHelper::withRead($o, fn () => OwnedVecHelper::withWrite($o, fn () => 1)), CONFLICT);
$w = no_throw('outer read released after inner conflict propagated', fn () => $o->borrowMut());
$w?->release();
throws('withRead inside withWrite conflicts', fn () => OwnedVecHelper::withWrite($o, fn () => OwnedVecHelper::withRead($o, fn () => 1)), CONFLICT);

// ---- exceptions propagate unchanged, lease released, prior writes retained
$custom = new class('custom failure', 42) extends DomainException {};
$caught = null;
try {
    OwnedVecHelper::withWrite($o, function (VecWriteLease $w) use ($custom) {
        $w->push(5);
        $w->set(0, 100);
        throw $custom;
    });
} catch (Throwable $e) {
    $caught = $e;
}
check('withWrite: same exception instance propagates', $caught === $custom);
check('withWrite: exception has no previous (not wrapped)', $caught?->getPrevious() === null);
same('withWrite: code/message preserved', [42, 'custom failure'], [$caught?->getCode(), $caught?->getMessage()]);
same('withWrite: prior writes retained (no rollback)', [100, 2, 3, 4, 5], OwnedVecHelper::withRead($o, fn ($r) => $r->toArray()));
$w = no_throw('withWrite: lease released after exception', fn () => $o->borrowMut());
$w?->release();

$err = null;
try { OwnedVecHelper::withRead($o, fn ($r) => intdiv(1, 0)); } catch (DivisionByZeroError $err) {}
check('withRead: engine Error propagates unchanged', $err instanceof DivisionByZeroError);
$w = no_throw('withRead: lease released after Error', fn () => $o->borrowMut());
$w?->release();

// Ownership exceptions from inside the callback propagate unchanged too.
throws('withRead: OutOfBounds from callback propagates', fn () => OwnedVecHelper::withRead($o, fn ($r) => $r->get(99)), 'OutOfBoundsException');
// The callback releasing the lease itself is fine (idempotent release in finally).
same('callback may release early', 5, OwnedVecHelper::withRead($o, function ($r) { $n = $r->count(); $r->release(); return $n; }));

// ---- acquisition failure: callback never runs
$ran = false;
$m2 = OwnedVec::fromArray([1]);
$m3 = $m2->move();
throws('withRead on moved owner', function () use ($m2, &$ran) { OwnedVecHelper::withRead($m2, function () use (&$ran) { $ran = true; }); }, 'Ownership\MovedValueException');
check('callback not invoked when acquisition fails', $ran === false);
$hold = $m3->borrow();
throws('withWrite while a reader is held', fn () => OwnedVecHelper::withWrite($m3, fn () => 1), CONFLICT);
$hold->release();

// ---- escaped lease is invalid after the scope
$escaped = OwnedVecHelper::withRead($o, fn (VecReadLease $r) => $r);
throws('lease returned from withRead is released', fn () => $escaped->sum(), RELEASED);
$escapedW = OwnedVecHelper::withWrite($o, fn (VecWriteLease $w) => fn () => $w->push(1));
throws('closure capturing the write lease, called after scope', $escapedW, RELEASED);
$stash = [];
OwnedVecHelper::withWrite($o, function ($w) use (&$stash) { $stash[] = $w; });
throws('lease stored by reference during scope is released', fn () => $stash[0]->pop(), RELEASED);

// ---- generators: body runs after the scope (unsupported; access is refused)
$gen = OwnedVecHelper::withRead($o, function (VecReadLease $r) { yield $r->sum(); });
check('generator callback returns a Generator', $gen instanceof Generator);
throws('generator body runs after release -> ReleasedLease', fn () => $gen->current(), RELEASED);

// ---- any callable form
same('string callable', 5, OwnedVecHelper::withRead($o, 'lease_count'));
function lease_count(VecReadLease $r): int { return $r->count(); }
same('first-class callable', 5, OwnedVecHelper::withRead($o, lease_count(...)));
same('invokable object', 5, OwnedVecHelper::withRead($o, new class { public function __invoke($r) { return $r->count(); } }));
throws('non-callable is TypeError', fn () => OwnedVecHelper::withRead($o, 'no_such_fn'), 'TypeError');
done();
