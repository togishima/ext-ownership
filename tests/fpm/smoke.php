<?php
// php-fpm smoke driver (design §9.3 release gate). Talks FastCGI directly to
// the pool started by tests/fpm/run.sh and checks:
//   - correct responses over many sequential requests and a concurrent burst;
//   - worker reuse (pm.max_requests=0, static pool) with no cross-request
//     state leakage (globals, statics, object store, borrow state, Rust heap);
//   - workers survive every catchable error path and the soft memory_limit
//     fatals of the P2 probe, with consistent ownership state in shutdown;
//   - the hard-limit cases (_exit(137)) kill only that worker, the master
//     respawns it, and service continues.
// Usage: php smoke.php <socket> <app.php> <master pid> <fpm error log>
declare(strict_types=1);

require __DIR__ . '/fcgi.php';

[$sock, $app, $master, $fpmLog] = [$argv[1], $argv[2], (int) $argv[3], $argv[4]];
$pass = $fail = 0;
$requests = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $label, $ok || $detail === '' ? '' : "  [$detail]");
}

function same(string $label, mixed $exp, mixed $got): void
{
    check($label, $exp === $got, 'expected ' . json_encode($exp) . ', got ' . json_encode($got));
}

/** @return int[] sorted pids of the master's children */
function workers(int $master): array
{
    $pids = [];
    foreach (glob('/proc/[0-9]*/stat') as $f) {
        $stat = @file_get_contents($f);
        if ($stat !== false && preg_match('/^\d+ \(.*\) \S (\d+)/', $stat, $m) && (int) $m[1] === $master) {
            $pids[] = (int) basename(dirname($f));
        }
    }
    sort($pids);
    return $pids;
}

function json_body(array $r): ?array
{
    foreach (array_reverse(explode("\n", trim($r['body']))) as $line) {
        if (str_starts_with($line, '{')) {
            return json_decode($line, true);
        }
    }
    return null;
}

function req(string $case, string $extra = ''): array
{
    global $sock, $app, $requests;
    $requests++;
    $r = fcgi_get($sock, $app, "case=$case$extra");
    $r['json'] = json_body($r);
    return $r;
}

function expected_basic(int $seq): array
{
    return [
        'sum_two_readers' => 2 * (6 + $seq),
        'get0' => 1,
        'writer_while_reading' => 'Ownership\BorrowConflictException',
        'popped' => 10,
        'after_write' => [100, 2, 3, $seq, 20],
        'move_while_writing' => 'Ownership\BorrowConflictException',
        'released_lease_use' => 'Ownership\ReleasedLeaseException',
        'moved' => true,
        'alias_after_move' => 'Ownership\MovedValueException',
        'next_sum' => 125 + $seq,
    ];
}

const EXPECTED_ERRORS = [
    'moved' => 'Ownership\MovedValueException',
    'conflict' => 'Ownership\BorrowConflictException',
    'released' => 'Ownership\ReleasedLeaseException',
    'out_of_bounds' => 'OutOfBoundsException',
    'overflow' => 'OverflowException',
    'invalid_array' => 'InvalidArgumentException',
    'limit' => 'Ownership\LimitExceededException',
    'type_error' => 'TypeError',
    'construct' => 'Error',
    'clone' => 'Error',
    'serialize' => 'Exception',
    'owner_dropped' => 'Ownership\OwnerDroppedException',
    'empty_pop' => 'OutOfBoundsException',
];

/** Common per-response checks: no state visible from earlier requests. */
function clean_start(string $label, ?array $j, ?int &$freshId): bool
{
    $s = $j['start'] ?? $j['meta'] ?? null;
    $ok = $s !== null && $s['ext'] === true && $s['leftover_global'] === false && $s['static_counter'] === 1;
    if ($ok && isset($j['start'])) {
        $freshId ??= $s['fresh_owner_id'];
        $ok = $s['fresh_owner_id'] === $freshId;
    }
    check("$label: fresh request state (no globals/statics/objects from earlier requests)", $ok, json_encode($s));
    return $ok;
}

function check_normal(string $label, array $r, ?int &$freshId, ?int $seq = null): void
{
    $j = $r['json'];
    check("$label: complete response, HTTP 200", $r['complete'] && $r['status'] === 200, "status={$r['status']} complete=" . var_export($r['complete'], true) . ' stderr=' . substr($r['stderr'], 0, 200));
    clean_start($label, $j, $freshId);
    $case = substr($label, 0, (int) strpos($label . '#', '#'));
    if ($case === 'basic') {
        $got = array_intersect_key($j ?? [], expected_basic(0));
        same("$label: results", expected_basic((int) $seq), $got);
    } elseif ($case === 'errors') {
        same("$label: every error path maps to its exception", EXPECTED_ERRORS, array_intersect_key($j ?? [], EXPECTED_ERRORS));
    } elseif ($case === 'hold') {
        same("$label: held", true, $j['held'] ?? null);
    }
}

