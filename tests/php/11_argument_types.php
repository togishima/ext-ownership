<?php
// Scalar/array argument handling (design §4.5: "the implementation does not
// convert on its own"). NOTE: this file deliberately has NO strict_types, so
// calls below are made in weak (coercive) mode.
//
// Recorded deviation (docs/p2-binding-note.md §5): ext-php-rs 0.17.1 never
// applies PHP's weak-mode coercion to `int` parameters. "1", 1.0, true and
// null are all rejected with \TypeError in BOTH modes, where a userland or
// php-src function would accept them in weak mode.
require __DIR__ . '/_lib.php';

use Ownership\OwnedVec;

$o = OwnedVec::fromArray([10, 20, 30]);
$w0 = OwnedVec::fromArray([1]);
$w = $w0->borrowMut();

$badInts = [
    'numeric string "1"' => '1',
    'string "1.0"' => '1.0',
    'leading-space string " 1"' => ' 1',
    'non-numeric string' => 'x',
    'integral float 1.0' => 1.0,
    'fractional float 1.5' => 1.5,
    'float beyond int range' => 1e20,
    'NAN' => NAN,
    'bool true' => true,
    'bool false' => false,
    'null' => null,
    'array' => [1],
    'object' => new stdClass(),
];
foreach ($badInts as $label => $v) {
    throws("weak mode owner get($label) -> TypeError", fn () => $o->get($v), 'TypeError', 'argument `index`');
    throws("weak mode set(index: $label) -> TypeError", fn () => $w->set($v, 1), 'TypeError');
    throws("weak mode set(value: $label) -> TypeError", fn () => $w->set(0, $v), 'TypeError');
    throws("weak mode push($label) -> TypeError", fn () => $w->push($v), 'TypeError');
}
same('payload unchanged by rejected arguments', [1], $w->toArray());
// Real ints of every size pass straight through.
$w->push(PHP_INT_MAX);
$w->push(PHP_INT_MIN);
$w->set(0, -0);
same('ints pass through unchanged', [0, PHP_INT_MAX, PHP_INT_MIN], $w->toArray());
// Named arguments work with the declared parameter names.
$w->set(value: 5, index: 0);
same('named arguments', 5, $w->get(index: 0));

// Arity: too few -> ArgumentCountError; too many -> ArgumentCountError (internal function rules).
throws('get() with no argument', fn () => $o->get(), 'ArgumentCountError');
throws('set() with one argument', fn () => $w->set(0), 'ArgumentCountError');
throws('get() with an extra argument', fn () => $o->get(0, 1), 'ArgumentCountError', 'expects exactly 1 argument, 2 given');

// Strict mode behaves the same (checked in a child with strict_types=1).
[$exit, $out, $err] = run_child('declare(strict_types=1); $o = Ownership\OwnedVec::fromArray([1]);'
    . 'foreach (["1", 1.0, true, null] as $v) { try { $o->get($v); echo "accepted "; } catch (TypeError $e) { echo "TypeError "; } }');
same('strict mode: "1", 1.0, true, null all TypeError', 'TypeError TypeError TypeError TypeError ', $out);

// Array parameters: only real arrays; no Traversable / ArrayAccess.
foreach (['ArrayObject' => new ArrayObject([1]), 'ArrayIterator' => new ArrayIterator([1]), 'generator' => (fn () => yield 1)(), 'string' => '1', 'null' => null] as $label => $v) {
    throws("fromArray($label) -> TypeError", fn () => OwnedVec::fromArray($v), 'TypeError');
    throws("append($label) -> TypeError", fn () => $w->append($v), 'TypeError');
}
// A by-reference variable passed as the array argument is fine (the array itself is passed).
$arr = [1, 2];
$ref = &$arr;
same('array passed through a reference variable', 3, OwnedVec::fromArray($ref)->sum());

// Argument errors come before lease-state errors (§6.3 allows PHP argument
// type checks to precede): a released lease with a bad argument -> TypeError.
$w->release();
throws('released lease + bad argument -> TypeError first', fn () => $w->push('1'), 'TypeError');
throws('released lease + good argument -> ReleasedLease', fn () => $w->push(1), 'Ownership\ReleasedLeaseException');
done();
