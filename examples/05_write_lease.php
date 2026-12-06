<?php
/**
 * 05_write_lease.php: mutating through an exclusive write lease.
 *
 * - borrowMut() returns a VecWriteLease with set/push/append/pop.
 * - append() validates the WHOLE input before changing anything: one bad
 *   element anywhere in the array leaves the payload untouched.
 * - Capacity is 1,000,000 elements per owner. Going over it throws
 *   LimitExceededException. Pushing a million elements one call at a time is
 *   slow, so the limit is shown with fromArray() on range(1, 1_000_001), and
 *   only if that runs fast (well under 2 s on the dev box); otherwise that
 *   part is skipped with a note and does not count as a failure.
 *
 * Run: php -d extension=target/release/libownership_php.so examples/05_write_lease.php
 * Exits non-zero if any expectation fails.
 */
declare(strict_types=1);

use Ownership\LimitExceededException;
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

echo "-- set / push / append / pop\n";
$owner = OwnedVec::fromArray([1, 2, 3]);
$w = $owner->borrowMut();
$w->set(0, 10);
expect('after set(0, 10)', [10, 2, 3], $w->toArray());
$w->push(4);
expect('after push(4)', [10, 2, 3, 4], $w->toArray());
$w->append([5, 6, 7]);
expect('after append([5, 6, 7])', [10, 2, 3, 4, 5, 6, 7], $w->toArray());
expect('pop()', 7, $w->pop());
expect('after pop()', [10, 2, 3, 4, 5, 6], $w->toArray());
expect('set(99, 0)', OutOfBoundsException::class, thrown(fn () => $w->set(99, 0)));

echo "-- append() is atomic: a bad element mid-array changes nothing\n";
$before = $w->toArray();
expect('append([7, 8, \'nine\', 10])', InvalidArgumentException::class, thrown(fn () => $w->append([7, 8, 'nine', 10])));
expect('payload unchanged', $before, $w->toArray());
expect('append([7, 8.0])', InvalidArgumentException::class, thrown(fn () => $w->append([7, 8.0])));
expect('payload still unchanged', $before, $w->toArray());
$w->release();
expect('owner sees the writes', 30, $owner->sum());

echo "-- capacity limit (1,000,000 elements per owner)\n";
$start = hrtime(true);
$input = range(1, 1_000_001);
$e = thrown(fn () => OwnedVec::fromArray($input));
$elapsed = (hrtime(true) - $start) / 1e9;
unset($input);
if ($elapsed < 2.0) {
    expect(sprintf('fromArray(range(1, 1_000_001)) [%.3f s]', $elapsed), LimitExceededException::class, $e);
    $atLimit = OwnedVec::fromArray(range(1, 1_000_000));
    expect('fromArray(range(1, 1_000_000))->count()', 1_000_000, $atLimit->count());
    $w = $atLimit->borrowMut();
    expect('push() at the limit', LimitExceededException::class, thrown(fn () => $w->push(0)));
    expect('count unchanged', 1_000_000, $w->count());
    $w->release();
} else {
    printf("skip limit demo: building the input took %.3f s (>= 2 s); see tests/php for the limit checks\n", $elapsed);
}

echo $failures === 0 ? "05_write_lease: all expectations met\n" : "05_write_lease: $failures expectation(s) failed\n";
exit($failures === 0 ? 0 : 1);
