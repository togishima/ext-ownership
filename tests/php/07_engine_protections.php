<?php
// clone / serialize / dynamic properties / reflection / debug output /
// comparison on all three classes (design §6.2, §9.2; ADR 0001 §5).
declare(strict_types=1);
require __DIR__ . '/_lib.php';

use Ownership\{OwnedVec, VecReadLease, VecWriteLease};

$owner = OwnedVec::fromArray([1, 2, 3]);
$other = OwnedVec::fromArray([4, 5, 6]);
$rOwner = OwnedVec::fromArray([7, 8]);
$read = $rOwner->borrow();
$wOwner = OwnedVec::fromArray([9]);
$write = $wOwner->borrowMut();

$subjects = ['OwnedVec' => $owner, 'VecReadLease' => $read, 'VecWriteLease' => $write];

/** The state of every subject, used to prove that nothing below mutated it. */
function snapshot_state(): array
{
    global $owner, $rOwner, $read, $write;
    return [$owner->sum(), $owner->isMoved(), $read->toArray(), $write->toArray(), $rOwner->isMoved()];
}
$initial = snapshot_state();

foreach ($subjects as $name => $s) {
    $cls = get_class($s);
    // clone
    throws("$name: clone", fn () => clone $s, 'Error', 'Trying to clone an uncloneable object');
    // serialize / unserialize
    throws("$name: serialize", fn () => serialize($s), 'Exception', "Serialization of '$cls' is not allowed");
    throws("$name: serialize inside array", fn () => serialize([$s]), 'Exception', 'is not allowed');
    $len = strlen($cls);
    foreach ([
        'O: empty' => "O:$len:\"$cls\":0:{}",
        'O: with props' => "O:$len:\"$cls\":1:{s:5:\"inner\";i:1;}",
        'C: custom' => "C:$len:\"$cls\":0:{}",
    ] as $kind => $payload) {
        throws("$name: unserialize $kind", fn () => unserialize($payload), 'Exception', "Unserialization of '$cls' is not allowed");
    }
    // var_export round trip -> __set_state does not exist
    $exported = var_export($s, true);
    check("$name: var_export shows no payload", !preg_match('/\d/', str_replace($cls, '', $exported)), one_line($exported));
    throws("$name: __set_state not available", fn () => eval("return $exported;"), 'Error', '__set_state');
    // dynamic properties
    throws("$name: dynamic property write", function () use ($s) { $s->foo = 1; }, 'Error', 'Cannot create dynamic property');
    throws("$name: dynamic property array append", function () use ($s) { $s->bar[] = 1; }, 'Error', 'Cannot create dynamic property');
    throws("$name: dynamic property by reference", function () use ($s) { $r = &$s->baz; }, 'Error', 'Cannot create dynamic property');
    same("$name: isset(undeclared prop)", false, isset($s->inner));
    no_throw("$name: unset(undeclared prop) is a no-op", function () use ($s) { unset($s->inner); });
    $warned = null;
    set_error_handler(function ($no, $str) use (&$warned) { $warned = $str; return true; });
    $v = $s->inner;
    restore_error_handler();
    check("$name: reading undeclared prop gives null + warning", $v === null && str_contains((string) $warned, 'Undefined property'), (string) $warned);
    // array access, iteration, count, string cast
    throws("$name: array access", fn () => $s[0], 'Error', 'Cannot use object');
    $items = [];
    foreach ($s as $k => $v) { $items[$k] = $v; }
    same("$name: foreach iterates nothing", [], $items);
    throws("$name: count() is TypeError (not Countable)", fn () => count($s), 'TypeError');
    throws("$name: string cast", fn () => (string) $s, 'Error', 'could not be converted to string');
    throws("$name: iterator_to_array", fn () => iterator_to_array($s), 'TypeError');
    // exposure
    same("$name: get_object_vars", [], get_object_vars($s));
    same("$name: (array) cast", [], (array) $s);
    same("$name: json_encode", '{}', json_encode($s));
    ob_start(); var_dump($s); $vd = ob_get_clean();
    check("$name: var_dump shows class only", (bool) preg_match('/^object\(' . preg_quote($cls, '/') . '\)#\d+ \(0\) \{\n\}\n$/', $vd), one_line($vd));
    same("$name: print_r", "$cls Object\n(\n)\n", print_r($s, true));
    same("$name: debug_zval_refcount-free get_mangled_object_vars", [], get_mangled_object_vars($s));
    // Reflection
    $rc = new ReflectionClass($s);
    throws("$name: newInstanceWithoutConstructor", fn () => $rc->newInstanceWithoutConstructor(), 'ReflectionException', 'cannot be instantiated without invoking its constructor');
    throws("$name: newInstance", fn () => $rc->newInstance(), 'ReflectionException', 'non-public constructor');
    throws("$name: newInstanceArgs", fn () => $rc->newInstanceArgs([]), 'ReflectionException');
    throws("$name: newLazyGhost", fn () => $rc->newLazyGhost(function () {}), 'Error', 'Cannot make instance of internal class lazy');
    throws("$name: newLazyProxy", fn () => $rc->newLazyProxy(fn () => $s), 'Error', 'Cannot make instance of internal class lazy');
    throws("$name: new", fn () => new $cls(), 'Error', 'Call to private');
    // ADR 0001 §5.1: the constructor must always throw, even when invoked on a live object.
    $ctor = new ReflectionMethod($cls, '__construct');
    throws("$name: ReflectionMethod::invoke(__construct) on live object", fn () => $ctor->invoke($s), 'Error', 'cannot be constructed directly');
    $warned = null;
    set_error_handler(function ($no, $str) use (&$warned) { $warned = $str; return true; });
    $bound = Closure::bind(fn () => new $cls(), null, $cls);
    restore_error_handler();
    check("$name: Closure::bind to class scope refused (warning + null)",
        $bound === null && str_contains((string) $warned, 'Cannot bind closure to scope of internal class'), (string) $warned);
    // A subclass cannot be declared (final): compile-time fatal, checked in a child.
    [$exit, $out, $err] = run_child("class Sub extends \\$cls {} echo 'declared';");
    check("$name: extending is a fatal error", $exit === 255 && !str_contains($out, 'declared') && str_contains($err, 'cannot extend final class'), one_line($err));
    [$exit, $out, $err] = run_child("\$x = new class extends \\$cls {}; echo 'declared';");
    check("$name: anonymous subclass is a fatal error", $exit === 255 && !str_contains($out, 'declared'), one_line($err));
}
same('state unchanged by all of the above', $initial, snapshot_state());

