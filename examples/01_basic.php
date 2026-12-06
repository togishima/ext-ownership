<?php
/**
 * 01_basic.php: the basics of Ownership\OwnedVec.
 *
 * - OwnedVec::fromArray() copies a list<int> into a Rust-owned payload.
 * - count()/get()/sum() on the owner each take a temporary shared borrow.
 * - borrow() hands out a read lease; toArray() copies the payload back into a
 *   new PHP array; release() ends the lease.
 *
 * Run: php -d extension=target/release/libownership_php.so examples/01_basic.php
 * Exits non-zero if any expectation fails.
 */
declare(strict_types=1);

use Ownership\OwnedVec;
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

// Copy a PHP list into Rust (O(n)).
$owner = OwnedVec::fromArray([10, 20, 30, 40]);

// Owner-level reads.
expect('$owner->count()', 4, $owner->count());
expect('$owner->get(2)', 30, $owner->get(2));
expect('$owner->sum()', 100, $owner->sum());

// A read lease: shared, read-only access.
$read = $owner->borrow();
expect('$read->count()', 4, $read->count());
expect('$read->sum()', 100, $read->sum());
expect('$read->toArray()', [10, 20, 30, 40], $read->toArray());

// Owner reads still work while read leases are active (shared XOR exclusive).
expect('$owner->sum() during read lease', 100, $owner->sum());

$read->release();
try {
    $read->sum();
    expect('sum() on released lease throws', true, false);
} catch (ReleasedLeaseException $e) {
    expect('sum() on released lease throws ReleasedLeaseException', true, true);
}

echo $failures === 0 ? "01_basic: all expectations met\n" : "01_basic: $failures expectation(s) failed\n";
exit($failures === 0 ? 0 : 1);
