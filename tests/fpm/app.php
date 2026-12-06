<?php
// Script served by the php-fpm smoke pool (tests/fpm/run.sh). One scenario per
// request, chosen by ?case=. Normal cases print one JSON object. Fatal cases
// print a JSON report from a shutdown function, after the fatal error.
//
// Every response includes the worker pid, its RSS and PHP memory usage, and
// whether anything from an earlier request is visible, so the driver can
// check worker reuse, survival and cross-request leakage.
declare(strict_types=1);

use Ownership\OwnedVec;

header('Content-Type: application/json');

function rss_kb(): int
{
    preg_match('/^VmRSS:\s+(\d+) kB/m', (string) file_get_contents('/proc/self/status'), $m);
    return (int) $m[1];
}

/** Request-scoped static: must start at 0 in every request. */
function request_counter(): int
{
    static $n = 0;
    return ++$n;
}

function meta(): array
{
    return [
        'pid' => getmypid(),
        'rss_kb' => rss_kb(),
        'php_mem' => memory_get_usage(),
        'ext' => extension_loaded('ownership'),
        'leftover_global' => isset($GLOBALS['held']),
        'static_counter' => request_counter(),
        'fresh_owner_id' => spl_object_id(OwnedVec::fromArray([1])),
    ];
}

function attempt(callable $f): string
{
    try {
        $r = $f();
        return 'ok' . ($r === null ? '' : ':' . json_encode($r));
    } catch (Throwable $e) {
        return get_class($e);
    }
}

function fill(OwnedVec $o, int $n): void
{
    $w = $o->borrowMut();
    for ($i = 1; $i <= $n; $i++) { $w->push($i); }   // Rust heap; invisible to memory_limit
    $w->release();
}

function report(array $r): void
{
    echo json_encode($r + ['meta' => meta()]), "\n";
}

/** Registers a shutdown report; $probes are evaluated after the fatal. */
function on_shutdown(array $probes): void
{
    register_shutdown_function(static function () use ($probes) {
        ini_set('memory_limit', '-1');
        $out = ['shutdown' => true];
        foreach ($probes as $k => $f) {
            $out[$k] = attempt($f);
        }
        report($out);
    });
}

$case = $_GET['case'] ?? 'basic';
$start = meta();   // taken before the scenario allocates anything

