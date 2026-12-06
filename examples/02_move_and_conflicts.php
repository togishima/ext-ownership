<?php
/**
 * 02_move_and_conflicts.php: moves, borrow conflicts and idempotent release.
 *
 * - move() transfers the payload (O(1)) to a new owner. The old owner and
 *   every PHP alias of it are dead: isMoved() is true and any other call
 *   throws MovedValueException.
 * - Many read leases may coexist, but a write lease (borrowMut) while readers
 *   are active throws BorrowConflictException. So does move() while borrowed.
 * - release() is idempotent: calling it again is a no-op.
 *
 * Run: php -d extension=target/release/libownership_php.so examples/02_move_and_conflicts.php
 * Exits non-zero if any expectation fails.
 */
declare(strict_types=1);

use Ownership\BorrowConflictException;
use Ownership\MovedValueException;
use Ownership\OwnedVec;

if (!extension_loaded('ownership')) {
    fwrite(STDERR, "extension 'ownership' is not loaded\n");
    exit(2);
}

$failures = 0;
function expect(string $label, mixed $expected, mixed $actual): void
{
    global $failures;
    $ok = $expected === $actual;
    if (!$ok) {
        $failures++;
    }
    printf("%-4s %s => %s\n", $ok ? 'ok' : 'FAIL', $label, is_array($actual) ? json_encode($actual) : var_export($actual, true));
}

/** Returns the class name of the exception thrown by $fn, or 'no exception'. */
function thrown(callable $fn): string
{
    try {
        $fn();
        return 'no exception';
    } catch (Throwable $e) {
        return get_class($e);
    }
}

echo "-- move()\n";
$a = OwnedVec::fromArray([1, 2, 3]);
$alias = $a;               // ordinary PHP assignment: the same owner object
$b = $a->move();           // ownership moves to $b

expect('$a->isMoved()', true, $a->isMoved());
expect('$alias->isMoved()', true, $alias->isMoved());
expect('$b->isMoved()', false, $b->isMoved());
expect('$a->sum()', MovedValueException::class, thrown(fn () => $a->sum()));
expect('$alias->borrow()', MovedValueException::class, thrown(fn () => $alias->borrow()));
expect('$a->move()', MovedValueException::class, thrown(fn () => $a->move()));
expect('$b->sum()', 6, $b->sum());

echo "-- borrow conflicts\n";
$r1 = $b->borrow();
$r2 = $b->borrow();
expect('two readers coexist: $r1->sum() + $r2->sum()', 12, $r1->sum() + $r2->sum());
expect('$b->borrowMut() while readers', BorrowConflictException::class, thrown(fn () => $b->borrowMut()));
expect('$b->move() while readers', BorrowConflictException::class, thrown(fn () => $b->move()));

$r1->release();
expect('$b->borrowMut() with one reader left', BorrowConflictException::class, thrown(fn () => $b->borrowMut()));
$r2->release();

$w = $b->borrowMut();
expect('$b->borrow() while writer', BorrowConflictException::class, thrown(fn () => $b->borrow()));
expect('$b->sum() while writer', BorrowConflictException::class, thrown(fn () => $b->sum()));
$w->release();

echo "-- release() is idempotent\n";
expect('second $w->release()', 'no exception', thrown(fn () => $w->release()));
expect('second $r1->release()', 'no exception', thrown(fn () => $r1->release()));
expect('after release, borrowMut() succeeds', 'no exception', thrown(function () use ($b) {
    $b->borrowMut()->release();
}));

echo $failures === 0 ? "02_move_and_conflicts: all expectations met\n" : "02_move_and_conflicts: $failures expectation(s) failed\n";
exit($failures === 0 ? 0 : 1);
