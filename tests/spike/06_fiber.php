<?php
// P0: Fiber suspend/resume across method calls on a handle.
declare(strict_types=1);
require __DIR__ . '/_lib.php';

use Spike\Handle;

$h = Handle::create(1);
$f = new Fiber(function (Handle $h): int {
    $h->touch();
    $got = Fiber::suspend($h->touch());
    $h->touch();
    Fiber::suspend($got);
    return $h->touch();
});
$first = $f->start($h);
check('touch inside fiber before suspend', $first === 2);
check('touch from main while fiber suspended', $h->touch() === 3);
$second = $f->resume('x');
check('fiber resumed with value', $second === 'x');
check('touch from main after resume', $h->touch() === 5);
$f->resume();
check('fiber finished, state consistent', $f->isTerminated() && $f->getReturn() === 6 && $h->id() === 1);

// Handle owned only by a suspended fiber; fiber destroyed without resuming.
$b = drops();
$g = new Fiber(function (): void {
    $local = Handle::create(2);
    $local->touch();
    Fiber::suspend();
    echo "unreachable\n";
});
$g->start();
check('handle alive while fiber suspended', drops() - $b === 0);
unset($g);
check('destroying suspended fiber drops its handle', drops() - $b === 1);

// Handle passed out of the fiber survives the fiber.
$b = drops();
$k = new Fiber(fn() => Fiber::suspend(Handle::create(3)));
$out = $k->start();
unset($k);
check('handle returned via suspend outlives fiber', drops() - $b === 0 && $out->id() === 3);
unset($out);
check('then dropped normally', drops() - $b === 1);

// Fiber throws while a handle is live in its frame.
$b = drops();
$t = new Fiber(function (): void { $l = Handle::create(4); throw new RuntimeException('in fiber'); });
try { $t->start(); } catch (RuntimeException) {}
check('exception inside fiber drops its local', drops() - $b === 1);

done();
