<?php
// Extension load, class shape, stub ↔ extension consistency, exception hierarchy.
declare(strict_types=1);
require __DIR__ . '/_lib.php';
require __DIR__ . '/_reflect.php';

use Ownership\{OwnedVec, VecReadLease, VecWriteLease};

check('extension loaded', extension_loaded('ownership'));
check('runtime is PHP 8.4 NTS', PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 4 && !PHP_ZTS, PHP_VERSION);
printf("INFO  opcache %s, exception_ignore_args=%s\n",
    function_exists('opcache_get_status') && opcache_get_status(false) !== false ? 'on' : 'off',
    ini_get('zend.exception_ignore_args'));

foreach ([OwnedVec::class, VecReadLease::class, VecWriteLease::class] as $c) {
    $rc = new ReflectionClass($c);
    check("$c is final", $rc->isFinal());
    check("$c is not cloneable (Reflection)", !$rc->isCloneable());
    check("$c is not instantiable (Reflection)", !$rc->isInstantiable());
    check("$c constructor is private", $rc->getConstructor()?->isPrivate() === true);
    check("$c declares no properties", $rc->getProperties() === []);
    check("$c is not JsonSerializable/Stringable/Countable/ArrayAccess/Traversable",
        $rc->getInterfaceNames() === [], implode(',', $rc->getInterfaceNames()));
    check("$c has no __toString/__debugInfo/__serialize/__unserialize/__clone/__get/__set/__call",
        !array_filter(['__toString', '__debugInfo', '__serialize', '__unserialize', '__sleep', '__wakeup',
            '__clone', '__get', '__set', '__isset', '__unset', '__call', '__invoke'], fn ($m) => $rc->hasMethod($m)));
}

// Stub ↔ extension: the hand-written stub must declare exactly what the
// extension registers (design §4.1 "stub and implementation must match").
$stub = realpath(__DIR__ . '/../../php/ownership.php.stub.php');
$cmd = [PHP_BINARY, '-n', __DIR__ . '/_reflect.php', '--stub', $stub];
$p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$json = stream_get_contents($pipes[1]);
$err = stream_get_contents($pipes[2]);
fclose($pipes[1]); fclose($pipes[2]);
$rc = proc_close($p);
$fromStub = json_decode($json, true);
check('stub loads without the extension', $rc === 0 && is_array($fromStub), one_line($err));
$fromExt = json_decode(json_encode(api_dump()), true);
foreach (OWNERSHIP_CLASSES as $c) {
    $a = $fromExt[$c] ?? null;
    $b = $fromStub[$c] ?? null;
    check("stub matches extension: $c", $a === $b,
        $a === $b ? '' : 'ext=' . json_encode($a) . ' stub=' . json_encode($b));
}
$extClasses = (new ReflectionExtension('ownership'))->getClassNames();
sort($extClasses);
$expectedClasses = OWNERSHIP_CLASSES;
sort($expectedClasses);
same('extension registers exact set of classes (no extra/stale classes)', $expectedClasses, $extClasses);

// Exception hierarchy (design §6.3: OwnershipException extends \LogicException;
// bounds, overflow and invalid-array use global SPL exceptions).
$excs = ['MovedValueException', 'BorrowConflictException', 'ReleasedLeaseException',
    'OwnerDroppedException', 'LimitExceededException', 'InternalStateException'];
same('OwnershipException parent', 'LogicException', get_parent_class('Ownership\OwnershipException'));
foreach ($excs as $e) {
    $fq = "Ownership\\$e";
    same("$e parent", 'Ownership\OwnershipException', get_parent_class($fq));
    check("$e is a \\LogicException", is_subclass_of($fq, LogicException::class));
    check("$e is not a \\RuntimeException", !is_subclass_of($fq, RuntimeException::class));
    $x = new $fq('m', 7);
    check("$e is constructible with message/code", $x->getMessage() === 'm' && $x->getCode() === 7);
}
foreach (['InvalidArrayException', 'OutOfBoundsException', 'OverflowException'] as $removed) {
    check("Ownership\\$removed is not registered", !class_exists("Ownership\\$removed", false));
}

// A thrown custom Ownership exception carries file/line of the PHP call site.
$moved = OwnedVec::fromArray([]);
$moved->move();
$lineCustom = __LINE__ + 1;
$ec = throws('mapped custom exception thrown', fn () => $moved->count(), 'Ownership\MovedValueException');
check('custom exception file/line point at the PHP caller', $ec?->getFile() === __FILE__ && $ec?->getLine() === $lineCustom,
    ($ec?->getFile() ?? '') . ':' . ($ec?->getLine() ?? ''));
check('custom exception code is 0', $ec?->getCode() === 0);
// Regression: with ext-php-rs's #[php_class] create_object the exceptions had
// file '', line 0 and an empty trace. They are now plain LogicException subclasses.
check('custom exception has a stack trace through the native method',
    ($ec?->getTrace()[0]['function'] ?? null) === 'count' && ($ec?->getTrace()[0]['class'] ?? null) === OwnedVec::class);

// A thrown global SPL exception also carries file/line/code/trace of the PHP call site.
$o = OwnedVec::fromArray([]);
$lineSpl = __LINE__ + 1;
$e = throws('mapped SPL exception thrown', fn () => $o->get(0), 'OutOfBoundsException');
check('SPL exception file/line point at the PHP caller', $e?->getFile() === __FILE__ && $e?->getLine() === $lineSpl,
    ($e?->getFile() ?? '') . ':' . ($e?->getLine() ?? ''));
check('SPL exception code is 0', $e?->getCode() === 0);
check('SPL exception has a stack trace through the native method',
    ($e?->getTrace()[0]['function'] ?? null) === 'get' && ($e?->getTrace()[0]['class'] ?? null) === OwnedVec::class);
check('exception serializes like any exception', is_string(serialize(new Ownership\MovedValueException('x'))));
done();
