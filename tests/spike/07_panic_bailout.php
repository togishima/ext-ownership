<?php
// P0: Rust panic vs PHP exception vs Zend bailout, observed in child processes.
// SPIKE_TRACE=1 makes Drop write "[spike] drop Handle#N" to stderr, so Drop is
// observable even when the request dies before PHP can read the counter.
declare(strict_types=1);
require __DIR__ . '/_lib.php';

function exact_drop_trace(string $err, int $id): array
{
    $target = substr_count($err, "[spike] drop Handle#$id");
    $total = preg_match_all('/\[spike\] drop Handle#\d+/', $err);
    return [$target === 1 && $total === 1, "drops=$target/$total"];
}

// Panic inside a method: must surface as a catchable Error mentioning the panic, not abort.
[$code, $out, $err] = run_child('
    $h = Spike\Handle::create(1);
    try {
        $h->panicNow();
        echo "NO_EXCEPTION_THROWN\n";
    } catch (Throwable $e) {
        echo "CAUGHT ", get_class($e), ": ", $e->getMessage(), "\n";
    }
    echo "after panic id=", $h->id(), " touch=", $h->touch(), "\n";
');
[$dropOk, $dropDetail] = exact_drop_trace($err, 1);
check(
    'panic -> catchable exception, object still usable',
    $code === 0
        && !str_contains($out, 'NO_EXCEPTION_THROWN')
        && preg_match('/^CAUGHT Error: Rust panic: spike panic in Handle#1$/m', $out) === 1
        && str_contains($out, 'after panic id=1 touch=1')
        && $dropOk,
    "exit=$code $dropDetail out=" . one_line($out) . ' err=' . one_line($err)
);

foreach (['0', '1'] as $opc) {
    $ini = ['opcache.enable_cli' => $opc];
    // Uncaught exception: request ends with fatal "Uncaught"; shutdown frees objects.
    [$code, $out, $err] = run_child('$h = Spike\Handle::create(2); throw new Exception("uncaught");', $ini);
    [$dropOk, $dropDetail] = exact_drop_trace($err, 2);
    check("uncaught exception: Drop at shutdown (opcache.enable_cli=$opc)", $code === 255 && str_contains($out . $err, 'Uncaught Exception: uncaught') && $dropOk, "exit=$code $dropDetail err=" . one_line($err));

    // exit() mid-request.
    [$code, $out, $err] = run_child('$h = Spike\Handle::create(3); exit(0);', $ini);
    [$dropOk, $dropDetail] = exact_drop_trace($err, 3);
    check("exit(): Drop at shutdown (opcache.enable_cli=$opc)", $code === 0 && $dropOk, "exit=$code $dropDetail err=" . one_line($err));

    // Bailout: memory_limit exhaustion (E_ERROR, zend_bailout/longjmp).
    [$code, $out, $err] = run_child('$h = Spike\Handle::create(4); $s = []; while (true) { $s[] = str_repeat("x", 1 << 20); }', $ini + ['memory_limit' => '16M']);
    [$dropOk, $dropDetail] = exact_drop_trace($err, 4);
    check("memory_limit bailout: Drop at shutdown (opcache.enable_cli=$opc)", $code === 255 && str_contains($out . $err, 'Allowed memory size') && $dropOk, "exit=$code $dropDetail " . one_line($out) . ' err=' . one_line($err));

    // Bailout while the handle lives in a Fiber frame.
    [$code, $out, $err] = run_child('$f = new Fiber(function () { $h = Spike\Handle::create(5); Fiber::suspend(); }); $f->start(); $s = []; while (true) { $s[] = str_repeat("x", 1 << 20); }', $ini + ['memory_limit' => '16M']);
    [$dropOk, $dropDetail] = exact_drop_trace($err, 5);
    check("bailout with handle in suspended fiber: Drop observed (opcache.enable_cli=$opc)", $code === 255 && str_contains($out . $err, 'Allowed memory size') && $dropOk, "exit=$code $dropDetail out=" . one_line($out) . ' err=' . one_line($err));
}

done();