$freshId = null;
$initial = workers($master);
echo "master $master, workers ", implode(',', $initial), "\n";
same('pool has 2 static workers', 2, count($initial));

// ------------------------------------------------------------ 1. sequential mix
echo "== sequential requests\n";
$cycle = ['basic', 'errors', 'hold', 'probe', 'basic'];
$servedBy = [];
for ($i = 0; $i < 30; $i++) {
    $case = $cycle[$i % count($cycle)];
    $r = req($case, "&seq=$i");
    check_normal("$case#$i", $r, $freshId, $i);
    $servedBy[$r['json']['meta']['pid'] ?? 0][] = $i;
}
ksort($servedBy);
echo 'served by: ', json_encode(array_map('count', $servedBy)), "\n";
check('sequential: every response came from an initial worker (reuse, no respawn)', array_diff(array_keys($servedBy), $initial) === [], json_encode(array_keys($servedBy)));
check('sequential: workers were reused (some pid served >= 10 requests)', max(array_map('count', $servedBy)) >= 10);

// ------------------------------------------------------------ 2. Rust heap is freed between requests
echo "== 24 x hold (each leaves a 1,000,000-element payload + live leases at request end)\n";
$rss = [];
for ($i = 0; $i < 24; $i++) {
    $r = req('hold');
    check_normal("hold#leak$i", $r, $freshId);
    $m = $r['json']['meta'] ?? [];
    $rss[$m['pid'] ?? 0][] = $r['json']['start']['rss_kb'] ?? 0;
}
foreach ($rss as $pid => $series) {
    printf("worker %d: start-of-request RSS over %d hold requests (kB): %s\n", $pid, count($series), implode(' ', $series));
    // A leaked 1M-element payload is ~7.6 MiB, so a per-request leak would add
    // ~7.6 MiB per request. A one-time step (allocator high-water: glibc keeps
    // a freed 8 MiB Vec in its heap after raising its mmap threshold) is not a
    // leak, so judge the plateau: from the 3rd hold request on, RSS must stay flat.
    $plateau = max(array_slice($series, 2)) - $series[2];
    check("worker $pid: RSS flat after the first 2 hold requests (growth {$plateau} kB < 1 MiB over " . (count($series) - 2) . ' more; a leak would add ~7.6 MiB each)', count($series) >= 6 && $plateau < 1024, "plateau growth={$plateau}kB");
}

// ------------------------------------------------------------ 3. burst
echo "== burst: 40 concurrent connections (all requests sent before any response is read)\n";
$socks = [];
for ($i = 0; $i < 40; $i++) {
    $case = $i % 4 === 3 ? 'errors' : 'basic';
    $socks[$i] = [$case, fcgi_send($sock, $app, "case=$case&seq=" . (1000 + $i))];
    $requests++;
}
$burstPids = [];
foreach ($socks as $i => [$case, $s]) {
    $r = fcgi_read($s);
    $r['json'] = json_body($r);
    check_normal("$case#burst$i", $r, $freshId, 1000 + $i);
    $burstPids[$r['json']['meta']['pid'] ?? 0] = true;
}
check('burst: served only by the initial workers', array_diff(array_keys($burstPids), $initial) === [], json_encode(array_keys($burstPids)));
same('burst: no worker was replaced', $initial, workers($master));

