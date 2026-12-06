<?php
// Repeated create/move/borrow/release/drop (design §9.2 last row): no stale
// access, no crash, bounded retained memory (RSS covers the Rust heap, which
// memory_get_usage() does not see).
declare(strict_types=1);
require __DIR__ . '/_lib.php';

use Ownership\OwnedVec;

function rss_kb(): int
{
    foreach (file('/proc/self/status') as $line) {
        if (str_starts_with($line, 'VmRSS:')) {
            return (int) preg_replace('/\D/', '', $line);
        }
    }
    throw new RuntimeException('VmRSS not found');
}

function cycle(int $i, array $payload): void
{
    $a = OwnedVec::fromArray($payload);
    $r1 = $a->borrow();
    $r2 = $a->borrow();
    if ($r1->sum() !== $r2->sum()) { throw new LogicException('reader mismatch'); }
    $r1->release();
    unset($r2);                         // implicit release
    $b = $a->move();
    try { $a->count(); throw new LogicException('moved owner usable'); } catch (Ownership\MovedValueException) {}
    $w = $b->borrowMut();
    $w->push($i);
    $w->append([1, 2, 3]);
    $w->pop();
    $w->release();
    $stale = $b->borrow();
    unset($b, $a);                      // owner gone, lease alive
    try { $stale->count(); throw new LogicException('stale lease usable'); } catch (Ownership\OwnerDroppedException) {}
    $stale->release();
}

$payload = range(1, 10_000);            // ~80 KB of Rust payload per owner
$errors = 0;
for ($i = 0; $i < 2_000; $i++) {       // warm-up: allocator reaches steady state
    try { cycle($i, $payload); } catch (Throwable $e) { $errors++; }
}
$rssWarm = rss_kb();
$phpWarm = memory_get_usage();
for ($i = 0; $i < 20_000; $i++) {
    try { cycle($i, $payload); } catch (Throwable $e) { $errors++; echo get_class($e), ': ', $e->getMessage(), "\n"; }
}
$rssEnd = rss_kb();
$phpEnd = memory_get_usage();
same('22,000 cycles without a stale access', 0, $errors);
printf("INFO  VmRSS warm=%d kB end=%d kB (delta %+d kB); PHP usage delta %+d B\n", $rssWarm, $rssEnd, $rssEnd - $rssWarm, $phpEnd - $phpWarm);
// 20,000 cycles x ~80 KB = ~1.6 GB if payloads leaked. Allow 8 MB of allocator noise.
check('RSS bounded across 20,000 cycles (< 8 MB growth)', $rssEnd - $rssWarm < 8 * 1024, ($rssEnd - $rssWarm) . ' kB');
check('PHP memory bounded across 20,000 cycles (< 64 KB growth)', $phpEnd - $phpWarm < 64 * 1024, ($phpEnd - $phpWarm) . ' B');

// Failed operations in a loop leak nothing either.
$o = OwnedVec::fromArray([1]);
$rss0 = rss_kb();
$bad = range(1, 50_000);
$bad[] = 'x';                            // rejected after copying 50,000 ints into the Rust buffer
for ($i = 0; $i < 5_000; $i++) {
    try { OwnedVec::fromArray($bad); } catch (InvalidArgumentException) {}
    $w = $o->borrowMut();
    try { $w->append($bad); } catch (InvalidArgumentException) {}
    $w->release();
    try { $o->borrow()->get(5); } catch (OutOfBoundsException) {}
}
$rss1 = rss_kb();
printf("INFO  failure loop VmRSS delta %+d kB\n", $rss1 - $rss0);
check('RSS bounded across 15,000 failed operations (< 8 MB growth)', $rss1 - $rss0 < 8 * 1024, ($rss1 - $rss0) . ' kB');
same('owner intact after failure loop', [1], (function () use ($o) { $r = $o->borrow(); return $r->toArray(); })());
done();
