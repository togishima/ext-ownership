<?php
// P0: extension loads; class is final, uncloneable, non-serializable, has no
// dynamic properties; it cannot be extended.
declare(strict_types=1);
require __DIR__ . '/_lib.php';

use Spike\Handle;

check('extension loaded', extension_loaded('ownership-spike'), 'php ' . PHP_VERSION . ', ZTS=' . (PHP_ZTS ? 'yes' : 'no'));
check('class registered', class_exists(Handle::class));

$r = new ReflectionClass(Handle::class);
check('internal class', $r->isInternal());
check('final (Reflection::isFinal)', $r->isFinal());
check('not cloneable (Reflection::isCloneable)', !$r->isCloneable());
// ZEND_ACC_NOT_SERIALIZABLE = 1<<29, ZEND_ACC_NO_DYNAMIC_PROPERTIES = 1<<13 (zend_compile.h, 8.4).
// Reflection does not expose ce_flags, so these two are verified by behaviour in 03_*.php.
$ctor = $r->getConstructor();
check('constructor is private', $ctor !== null && $ctor->isPrivate(), $ctor ? implode(' ', Reflection::getModifierNames($ctor->getModifiers())) : 'none');
check('no declared properties', $r->getProperties() === [], json_encode(array_map(fn($p) => $p->getName(), $r->getProperties())));

// Extending a final class is a compile-time fatal error: run it in a child.
[$code, $out, $err] = run_child('class Sub extends Spike\Handle {} echo "defined\n";');
check('extending is a fatal error', $code !== 0 && str_contains($out . $err, 'cannot extend final class'), "exit=$code " . one_line($out . $err));

// Anonymous subclass, same expectation.
[$code, $out, $err] = run_child('$x = new class extends Spike\Handle {}; echo "defined\n";');
check('anonymous subclass is a fatal error', $code !== 0 && str_contains($out . $err, 'final class'), "exit=$code " . one_line($out . $err));

done();
