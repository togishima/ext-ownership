<?php
/**
 * 03_helpers.php: scoped borrows with OwnedVecHelper::withRead / withWrite.
 *
 * The helpers acquire a lease, call your callable with it, and release the
 * lease in `finally`. So the lease is released even when the callable throws,
 * and a lease that escapes the callable is dead once the helper returns.
 * Writes made before an exception are kept (there is no rollback).
 *
 * OwnedVecHelper ships in the Composer package under php/ (PSR-4
 * Ownership\ -> php/src/). This example requires the file directly so it runs
 * without Composer; in a project you would use vendor/autoload.php instead.
 *
 * Run: php -d extension=target/release/libownership_php.so examples/03_helpers.php
 * Exits non-zero if any expectation fails.
 */
declare(strict_types=1);

require_once __DIR__ . '/../php/src/OwnedVecHelper.php';

use Ownership\BorrowConflictException;
use Ownership\OwnedVec;
use Ownership\OwnedVecHelper;
use Ownership\ReleasedLeaseException;
use Ownership\VecReadLease;
use Ownership\VecWriteLease;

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

$vec = OwnedVec::fromArray([1, 2, 3]);

echo "-- withRead / withWrite return the callable's result\n";
expect('withRead(sum)', 6, OwnedVecHelper::withRead($vec, fn (VecReadLease $r) => $r->sum()));
OwnedVecHelper::withWrite($vec, function (VecWriteLease $w): void {
    $w->push(4);
    $w->set(0, 100);
});
expect('after withWrite', [100, 2, 3, 4], OwnedVecHelper::withRead($vec, fn (VecReadLease $r) => $r->toArray()));

echo "-- an exception inside the callable still releases the lease\n";
$caught = null;
try {
    OwnedVecHelper::withWrite($vec, function (VecWriteLease $w): void {
        $w->push(5);                                    // kept: no rollback
        throw new RuntimeException('boom inside withWrite');
    });
} catch (RuntimeException $e) {
    $caught = $e->getMessage();
}
expect('exception propagated unchanged', 'boom inside withWrite', $caught);
// If the write lease were still held, borrow() would throw BorrowConflictException.
expect('borrow() after the failed withWrite', 'no exception', thrown(fn () => $vec->borrow()->release()));
expect('write before the exception is kept', [100, 2, 3, 4, 5], OwnedVecHelper::withRead($vec, fn (VecReadLease $r) => $r->toArray()));

$caught = null;
try {
    OwnedVecHelper::withRead($vec, function (VecReadLease $r): never {
        throw new DomainException('boom inside withRead');
    });
} catch (DomainException $e) {
    $caught = $e->getMessage();
}
expect('exception propagated from withRead', 'boom inside withRead', $caught);
expect('borrowMut() after the failed withRead', 'no exception', thrown(fn () => $vec->borrowMut()->release()));

echo "-- a lease that escapes the callable is released\n";
$escaped = OwnedVecHelper::withRead($vec, fn (VecReadLease $r) => $r);
expect('escaped lease ->sum()', ReleasedLeaseException::class, thrown(fn () => $escaped->sum()));

echo "-- nested helpers follow the same borrow rules\n";
expect('withWrite inside withRead', BorrowConflictException::class, thrown(
    fn () => OwnedVecHelper::withRead($vec, fn () => OwnedVecHelper::withWrite($vec, fn () => null))
));
expect('withRead inside withRead', 228, OwnedVecHelper::withRead(
    $vec,
    fn (VecReadLease $a) => OwnedVecHelper::withRead($vec, fn (VecReadLease $b) => $a->sum() + $b->sum())
));

echo $failures === 0 ? "03_helpers: all expectations met\n" : "03_helpers: $failures expectation(s) failed\n";
exit($failures === 0 ? 0 : 1);
