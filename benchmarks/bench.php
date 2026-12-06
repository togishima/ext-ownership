<?php
// One measured run: php bench.php <impl A|B|C> <workload read|write|mixed> <N>
// Prints one JSON line. Run by benchmarks/run.sh, one fresh process per run.
//
// Per run:
//   1. setup (untimed): deterministic input/index/value arrays, and the
//      expected result from an independent reference implementation;
//   2. reset PHP peak usage and the process RSS high-water mark (VmHWM);
//   3. the workload, timed per phase with hrtime(): import, ops, export;
//   4. read peaks, then verify (untimed) against the reference. A mismatch
//      exits non-zero and run.sh aborts: no figure is reported from a wrong run.
//
// The three implementations run the same semantic workload, written out
// separately per implementation (no adapter layer, so A pays no call overhead
// it would not pay in real code). Differences that cannot be avoided are
// listed in RESULTS.md.
declare(strict_types=1);

require __DIR__ . '/lib/PureOwnedVec.php';

const SEED = 20261206;
const READ_SCANS = 10;   // full sum() passes in "read"
const BLOCK = 100;       // ops per lease in "mixed"

[$impl, $workload, $n] = [$argv[1] ?? '', $argv[2] ?? '', (int) ($argv[3] ?? 0)];
if (!in_array($impl, ['A', 'B', 'C'], true) || !in_array($workload, ['read', 'write', 'mixed'], true) || $n < BLOCK) {
    fwrite(STDERR, "usage: bench.php A|B|C read|write|mixed N (N >= " . BLOCK . ")\n");
    exit(2);
}
if ($impl === 'C' && !extension_loaded('ownership')) {
    fwrite(STDERR, "extension 'ownership' is not loaded\n");
    exit(2);
}

final class Ctx
{
    public ?array $input;   // consumed (set to null) by the import phase
    public array $idx;      // N random indices in [0, N)
    public array $vals;     // N random values
    public array $t = [];   // phase => seconds
}

function status_kb(string $key): int
{
    preg_match('/^' . $key . ':\s+(\d+) kB/m', file_get_contents('/proc/self/status'), $m);
    return (int) $m[1];
}

function lap(Ctx $c, string $phase, int $since): int
{
    $now = hrtime(true);
    $c->t[$phase] = ($now - $since) / 1e9;
    return $now;
}

function digest(array $a): string
{
    return md5(implode(',', $a));
}

// ---------------------------------------------------------------- reference
// Straightforward re-statement of each workload's meaning; computes the
// expected accumulator and final payload digest. Never timed.
function reference(string $w, array $data, array $idx, array $vals): array
{
    $n = count($data);
    $acc = 0;
    if ($w === 'read') {
        $total = 0;
        foreach ($data as $x) { $total += $x; }
        $acc = READ_SCANS * $total;
        foreach ($idx as $i) { $acc += $data[$i]; }
    } elseif ($w === 'write') {
        for ($k = 0; $k < $n; $k++) {
            $data[$idx[$k]] = $vals[$k];
            $acc += $data[$n - 1];      // pop returns the last element ...
            $data[$n - 1] = $vals[$k];  // ... and push puts vals[k] in its place
        }
    } else { // mixed
        for ($b = 0; $b < intdiv($n, BLOCK); $b++) {
            for ($j = 0; $j < BLOCK; $j++) {
                $k = $b * BLOCK + $j;
                if ($b % 2 === 0) {
                    $acc += $data[$idx[$k]];
                } else {
                    $data[$idx[$k]] = $vals[$k];
                    $acc += $data[$n - 1];
                    $data[$n - 1] = $vals[$k];
                }
            }
        }
        $total = 0;
        foreach ($data as $x) { $total += $x; }
        $acc += $total;
    }
    return [$acc, digest($data)];
}

// ---------------------------------------------------------------- (A) plain PHP array
// No ownership checks: not safety-equivalent (design §10.1). "move" has no
// analogue and is omitted; the payload is never copied at import.

function A_read(Ctx $c): array
{
    $t = hrtime(true);
    $a = $c->input; $c->input = null;
    $t = lap($c, 'import', $t);
    $acc = 0;
    for ($s = 0; $s < READ_SCANS; $s++) { $acc += array_sum($a); }
    foreach ($c->idx as $i) { $acc += $a[$i]; }
    lap($c, 'ops', $t);
    return [$acc, $a];
}

function A_write(Ctx $c): array
{
    $t = hrtime(true);
    $a = $c->input; $c->input = null;
    $t = lap($c, 'import', $t);
    $acc = 0;
    $idx = $c->idx; $vals = $c->vals; $n = count($idx);
    for ($k = 0; $k < $n; $k++) {
        $a[$idx[$k]] = $vals[$k];
        $acc += array_pop($a);
        $a[] = $vals[$k];
    }
    lap($c, 'ops', $t);
    return [$acc, $a];
}

function A_mixed(Ctx $c): array
{
    $t = hrtime(true);
    $a = $c->input; $c->input = null;
    $t = lap($c, 'import', $t);
    $acc = 0;
    $idx = $c->idx; $vals = $c->vals; $blocks = intdiv(count($idx), BLOCK);
    for ($b = 0; $b < $blocks; $b++) {
        $end = ($b + 1) * BLOCK;
        if ($b % 2 === 0) {
            for ($k = $b * BLOCK; $k < $end; $k++) { $acc += $a[$idx[$k]]; }
        } else {
            for ($k = $b * BLOCK; $k < $end; $k++) {
                $a[$idx[$k]] = $vals[$k];
                $acc += array_pop($a);
                $a[] = $vals[$k];
            }
        }
    }
    $acc += array_sum($a);
    $t = lap($c, 'ops', $t);
    $out = $a; unset($a);
    lap($c, 'export', $t);
    return [$acc, $out];
}