// ------------------------------------------------------------ 4. error paths that end the request with a fatal
echo "== fatal error paths (worker must survive)\n";
$fatal = [
    'uncaught' => [
        'stderr' => 'Uncaught Ownership\BorrowConflictException',
        'expect' => ['w.release' => 'ok', 'o.borrow' => 'ok:"acquired"'],
    ],
    'soft_oom_write' => [
        'stderr' => 'Allowed memory size of 10485760 bytes exhausted',
        'expect' => [
            'arr' => 'ok:"unset"', 'lease.sum' => 'ok:500000500000',
            'owner.borrowMut' => 'Ownership\BorrowConflictException', 'lease.release' => 'ok',
            'owner.borrowMut.after' => 'ok:1000000', 'owner.move' => 'ok:1000000',
        ],
    ],
    'soft_oom_read' => [
        'stderr' => 'Allowed memory size of 10485760 bytes exhausted',
        'expect' => [
            'arr' => 'ok:"unset"', 'lease.sum' => 'ok:500000500000',
            'owner.borrowMut' => 'Ownership\BorrowConflictException', 'lease.release' => 'ok',
            'owner.borrowMut.after' => 'ok:1000000', 'owner.move' => 'ok:1000000',
        ],
    ],
    'user_oom' => [
        'stderr' => 'Allowed memory size of 8388608 bytes exhausted',
        'expect' => ['w.toArray' => 'ok:[1,2,3,4]', 'o.borrow' => 'Ownership\BorrowConflictException', 'w.release' => 'ok', 'o.sum' => 'ok:10'],
    ],
    'lease_flood' => [
        'stderr' => 'Allowed memory size of 4194304 bytes exhausted',
        'expect' => ['borrowMut.before' => 'Ownership\BorrowConflictException', 'release_all' => 'ok', 'borrowMut.after' => 'ok:"acquired"'],
    ],
    'append_oom' => [
        'stderr' => 'Allowed memory size of 12582912 bytes exhausted',
        'expect' => ['w.toArray' => 'ok:[1,2,3]', 'w.release' => 'ok', 'o.count' => 'ok:3'],
    ],
];
foreach ($fatal as $case => $spec) {
    $before = workers($master);
    $r = req($case);
    $j = $r['json'];
    check("$case: complete response with HTTP 500", $r['complete'] && $r['status'] === 500, "status={$r['status']} complete=" . var_export($r['complete'], true));
    check("$case: fatal reported on FastCGI stderr", str_contains($r['stderr'], $spec['stderr']), substr($r['stderr'], 0, 300));
    check("$case: shutdown report present", ($j['shutdown'] ?? false) === true, substr($r['body'], 0, 300));
    same("$case: ownership state consistent after the fatal", $spec['expect'], array_intersect_key($j ?? [], $spec['expect']));
    if ($case === 'lease_flood') {
        check('lease_flood: many leases were held', (int) substr($j['held'] ?? 'ok:0', 3) > 1000, (string) ($j['held'] ?? '?'));
    }
    $pid = $j['meta']['pid'] ?? 0;
    check("$case: worker $pid still alive and in the pool", in_array($pid, workers($master), true) && in_array($pid, $before, true));
    same("$case: no worker was replaced", $before, workers($master));
    for ($k = 0; $k < 3; $k++) {
        check_normal("basic#after-$case-$k", req('basic', '&seq=' . (2000 + $k)), $freshId, 2000 + $k);
    }
}

// ------------------------------------------------------------ 5. hard limit: _exit(137) kills the worker; master respawns
echo "== hard memory limit (process exits; expected respawn)\n";
foreach (['hard_oom', 'lease_flood_hard'] as $case) {
    $before = workers($master);
    $r = req($case);
    check("$case: no complete response (worker exited mid-request)", !$r['complete'] && !str_contains($r['body'], 'SHUTDOWN') && !str_contains($r['body'], 'AFTER'), "status={$r['status']} body=" . substr($r['body'], 0, 120));
    $after = $before;
    for ($t = 0; $t < 50 && ($after === $before || count($after) < 2); $t++) {
        usleep(100_000);
        $after = workers($master);
    }
    $gone = array_values(array_diff($before, $after));
    $new = array_values(array_diff($after, $before));
    check("$case: exactly one worker replaced (" . json_encode($gone) . ' -> ' . json_encode($new) . ')', count($gone) === 1 && count($new) === 1 && count($after) === 2);
    for ($k = 0; $k < 3; $k++) {
        check_normal("basic#after-$case-$k", req('basic', '&seq=' . (3000 + $k)), $freshId, 3000 + $k);
    }
}

// ------------------------------------------------------------ 6. final sequential round
echo "== final sequential round\n";
$final = workers($master);
for ($i = 0; $i < 20; $i++) {
    $case = $i % 4 === 1 ? 'errors' : 'basic';
    check_normal("$case#final$i", req($case, '&seq=' . (4000 + $i)), $freshId, 4000 + $i);
}
same('final: no worker replaced during the final round', $final, workers($master));

// ------------------------------------------------------------ 7. master log
$log = (string) file_get_contents($fpmLog);
preg_match_all('/child (\d+) exited (.*)$/m', $log, $ex, PREG_SET_ORDER);
$exits = array_map(fn ($m) => trim($m[2]), $ex);
echo "fpm log child exits: ", json_encode($exits), "\n";
same('fpm log: exactly 2 worker exits (the two hard-limit cases)', 2, count($exits));
check('fpm log: every exit is "with code 137"', $exits !== [] && array_filter($exits, fn ($e) => !str_starts_with($e, 'with code 137')) === [], json_encode($exits));
check('fpm log: no signal / segfault / core dump', !preg_match('/SIGSEGV|SIGABRT|SIGBUS|core dumped|exited on signal/', $log));

echo "requests sent: $requests\n";
echo "-- $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
