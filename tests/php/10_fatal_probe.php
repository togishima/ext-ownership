<?php
// ADR 0001 §6 top open risk: a memory_limit fatal while a borrow is live /
// a native operation is in flight. Every scenario runs in a child process
// and inspects the handles from a shutdown function (which runs after a
// normal fatal error). See docs/p2-binding-note.md §6 for the analysis.
//
// Engine facts this relies on (PHP 8.4.28 as installed, Zend/zend_alloc.c):
// - Exceeding memory_limit (the *soft* limit) does not bail out inside the
//   allocating C/Rust frame: the allocation succeeds, a delayed OOM error is
//   queued and raised at the next VM interrupt, i.e. after the native method
//   has returned.
// - Exceeding the *hard* limit (memory_hard_limit_percent, default 200% of
//   memory_limit, or memory_limit + 1G at >= 1G) calls _exit(137): no
//   shutdown functions, no destructors, no free_obj; the process is gone.
declare(strict_types=1);
require __DIR__ . '/_lib.php';

const PRELUDE = <<<'PHP'
function probe_try(callable $f): string {
    try { $r = $f(); return 'ok' . ($r === null ? '' : ':' . json_encode($r)); }
    catch (Throwable $e) { return get_class($e); }
}
function fill(Ownership\OwnedVec $o, int $n): void {
    $w = $o->borrowMut();
    for ($i = 1; $i <= $n; $i++) { $w->push($i); }   // Rust heap; not counted by memory_limit
    $w->release();
}
PHP;

/** Parses "key=value" lines printed by a child after "SHUTDOWN". */
function shutdown_report(string $out): ?array
{
    $pos = strpos($out, "SHUTDOWN\n");
    if ($pos === false) {
        return null;
    }
    $r = [];
    foreach (explode("\n", trim(substr($out, $pos + 9))) as $line) {
        [$k, $v] = array_pad(explode('=', $line, 2), 2, '');
        $r[$k] = $v;
    }
    return $r;
}

// ---- S1/S2: soft-limit overflow inside toArray() with a live write / read lease
foreach (['write' => 'borrowMut', 'read' => 'borrow'] as $kind => $acquire) {
    $code = PRELUDE . <<<PHP
        \$o = Ownership\\OwnedVec::fromArray([]);
        fill(\$o, 1_000_000);
        \$l = \$o->$acquire();
        \$arr = 'unset';
        register_shutdown_function(function () use (\$o, \$l) {
            ini_set('memory_limit', '-1');
            echo "SHUTDOWN\\n";
            echo "arr=", is_array(\$GLOBALS['arr']) ? 'array' : \$GLOBALS['arr'], "\\n";
            echo "lease.count=", probe_try(fn () => \$l->count()), "\\n";
            echo "lease.sum=", probe_try(fn () => \$l->sum()), "\\n";
            echo "owner.borrowMut=", probe_try(fn () => \$o->borrowMut()), "\\n";
            echo "lease.toArray=", probe_try(fn () => count(\$l->toArray())), "\\n";
            echo "lease.release=", probe_try(fn () => \$l->release()), "\\n";
            echo "lease.count.after=", probe_try(fn () => \$l->count()), "\\n";
            echo "owner.borrowMut.after=", probe_try(function () use (\$o) { \$w = \$o->borrowMut(); \$n = \$w->count(); \$w->release(); return \$n; }), "\\n";
            echo "owner.move=", probe_try(fn () => \$o->move()->count()), "\\n";
        });
        \$arr = \$l->toArray();   // 1M-element PHP array, ~16 MB > memory_limit=10M, < hard limit 20M
        echo "AFTER\\n";
        PHP;
    [$exit, $out, $err] = run_child($code, ['memory_limit' => '10M']);
    $rep = shutdown_report($out);
    same("S-$kind: exit status 255 (ordinary fatal, no crash)", 255, $exit);
    check("S-$kind: fatal is the memory_limit error", str_contains($err, 'Allowed memory size of 10485760 bytes exhausted'), one_line($err));
    check("S-$kind: statement after toArray never ran", !str_contains($out, 'AFTER'));
    check("S-$kind: shutdown function ran", $rep !== null, one_line($out));
    same("S-$kind: fatal raised after toArray returned, before assignment", 'unset', $rep['arr'] ?? null);
    same("S-$kind: lease still active and readable", 'ok:1000000', $rep['lease.count'] ?? null);
    same("S-$kind: payload intact", 'ok:500000500000', $rep['lease.sum'] ?? null);
    same("S-$kind: borrow still enforced (writer refused)", 'Ownership\BorrowConflictException', $rep['owner.borrowMut'] ?? null);
    same("S-$kind: toArray works again once memory is available", 'ok:1000000', $rep['lease.toArray'] ?? null);
    same("S-$kind: release works", 'ok', $rep['lease.release'] ?? null);
    same("S-$kind: released lease refused", 'Ownership\ReleasedLeaseException', $rep['lease.count.after'] ?? null);
    same("S-$kind: no leaked borrow: writer acquirable after release", 'ok:1000000', $rep['owner.borrowMut.after'] ?? null);
    same("S-$kind: owner movable afterwards", 'ok:1000000', $rep['owner.move'] ?? null);
}

