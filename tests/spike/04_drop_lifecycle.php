<?php
// P0: Rust Drop runs on every way a PHP object can die.
declare(strict_types=1);
require __DIR__ . '/_lib.php';

use Spike\Handle;

function delta(callable $fn): int { $b = drops(); $fn(); return drops() - $b; }

// unset of the only reference.
$h = Handle::create(101);
$b = drops();
unset($h);
$log = Spike\drop_log();
check('unset drops immediately', drops() - $b === 1 && end($log) === 101);

// Reassignment of the only reference.
$h = Handle::create(102);
$b = drops();
$h = null;
check('overwrite with null drops', drops() - $b === 1);

// Last alias.
$a = Handle::create(103);
$c = $a;
$arr = [$a];
$b = drops();
unset($a);
check('unset first alias: no drop', drops() - $b === 0);
unset($c);
check('unset second alias: no drop (array still holds it)', drops() - $b === 0);
$arr = [];
check('last alias gone: dropped once', drops() - $b === 1);

// PHP reference (&) aliasing a variable holding the handle.
$x = Handle::create(104);
$ref = &$x;
$b = drops();
unset($x);
check('unset referenced var: no drop', drops() - $b === 0);
unset($ref);
check('unset reference: dropped', drops() - $b === 1);

// Function-local going out of scope.
check('function local dropped on return', delta(function () { $l = Handle::create(105); $l->touch(); }) === 1);

// Exception path: local is released while the exception unwinds.
$b = drops();
try {
    (function () { $l = Handle::create(106); throw new RuntimeException('boom'); })();
} catch (RuntimeException) {
    check('dropped during exception unwind (before catch body)', drops() - $b === 1);
}
// Exception holding the handle in its trace args? Trace args are off by default
// (zend.exception_ignore_args=On in production ini); record the effective value.
$b = drops();
$e = null;
try {
    (function (Handle $p) { throw new LogicException('x'); })(Handle::create(107));
} catch (LogicException $caught) {
    $e = $caught;
}
$held = drops() - $b === 0;
unset($e, $caught);
check('exception trace arg path', drops() - $b === 1, 'exception_ignore_args=' . ini_get('zend.exception_ignore_args') . ', held by exception until unset: ' . var_export($held, true));

// With trace args recorded, the exception keeps the handle alive until the
// exception itself dies. Forced in a child so the result is not ini-dependent.
[$code, $out, $err] = run_child('
    function f(Spike\Handle $p) { throw new LogicException("x"); }
    try { f(Spike\Handle::create(1)); } catch (LogicException $e) {}
    echo "held=", Spike\drop_count() === 0 ? "yes" : "no", "\n";
    unset($e);
    echo "after_unset=", Spike\drop_count(), "\n";
', ['zend.exception_ignore_args' => '0']);
check('exception_ignore_args=0: trace keeps handle until exception freed', str_contains($out, 'held=yes') && str_contains($out, 'after_unset=1'), one_line($out));

// Return value discarded.
$b = drops();
Handle::create(108);
check('discarded factory result dropped', drops() - $b === 1);

// GC cycle: handle reachable only from a PHP reference cycle.
gc_collect_cycles();
$b = drops();
$o = new stdClass();
$o->self = $o;
$o->h = Handle::create(109);
unset($o);
check('cycle not yet collected', drops() - $b === 0);
$n = gc_collect_cycles();
check('gc_collect_cycles drops handle in cycle', drops() - $b === 1, "collected=$n");

// Cycle through an array with the handle in it.
$b = drops();
$arr2 = ['h' => Handle::create(110)];
$arr2['me'] = &$arr2;
unset($arr2);
check('array-reference cycle not yet collected', drops() - $b === 0);
$n = gc_collect_cycles();
check('array-reference cycle collected', drops() - $b === 1, "collected=$n");

// Handle stored in a closure's bound variable in a cycle.
$b = drops();
$holder = new stdClass();
$hh = Handle::create(111);
$holder->fn = function () use ($holder, $hh) { return $hh->id(); };
unset($holder, $hh);
check('closure-capture cycle not yet collected', drops() - $b === 0);
$n = gc_collect_cycles();
check('closure-capture cycle collected', drops() - $b === 1, "collected=$n");

// Drop count equals creations so far (IDs 101..111; child process excluded).
$expectedDrops = range(101, 111);
$log = Spike\drop_log();
check(
    'drop log',
    drops() === count($expectedDrops) && count($log) === count($expectedDrops) && $log === $expectedDrops,
    'drops=' . drops() . ' expected=' . count($expectedDrops) . ' log=' . implode(',', $log)
);
done();
