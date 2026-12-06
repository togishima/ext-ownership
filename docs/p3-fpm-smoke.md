# P3: php-fpm smoke test (design §9.3 release gate)

- Date: 2026-12-06
- Result: **green**. 460 checks passed, 0 failed, 146 FastCGI requests. Run against the release build and the debug build of the extension, with identical results.
- Code: `tests/fpm/run.sh` (runner), `tests/fpm/smoke.php` (driver and checks), `tests/fpm/app.php` (served script), `tests/fpm/fcgi.php` (FastCGI client)
- Logs: `logs/p3-fpm-smoke.log` (release), `logs/p3-fpm-smoke-debug.log` (debug), `logs/p3-apt-fpm.log` (install)

## 1. Setup

| Item | Value |
|---|---|
| Package | `php8.4-fpm 8.4.28-3+debsuryorg24.04.1+1` (packages.sury.org), installed with `apt-get install -y php8.4-fpm`. Same PHP build as the CLI used in P0–P2 |
| Binary | `/usr/sbin/php-fpm8.4`, `PHP 8.4.28 (fpm-fcgi) (NTS)` |
| Service | Not used. The package's `invoke-rc.d` start was refused by the container's `policy-rc.d` (`logs/p3-apt-fpm.log`), which is expected. `run.sh` starts a private master in the foreground instead |
| Master flags | `php-fpm8.4 -F -R -n -y <tmp>/php-fpm.conf -d extension=<target>/libownership_php.so -d zend_extension=opcache -d opcache.enable=1 -d opcache.jit=disable -d memory_limit=128M -d display_errors=0 -d log_errors=1 -d zend.assertions=-1` |
| Why `-R` | This container runs everything as root, and FPM refuses root workers without `--allow-to-run-as-root`. In a real deployment the pool would get its own `user`/`group` |
| Pool | `pm = static`, `pm.max_children = 2`, **`pm.max_requests = 0`** (workers are never recycled, so every worker serves many requests), `request_terminate_timeout = 60s`, `catch_workers_output = yes`, unix socket `listen` in a fresh `mktemp -d` directory, plus an access log |
| Client | `tests/fpm/fcgi.php`: a ~100-line FastCGI responder client in PHP (BEGIN_REQUEST/PARAMS/STDIN; reads STDOUT/STDERR/END_REQUEST). No web server or `cgi-fcgi` is needed. A response counts as *complete* only if `FCGI_END_REQUEST` arrived |

The worker pids are read from `/proc/*/stat` (children of the master pid), and are compared before and after each phase.

## 2. What the served script does (`?case=`)

Each response starts with a `meta` block, captured before the scenario allocates anything:

- worker pid, `VmRSS`, `memory_get_usage()`;
- `extension_loaded('ownership')`;
- whether `$GLOBALS['held']` exists (it is set by an earlier `hold` request);
- a function-`static` counter, which must be 1;
- the `spl_object_id` of a freshly created `OwnedVec`, which must be the same in every request.

| Case | Exercises |
|---|---|
| `basic` (`seq`=i) | `fromArray` with a per-request value, two readers (`sum`, `get`), writer refused while reading, release, `borrowMut` + `push`/`set`/`pop`/`toArray`, move refused while writing, released-lease use refused, alias + `move()`, alias refused after the move, sum on the new owner. The driver compares against expected values computed from `seq`, so a stale value from another request would show as a mismatch |
| `errors` | 13 catchable error paths, each mapped to its exact class: `MovedValue`, `BorrowConflict`, `ReleasedLease`, `OwnerDropped`, `OutOfBounds` (index, empty pop), `Overflow` (sum), `InvalidArray`, `LimitExceeded` (1,000,001 elements), `TypeError`, private constructor `Error`, clone `Error`, serialize `Exception` |
| `hold` | Leaves behind, at request end: a 1,000,000-element Rust payload (~7.6 MiB, filled with `push`) with a **live write lease**, plus a small owner with two **live read leases**, all referenced from `$GLOBALS` and a `static` |
| `probe` | Only the `meta` block |
| `uncaught` | Uncaught `BorrowConflictException` while a write lease is live (P2 probe S7) |
| `soft_oom_write` / `soft_oom_read` | 1M payload, a live write/read lease, `ini_set('memory_limit','10M')`, then `toArray()` (~16 MiB): soft overflow (P2 probe S1/S2) |
| `user_oom` | `memory_limit=8M` fatal in user code (`str_repeat` loop) with a live write lease holding writes (S4) |
| `lease_flood` | `borrow()` in a loop until the 4M soft limit (S5) |
| `append_oom` | `range(1, 1_000_000)` overflows 12M before `append()` is entered (S6b) |
| `hard_oom` | `memory_limit=6M` (hard limit 12M), then `toArray()` of 1M elements: `_exit(137)` (S3) |
| `lease_flood_hard` | `memory_hard_limit_percent=100`, `memory_limit=4M`, lease loop: `_exit(137)` (S5 hard) |

The fatal cases register a shutdown function that raises the limit and then probes the handles: lease readable, borrow still enforced, release works, writer acquirable afterwards, owner movable. It prints the results as JSON into the same response.

## 3. Phases and results