// ---- S3: hard-limit overflow inside toArray(): the process exits immediately
$code = PRELUDE . <<<'PHP'
    $o = Ownership\OwnedVec::fromArray([]);
    fill($o, 1_000_000);
    $w = $o->borrowMut();
    register_shutdown_function(function () { echo "SHUTDOWN\n"; });
    $arr = $w->toArray();   // ~16 MB > hard limit 12M (200% of 6M)
    echo "AFTER\n";
    PHP;
[$exit, $out, $err] = run_child($code, ['memory_limit' => '6M']);
same('S-hard: exit status 137 (_exit in zend_mm_hard_limit_error)', 137, $exit);
check('S-hard: hard-limit message', str_contains($err, 'Hard memory limit of 12582912 bytes exhausted'), one_line($err));
check('S-hard: no shutdown functions, nothing after', !str_contains($out, 'SHUTDOWN') && !str_contains($out, 'AFTER'), one_line($out));

// ---- S4: fatal in user code while a write lease is live
$code = PRELUDE . <<<'PHP'
    $o = Ownership\OwnedVec::fromArray([1, 2, 3]);
    $w = $o->borrowMut();
    $w->push(4);
    register_shutdown_function(function () use ($o, $w) {
        ini_set('memory_limit', '-1');
        echo "SHUTDOWN\n";
        echo "w.toArray=", probe_try(fn () => $w->toArray()), "\n";
        echo "o.borrow=", probe_try(fn () => $o->borrow()), "\n";
        echo "w.release=", probe_try(fn () => $w->release()), "\n";
        echo "o.sum=", probe_try(fn () => $o->sum()), "\n";
    });
    $junk = [];
    for (;;) { $junk[] = str_repeat('x', 100_000); }
    PHP;
[$exit, $out, $err] = run_child($code, ['memory_limit' => '8M']);
$rep = shutdown_report($out);
same('S-user: exit 255', 255, $exit);
same('S-user: write lease intact with prior writes', 'ok:[1,2,3,4]', $rep['w.toArray'] ?? null);
same('S-user: borrow still exclusive', 'Ownership\BorrowConflictException', $rep['o.borrow'] ?? null);
same('S-user: release works', 'ok', $rep['w.release'] ?? null);
same('S-user: owner usable after release', 'ok:10', $rep['o.sum'] ?? null);

// ---- S5: acquisitions in a loop until OOM: every committed borrow is reachable
foreach (['-1' => [255, 'Allowed memory size'], '100' => [137, 'Hard memory limit']] as $pct => [$wantExit, $wantMsg]) {
    $code = PRELUDE . <<<'PHP'
        $o = Ownership\OwnedVec::fromArray([1, 2, 3]);
        $leases = [];
        register_shutdown_function(function () use ($o) {
            ini_set('memory_limit', '-1');
            echo "SHUTDOWN\n";
            echo "held=", count($GLOBALS['leases']), "\n";
            echo "borrowMut.before=", probe_try(fn () => $o->borrowMut()), "\n";
            foreach ($GLOBALS['leases'] as $l) { $l->release(); }
            echo "borrowMut.after=", probe_try(function () use ($o) { $o->borrowMut()->release(); return 'acquired'; }), "\n";
        });
        for (;;) { $leases[] = $o->borrow(); }
        PHP;
    [$exit, $out, $err] = run_child($code, ['memory_limit' => '4M', 'memory_hard_limit_percent' => $pct]);
    $rep = shutdown_report($out);
    same("S-loop(hard=$pct): exit status", $wantExit, $exit);
    check("S-loop(hard=$pct): message", str_contains($err, $wantMsg), one_line($err));
    if ($wantExit === 255) {
        check('S-loop: many leases were held', (int) ($rep['held'] ?? 0) > 1000, 'held=' . ($rep['held'] ?? '?'));
        same('S-loop: readers block the writer', 'Ownership\BorrowConflictException', $rep['borrowMut.before'] ?? null);
        same('S-loop: releasing every reachable lease frees the owner (no orphan borrow)', 'ok:"acquired"', $rep['borrowMut.after'] ?? null);
    } else {
        check('S-loop(hard): no shutdown', $rep === null);
    }
}