switch ($case) {
    case 'probe':
        report(['start' => $start]);
        break;

    case 'basic': // create, borrow, mutate, move; result checked by the driver
        $seq = $_GET['seq'] ?? '0';
        $o = OwnedVec::fromArray([1, 2, 3, (int) $seq]);
        $r1 = $o->borrow();
        $r2 = $o->borrow();
        $res = ['sum_two_readers' => $r1->sum() + $r2->sum(), 'get0' => $r1->get(0)];
        $res['writer_while_reading'] = attempt(fn () => $o->borrowMut());
        $r1->release();
        $r2->release();
        $w = $o->borrowMut();
        $w->push(10);
        $w->set(0, 100);
        $res['popped'] = $w->pop();
        $w->push(20);
        $res['after_write'] = $w->toArray();
        $res['move_while_writing'] = attempt(fn () => $o->move());
        $w->release();
        $res['released_lease_use'] = attempt(fn () => $w->count());
        $alias = $o;
        $next = $o->move();
        $res['moved'] = $o->isMoved();
        $res['alias_after_move'] = attempt(fn () => $alias->borrow());
        $res['next_sum'] = $next->sum();
        report($res + ['start' => $start]);
        break;

    case 'hold': // leave owners + live leases + an 8 MB Rust payload at request end
        $big = OwnedVec::fromArray([]);
        fill($big, 1_000_000);
        $GLOBALS['held'] = [
            'big' => $big,
            'bigw' => $big->borrowMut(),
            'small' => $s = OwnedVec::fromArray(range(1, 1000)),
            'reads' => [$s->borrow(), $s->borrow()],
        ];
        static $keep;
        $keep = $GLOBALS['held'];
        report(['held' => true, 'start' => $start, 'rss_after_fill_kb' => rss_kb()]);
        break;

    case 'errors': // every catchable error path, then the worker must keep serving
        $o = OwnedVec::fromArray([1, 2, 3]);
        $res = [];
        $m = OwnedVec::fromArray([1]);
        $m->move();
        $res['moved'] = attempt(fn () => $m->borrow());
        $r = $o->borrow();
        $res['conflict'] = attempt(fn () => $o->borrowMut());
        $r->release();
        $res['released'] = attempt(fn () => $r->sum());
        $res['out_of_bounds'] = attempt(fn () => $o->get(99));
        $big = OwnedVec::fromArray([PHP_INT_MAX, 1]);
        $res['overflow'] = attempt(fn () => $big->sum());
        $res['invalid_array'] = attempt(fn () => OwnedVec::fromArray([1, '2']));
        $res['limit'] = attempt(fn () => OwnedVec::fromArray(array_fill(0, 1_000_001, 0)));
        $res['type_error'] = attempt(fn () => $o->get('x'));
        $res['construct'] = attempt(fn () => new OwnedVec());
        $res['clone'] = attempt(fn () => clone $o);
        $res['serialize'] = attempt(fn () => serialize($o));
        $d = OwnedVec::fromArray([1, 2]);
        $dl = $d->borrow();
        unset($d);
        $res['owner_dropped'] = attempt(fn () => $dl->sum());
        $res['empty_pop'] = attempt(function () { $e = OwnedVec::fromArray([]); $w = $e->borrowMut(); return $w->pop(); });
        report($res + ['start' => $start]);
        break;

    case 'uncaught': // uncaught Ownership exception with a live write lease (S7)
        $o = OwnedVec::fromArray([1]);
        $w = $o->borrowMut();
        on_shutdown([
            'w.release' => fn () => $w->release(),
            'o.borrow' => function () use ($o) { $o->borrow()->release(); return 'acquired'; },
        ]);
        $o->borrow();   // BorrowConflictException, uncaught
        break;

    case 'soft_oom_write': // P2 probe S1/S2: soft memory_limit overflow inside toArray()
    case 'soft_oom_read':
        $o = OwnedVec::fromArray([]);
        fill($o, 1_000_000);
        $l = $case === 'soft_oom_write' ? $o->borrowMut() : $o->borrow();
        $arr = 'unset';
        on_shutdown([
            'arr' => fn () => is_array($GLOBALS['arr']) ? 'array' : $GLOBALS['arr'],
            'lease.sum' => fn () => $l->sum(),
            'owner.borrowMut' => fn () => $o->borrowMut(),
            'lease.release' => fn () => $l->release(),
            'owner.borrowMut.after' => function () use ($o) { $w = $o->borrowMut(); $n = $w->count(); $w->release(); return $n; },
            'owner.move' => fn () => $o->move()->count(),
        ]);
        ini_set('memory_limit', '10M');   // ~16 MB array: over 10M, under the 20M hard limit
        $arr = $l->toArray();
        echo "AFTER\n";
        break;

    case 'hard_oom': // P2 probe S3: hard limit inside toArray() -> _exit(137)
        $o = OwnedVec::fromArray([]);
        fill($o, 1_000_000);
        $w = $o->borrowMut();
        register_shutdown_function(function () { echo "SHUTDOWN\n"; });
        ini_set('memory_limit', '6M');    // hard limit 12M < ~16 MB array
        $arr = $w->toArray();
        echo "AFTER\n";
        break;

    case 'user_oom': // P2 probe S4: fatal in user code with a live write lease
        $o = OwnedVec::fromArray([1, 2, 3]);
        $w = $o->borrowMut();
        $w->push(4);
        on_shutdown([
            'w.toArray' => fn () => $w->toArray(),
            'o.borrow' => fn () => $o->borrow(),
            'w.release' => fn () => $w->release(),
            'o.sum' => fn () => $o->sum(),
        ]);
        ini_set('memory_limit', '8M');
        $junk = [];
        for (;;) { $junk[] = str_repeat('x', 100_000); }

    case 'lease_flood': // P2 probe S5 (soft): acquire read leases until OOM
    case 'lease_flood_hard': // P2 probe S5 (memory_hard_limit_percent=100): _exit(137)
        $o = OwnedVec::fromArray([1, 2, 3]);
        $leases = [];
        on_shutdown([
            'held' => fn () => count($GLOBALS['leases']),
            'borrowMut.before' => fn () => $o->borrowMut(),
            'release_all' => function () { foreach ($GLOBALS['leases'] as $l) { $l->release(); } },
            'borrowMut.after' => function () use ($o) { $o->borrowMut()->release(); return 'acquired'; },
        ]);
        if ($case === 'lease_flood_hard') {
            ini_set('memory_hard_limit_percent', '100');
        }
        ini_set('memory_limit', '4M');
        for (;;) { $leases[] = $o->borrow(); }

    case 'append_oom': // P2 probe S6(b): building the list overflows before append()
        $o = OwnedVec::fromArray([1, 2, 3]);
        $w = $o->borrowMut();
        on_shutdown([
            'w.toArray' => fn () => $w->toArray(),
            'w.release' => fn () => $w->release(),
            'o.count' => fn () => $o->count(),
        ]);
        ini_set('memory_limit', '12M');
        $w->append(range(1, 1_000_000));
        break;

    default:
        http_response_code(400);
        report(['error' => "unknown case $case"]);
}