// ---------------------------------------------------------------- (B) pure-PHP ownership
// (C) native extension: identical code shape, different classes.

function B_read(Ctx $c): array { return lease_read(\Bench\Pure\OwnedVec::fromArray(...), $c); }
function C_read(Ctx $c): array { return lease_read(\Ownership\OwnedVec::fromArray(...), $c); }
function B_write(Ctx $c): array { return lease_write(\Bench\Pure\OwnedVec::fromArray(...), $c); }
function C_write(Ctx $c): array { return lease_write(\Ownership\OwnedVec::fromArray(...), $c); }
function B_mixed(Ctx $c): array { return lease_mixed(\Bench\Pure\OwnedVec::fromArray(...), $c); }
function C_mixed(Ctx $c): array { return lease_mixed(\Ownership\OwnedVec::fromArray(...), $c); }

function lease_read(Closure $fromArray, Ctx $c): array
{
    $t = hrtime(true);
    $v = $fromArray($c->input); $c->input = null;
    $t = lap($c, 'import', $t);
    $acc = 0;
    $r = $v->borrow();
    for ($s = 0; $s < READ_SCANS; $s++) { $acc += $r->sum(); }
    foreach ($c->idx as $i) { $acc += $r->get($i); }
    $r->release();
    lap($c, 'ops', $t);
    return [$acc, $v];
}

function lease_write(Closure $fromArray, Ctx $c): array
{
    $t = hrtime(true);
    $v = $fromArray($c->input); $c->input = null;
    $t = lap($c, 'import', $t);
    $acc = 0;
    $idx = $c->idx; $vals = $c->vals; $n = count($idx);
    $w = $v->borrowMut();
    for ($k = 0; $k < $n; $k++) {
        $w->set($idx[$k], $vals[$k]);
        $acc += $w->pop();
        $w->push($vals[$k]);
    }
    $w->release();
    lap($c, 'ops', $t);
    return [$acc, $v];
}

function lease_mixed(Closure $fromArray, Ctx $c): array
{
    $t = hrtime(true);
    $v = $fromArray($c->input); $c->input = null;
    $t = lap($c, 'import', $t);
    $acc = 0;
    $idx = $c->idx; $vals = $c->vals; $blocks = intdiv(count($idx), BLOCK);
    for ($b = 0; $b < $blocks; $b++) {
        $v = $v->move();   // owner churn: one O(1) move per block
        $end = ($b + 1) * BLOCK;
        if ($b % 2 === 0) {
            $r = $v->borrow();
            for ($k = $b * BLOCK; $k < $end; $k++) { $acc += $r->get($idx[$k]); }
            $r->release();
        } else {
            $w = $v->borrowMut();
            for ($k = $b * BLOCK; $k < $end; $k++) {
                $w->set($idx[$k], $vals[$k]);
                $acc += $w->pop();
                $w->push($vals[$k]);
            }
            $w->release();
        }
    }
    $r = $v->borrow();
    $acc += $r->sum();
    $t = lap($c, 'ops', $t);
    $out = $r->toArray();
    $r->release();
    lap($c, 'export', $t);
    return [$acc, $out];
}

// ---------------------------------------------------------------- run
mt_srand(SEED);
$c = new Ctx();
$c->input = [];
$c->idx = [];
$c->vals = [];
for ($k = 0; $k < $n; $k++) {
    $c->input[] = mt_rand(-1000, 1000);
    $c->idx[] = mt_rand(0, $n - 1);
    $c->vals[] = mt_rand(-1000, 1000);
}
[$expAcc, $expDigest] = reference($workload, $c->input, $c->idx, $c->vals);
gc_collect_cycles();

$rssBefore = status_kb('VmRSS');
memory_reset_peak_usage();
if (file_put_contents('/proc/self/clear_refs', '5') === false) {
    fwrite(STDERR, "cannot reset VmHWM via /proc/self/clear_refs\n");
    exit(2);
}
$memBefore = memory_get_usage();

[$acc, $result] = ("{$impl}_{$workload}")($c);

$hwm = status_kb('VmHWM');
$phpPeak = memory_get_peak_usage();

// ---- verification (untimed)
if (is_object($result)) {          // B/C read/write: export the payload now
    $r = $result->borrow();
    $final = $r->toArray();
    $r->release();
} else {
    $final = $result;
}
$ok = $acc === $expAcc && digest($final) === $expDigest && count($final) === $n;
if (!$ok) {
    fwrite(STDERR, "VERIFY FAILED impl=$impl workload=$workload n=$n acc=$acc expected=$expAcc\n");
    exit(1);
}

$t = $c->t + ['export' => 0.0];
echo json_encode([
    'impl' => $impl,
    'workload' => $workload,
    'n' => $n,
    'import_s' => $t['import'],
    'ops_s' => $t['ops'],
    'export_s' => $t['export'],
    'total_s' => $t['import'] + $t['ops'] + $t['export'],
    'php_peak_delta_b' => $phpPeak - $memBefore,   // PHP allocator only; Rust allocations are invisible here
    'rss_hwm_kb' => $hwm,                           // process peak RSS during the workload (setup data included)
    'rss_hwm_delta_kb' => $hwm - $rssBefore,        // ... minus RSS right before the workload
    'verified' => true,
]), "\n";
