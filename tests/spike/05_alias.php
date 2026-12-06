<?php
// P0: PHP assignment aliases one Rust value (object handle semantics); no copy.
declare(strict_types=1);
require __DIR__ . '/_lib.php';

use Spike\Handle;

$a = Handle::create(1);
$b = $a;
check('alias is the same object', $a === $b && spl_object_id($a) === spl_object_id($b));
$b->touch();
$b->touch();
check('mutation through alias visible via original', $a->touch() === 3);

function mutate(Handle $h): void { $h->touch(); }
mutate($a);
check('by-value parameter shares the Rust value', $b->touch() === 5);

$arr = [$a, $a];
$arr[0]->touch();
check('array elements alias the same value', $arr[1]->touch() === 7 && $a->touch() === 8);

$w = WeakReference::create($a);
$b2 = drops();
unset($a, $b, $arr);
check('WeakReference does not keep Rust value alive', $w->get() === null && drops() - $b2 === 1);

$m = new WeakMap();
$k = Handle::create(2);
$m[$k] = 'meta';
$b2 = drops();
unset($k);
check('WeakMap key does not keep Rust value alive', count($m) === 0 && drops() - $b2 === 1);

done();
