<?php
// P0: clone, serialize/unserialize and dynamic properties are rejected; debug
// output, casts and comparison do not expose the Rust payload.
declare(strict_types=1);
require __DIR__ . '/_lib.php';

use Spike\Handle;

$h = Handle::create(5);
$h->touch();

expect_throw('clone', fn() => clone $h, Error::class);
check('original intact after failed clone', $h->id() === 5 && $h->touch() === 2);

expect_throw('serialize', fn() => serialize($h), Exception::class);
$name = Handle::class;
expect_throw('unserialize O: payload', fn() => unserialize(sprintf('O:%d:"%s":0:{}', strlen($name), $name)), Exception::class);
expect_throw('unserialize C: payload', fn() => unserialize(sprintf('C:%d:"%s":0:{}', strlen($name), $name)), Exception::class);
expect_throw('unserialize O: payload with property', fn() => unserialize(sprintf('O:%d:"%s":1:{s:2:"id";i:9;}', strlen($name), $name)), Exception::class);

expect_throw('dynamic property write', function () use ($h) { $h->foo = 1; }, Error::class);
expect_throw('dynamic property write via ArrayAccess-less dim', function () use ($h) { $h->bar[] = 1; }, Error::class);
$rp = new ReflectionObject($h);
check('no dynamic property appeared', $rp->getProperties() === [] && !isset($h->foo));

// Exposure checks (design 6.2): nothing of the Rust state is visible.
check('get_object_vars is empty', get_object_vars($h) === []);
check('(array) cast is empty', (array) $h === []);
ob_start(); var_dump($h); $dump = ob_get_clean();
check('var_dump shows no payload', !str_contains($dump, '5') || preg_match('/#\d+ \(0\)/', $dump) === 1, one_line($dump));
check('json_encode is {}', json_encode($h) === '{}', (string) json_encode($h));

// Comparison: v0 does not guarantee == semantics; record what it does.
$a = Handle::create(1);
$b = Handle::create(2);
$eq = $a == $b;
check('== between distinct handles (recorded, not a guarantee)', true, '$a == $b is ' . var_export($eq, true));
check('=== distinguishes distinct handles', $a !== $b && $a === $a);

done();