| # | Phase | Requests | Result |
|---|---|---|---|
| 1 | Sequential mix (`basic`, `errors`, `hold`, `probe`, `basic`) ×6 | 30 | All correct. Each worker served 15 requests. Every response came from one of the two initial workers. Every request started clean: no `$GLOBALS['held']`, the static counter was 1, and the fresh-owner object id was identical every time |
| 2 | 24 × `hold` in a row (each request abandons an 8 MB payload and three live leases) | 24 | Start-of-request RSS per worker, release build: worker A `18820 kB` ×12, worker B `21292 kB` ×12, both **perfectly flat**. Debug build: `21904` ×12 and `19324` ×12. A leaked payload would add ~7.6 MiB per request (~90 MiB per worker here). The check requires growth below 1 MiB from the 3rd hold request on |
| 3 | Burst: 40 connections opened and all 40 requests written before any response is read (30 `basic`, 10 `errors`) | 40 | All complete and correct. Served only by the initial workers; no worker replaced |
| 4 | Fatal error paths: `uncaught`, `soft_oom_write`, `soft_oom_read`, `user_oom`, `lease_flood`, `append_oom`, each followed by 3 `basic` | 6 + 18 | Each fatal: HTTP 500, complete response, the expected fatal message on FastCGI stderr, and the shutdown report shows **consistent ownership state** (same values as the P2 CLI probe). For example, in `soft_oom_*` the fatal fires after `toArray` returns but before assignment, the payload sum is 500000500000, the writer is refused until release, and `borrowMut` and `move` succeed afterwards. `lease_flood` held more than 1000 leases, and releasing them freed the owner. **The worker that served the fatal was still alive and in the pool, no worker was replaced**, and the following `basic` requests were correct |
| 5 | Hard limit: `hard_oom`, `lease_flood_hard`, each followed by 3 `basic` | 2 + 6 | Each: no `END_REQUEST`, no shutdown output (the worker `_exit(137)`ed mid-request). Exactly one worker pid disappeared and one new pid appeared (master respawn). The following requests were correct |
| 6 | Final sequential round (`basic` / `errors`) | 20 | All correct; no worker replaced |
| 7 | FPM master log | — | Exactly 2 child exits, both `exited with code 137` (the two hard-limit cases). No signal, SIGSEGV, SIGABRT or core dump. Access log: 144 entries = 146 requests − the 2 killed mid-request |

**Totals:** 146 requests (well over the required 20 sequential requests plus a burst), 460 checks, 0 failures, in both builds. The debug-build run is slower (~25 s; the `hold` fill loop runs 1M unoptimized `push` calls) but its results match.

Example master log lines (release run, `logs/p3-fpm-smoke.log`):

```
WARNING: [pool smoke] child 45816 said into stderr: "Hard memory limit of 12582912 bytes exhausted (tried to allocate 16781312 bytes) in …/tests/fpm/app.php on line 186"
WARNING: [pool smoke] child 45816 exited with code 137 after 2.281628 seconds from start
NOTICE: [pool smoke] child 45824 started
```

An earlier identical release run (not kept) passed 460/460 too. In that run, one worker's start-of-request RSS was 7,764 kB higher at its last `hold` request than at its first (10,972 → 18,736 kB over 12 requests); the other worker's was unchanged. That run printed only first and last values, so it does not show whether this was one step or gradual. A per-request leak would have been ~90 MB, so this is far too small for one; a one-time allocator high-water step (glibc keeping a freed 8 MB `Vec` in its heap after raising its dynamic mmap threshold) fits, but it was not proven. The check was then changed to print the full series and to judge the plateau from the 3rd request on. In both kept runs the series is flat from the first `hold` request.

## 4. What this shows and what it does not

Shown, for PHP 8.4.28 NTS (sury) php-fpm with OPcache on and JIT off:

- Workers are reused across requests, and no ownership state crosses a request boundary. Owners and leases abandoned at request end (including a live write lease on an 8 MB payload) are freed with the request: RSS stays flat. This closes the ADR 0001 §6 item "php-fpm request reuse" and P2 note §9 item 6 (FPM part).
- A worker survives every catchable error path, an uncaught ownership exception, and all soft `memory_limit` fatals from the P2 probe. The ownership state seen from shutdown functions is consistent, exactly as in the CLI probe.
- The hard-limit `_exit(137)` (P2 note §9 item 4) kills only the worker that hit it. The master logs it and respawns immediately, so the next requests are served. The cost is one lost request and one worker restart, and nothing is freed by PHP (the OS reclaims the process). The only mitigation remains a larger margin between `memory_limit` and real usage. Rust payloads are invisible to `memory_limit` (P2 note §6), so the hard limit is reached only through PHP-side allocations such as `toArray`.

Not shown:

- Long-running soak (hours, or millions of requests), `pm = dynamic`/`ondemand`, `pm.max_requests > 0` recycling, and multiple pools.
- A web server in front of FPM. FastCGI is driven directly.
- A non-root pool user.
- PHP 8.5, debug-build PHP, Valgrind/ASan under FPM, and JIT (it is disabled here).
- Aggregate per-worker native memory budgeting. A single request can still hold up to the per-owner limit times the number of owners in Rust memory, outside `memory_limit` (design §11, open).

## 5. How to run

```sh
sudo apt-get install -y php8.4-fpm     # once
tests/fpm/run.sh                       # release build of the extension
tests/fpm/run.sh --debug               # debug build
```

The runner exits non-zero if any check fails, the socket never appears, or the driver crashes. It prints the FPM master log and the access-log request count at the end.
