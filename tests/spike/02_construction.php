<?php
// P0: no PHP-side path creates a Handle without going through Handle::create().
declare(strict_types=1);
require __DIR__ . '/_lib.php';

use Spike\Handle;

expect_throw('new Handle() from global scope', fn() => new Handle(), Error::class);

// A closure bound to the class scope could call the private constructor. PHP
// refuses to bind closures to an internal class scope; the constructor itself
// also always fails, so either layer alone blocks this path.
$warning = '';
set_error_handler(function (int $no, string $msg) use (&$warning): bool { $warning = $msg; return true; });
$inScope = Closure::bind(fn() => new Handle(), null, Handle::class);
$rebind = Closure::bind(fn(Handle $x) => $x->__construct(), null, Handle::class);
restore_error_handler();
check('Closure::bind to internal class scope refused', $inScope === null && $rebind === null, $warning);

$r = new ReflectionClass(Handle::class);
expect_throw('Reflection newInstanceWithoutConstructor', fn() => $r->newInstanceWithoutConstructor(), ReflectionException::class);
expect_throw('Reflection newInstance', fn() => $r->newInstance(), Throwable::class);
expect_throw('Reflection newInstanceArgs', fn() => $r->newInstanceArgs([]), Throwable::class);
expect_throw('Reflection newLazyGhost (8.4)', fn() => $r->newLazyGhost(function () {}), Error::class);
expect_throw('Reflection newLazyProxy (8.4)', fn() => $r->newLazyProxy(fn() => Handle::create(1)), Error::class);

// Re-running the constructor on a live object must not replace or drop its Rust value.
$h = Handle::create(7);
$h->touch();
$before = drops();
$m = new ReflectionMethod(Handle::class, '__construct');
expect_throw('ReflectionMethod::invoke(__construct) on live object', fn() => $m->invoke($h), Throwable::class);
expect_throw('$h->__construct() from global scope', fn() => $h->__construct(), Error::class);
check('live object intact after constructor re-entry', $h->id() === 7 && $h->touch() === 2 && drops() === $before, "id={$h->id()} drops_delta=" . (drops() - $before));

// Factory path works.
$ok = Handle::create(42);
check('Handle::create() returns an initialized object', $ok instanceof Handle && $ok->id() === 42);

done();
