<?php
/**
 * 04_exceptions.php: the exception tree (design §6.3) in action.
 *
 * - Ownership-specific errors (MovedValueException, BorrowConflictException,
 *   ReleasedLeaseException, OwnerDroppedException, LimitExceededException,
 *   InternalStateException) extend Ownership\OwnershipException, which extends
 *   \LogicException. One `catch (OwnershipException $e)` catches them all.
 * - Data errors use the global SPL exceptions:
 *   \InvalidArgumentException  a value that is not a list<int>
 *   \OutOfBoundsException      a bad index, or pop() on an empty vec
 *   \OverflowException         a checked sum() that overflows int64
 *   These are NOT OwnershipExceptions.
 *
 * Run: php -d extension=target/release/libownership_php.so examples/04_exceptions.php
 * Exits non-zero if any expectation fails.
 */
declare(strict_types=1);

use Ownership\BorrowConflictException;
use Ownership\InternalStateException;
use Ownership\LimitExceededException;
use Ownership\MovedValueException;
use Ownership\OwnedVec;
use Ownership\OwnerDroppedException;
use Ownership\OwnershipException;
use Ownership\ReleasedLeaseException;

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

/** Runs $fn and returns the exception it throws (null if none). */
function capture(callable $fn): ?Throwable
{
    try {
        $fn();
        return null;
    } catch (Throwable $e) {
        return $e;
    }
}

echo "-- class hierarchy\n";
expect('OwnershipException parent', LogicException::class, get_parent_class(OwnershipException::class));
foreach ([
    MovedValueException::class,
    BorrowConflictException::class,
    ReleasedLeaseException::class,
    OwnerDroppedException::class,
    LimitExceededException::class,
    InternalStateException::class,
] as $class) {
    expect("$class extends OwnershipException", true, is_subclass_of($class, OwnershipException::class));
}

echo "-- ownership errors are caught by one catch (OwnershipException)\n";
$owner = OwnedVec::fromArray([1, 2, 3]);
$owner->move();
$e = capture(fn () => $owner->sum());
expect('moved owner: class', MovedValueException::class, $e === null ? null : get_class($e));
expect('moved owner: instanceof OwnershipException', true, $e instanceof OwnershipException);
expect('moved owner: instanceof LogicException', true, $e instanceof LogicException);
echo "     message: ", $e?->getMessage(), "\n";

$caughtBy = null;
try {
    $owner->borrow();
} catch (OwnershipException $e) {
    $caughtBy = 'OwnershipException handler (' . get_class($e) . ')';
}
expect('catch (OwnershipException)', 'OwnershipException handler (Ownership\\MovedValueException)', $caughtBy);

echo "-- data errors use the global SPL exceptions\n";
$e = capture(fn () => OwnedVec::fromArray([1, '2', 3]));
expect('fromArray([1, \'2\', 3])', InvalidArgumentException::class, $e === null ? null : get_class($e));
expect('  not an OwnershipException', false, $e instanceof OwnershipException);
echo "     message: ", $e?->getMessage(), "\n";

$e = capture(fn () => OwnedVec::fromArray([1 => 10, 0 => 20]));
expect('fromArray(non-list keys)', InvalidArgumentException::class, $e === null ? null : get_class($e));

$vec = OwnedVec::fromArray([5, 6, 7]);
$e = capture(fn () => $vec->get(3));
expect('get(3) on 3 elements', OutOfBoundsException::class, $e === null ? null : get_class($e));
expect('  not an OwnershipException', false, $e instanceof OwnershipException);
echo "     message: ", $e?->getMessage(), "\n";

$e = capture(fn () => $vec->get(-1));
expect('get(-1)', OutOfBoundsException::class, $e === null ? null : get_class($e));

$empty = OwnedVec::fromArray([]);
$w = $empty->borrowMut();
$e = capture(fn () => $w->pop());
expect('pop() on empty vec', OutOfBoundsException::class, $e === null ? null : get_class($e));
$w->release();

$big = OwnedVec::fromArray([PHP_INT_MAX, 1]);
$e = capture(fn () => $big->sum());
expect('sum() of [PHP_INT_MAX, 1]', OverflowException::class, $e === null ? null : get_class($e));
expect('  not an OwnershipException', false, $e instanceof OwnershipException);
echo "     message: ", $e?->getMessage(), "\n";

echo $failures === 0 ? "04_exceptions: all expectations met\n" : "04_exceptions: $failures expectation(s) failed\n";
exit($failures === 0 ? 0 : 1);