// ---- comparison (ADR 0001 §5.2): == is not an ownership/equality API
same('== between distinct owners with different payloads is TRUE (documented)', true, $owner == $other);
same('== owner vs moved owner is TRUE (documented)', true, (function () { $a = OwnedVec::fromArray([1]); $b = $a->move(); return $a == $b; })());
same('=== distinguishes distinct owners', false, $owner === $other);
same('=== identifies aliases', true, $owner === (fn ($x) => $x)($owner));
$r2 = $rOwner->borrow();
same('== between distinct read leases is TRUE (documented)', true, $read == $r2);
same('=== between distinct read leases is FALSE', false, $read === $r2);
$r2->release();
same('== across classes is FALSE', false, $owner == $read);
same('<=> between distinct owners is 0 (documented)', 0, $owner <=> $other);
check('spl_object_id distinguishes handles', spl_object_id($owner) !== spl_object_id($other));
// Comparison with an int casts the object like any PHP object (notice, value 1).
$notice = null;
set_error_handler(function ($no, $str) use (&$notice) { $notice = $str; return true; });
$eqOne = $owner == 1;
$eqStd = new stdClass() == 1;
restore_error_handler();
check('== with int behaves like any object (cast to 1 with a notice)', $eqOne === $eqStd && str_contains((string) $notice, 'could not be converted to int'), (string) $notice);

// ---- Fail-closed WeakMap / WeakReference don't keep owners alive
$wo = OwnedVec::fromArray([1]);
$lease = $wo->borrow();
$wr = WeakReference::create($wo);
$wm = new WeakMap(); $wm[$wo] = 'x';
unset($wo);
same('WeakReference does not keep owner alive', null, $wr->get());
same('WeakMap entry removed', 0, count($wm));
throws('lease sees OwnerDropped after weak-only owner refs', fn () => $lease->count(), 'Ownership\OwnerDroppedException');

// ---- exception classes are ordinary (non-final) LogicException subclasses
// that userland may extend and throw; they carry no handles.
$x = new class('m') extends Ownership\BorrowConflictException {};
check('userland can extend an Ownership exception', $x instanceof Ownership\OwnershipException && $x instanceof LogicException);

$read->release();
$write->release();
done();