// ---- S6: append() of a large valid list under a small memory_limit
// (a) The PHP list fits: append completes. Its Rust allocation is invisible to
//     memory_limit, which is the accounting gap of design §11.
$code = PRELUDE . <<<'PHP'
    $o = Ownership\OwnedVec::fromArray([]);
    $w = $o->borrowMut();
    $list = range(1, 500_000);
    $before = memory_get_usage();
    $w->append($list);
    $after = memory_get_usage();
    unset($list);
    $chunk = range(1, 1000);
    while ($w->count() + 1000 <= 1_000_000) { $w->append($chunk); }
    echo "count=", $w->count(), "\n";
    echo "php_usage_delta_append=", $after - $before, "\n";
    echo "limit=", ini_get('memory_limit'), " peak=", memory_get_peak_usage(), "\n";
    PHP;
[$exit, $out, $err] = run_child($code, ['memory_limit' => '16M']);
same('S-append(a): completes', 0, $exit);
check('S-append(a): 1,000,000 elements held in Rust under memory_limit=16M', str_contains($out, 'count=1000000'), one_line($out . $err));
check('S-append(a): append adds ~0 bytes to PHP memory accounting', (bool) preg_match('/php_usage_delta_append=(\d+)/', $out, $m) && (int) $m[1] < 4096, one_line($out));
// (b) Building the list overflows the soft limit: the fatal fires before
//     append() is entered; the payload is unchanged and the lease intact.
$code = PRELUDE . <<<'PHP'
    $o = Ownership\OwnedVec::fromArray([1, 2, 3]);
    $w = $o->borrowMut();
    register_shutdown_function(function () use ($o, $w) {
        ini_set('memory_limit', '-1');
        echo "SHUTDOWN\n";
        echo "w.toArray=", probe_try(fn () => $w->toArray()), "\n";
        echo "w.release=", probe_try(fn () => $w->release()), "\n";
        echo "o.count=", probe_try(fn () => $o->count()), "\n";
    });
    $w->append(range(1, 1_000_000));
    PHP;
[$exit, $out, $err] = run_child($code, ['memory_limit' => '12M']);
$rep = shutdown_report($out);
same('S-append(b): exit 255', 255, $exit);
same('S-append(b): payload unchanged (append never ran)', 'ok:[1,2,3]', $rep['w.toArray'] ?? null);
same('S-append(b): release works', 'ok', $rep['w.release'] ?? null);
same('S-append(b): owner usable', 'ok:3', $rep['o.count'] ?? null);

// ---- S7: uncaught Ownership exception is a normal fatal; state stays consistent
$code = PRELUDE . <<<'PHP'
    $o = Ownership\OwnedVec::fromArray([1]);
    $w = $o->borrowMut();
    register_shutdown_function(function () use ($o, $w) {
        echo "SHUTDOWN\n";
        echo "w.release=", probe_try(fn () => $w->release()), "\n";
        echo "o.borrow=", probe_try(function () use ($o) { $o->borrow()->release(); return 'acquired'; }), "\n";
    });
    $o->borrow();
    PHP;
[$exit, $out, $err] = run_child($code);
$rep = shutdown_report($out);
same('S-uncaught: exit 255', 255, $exit);
check('S-uncaught: message', str_contains($err, 'Uncaught Ownership\BorrowConflictException'), one_line($err));
same('S-uncaught: release in shutdown', 'ok', $rep['w.release'] ?? null);
same('S-uncaught: borrow after release', 'ok:"acquired"', $rep['o.borrow'] ?? null);
done();
