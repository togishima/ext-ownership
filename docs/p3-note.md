# P3 completion note: benchmarks, php-fpm smoke, packaging

- Date: 2026-12-06
- Scope: design.md §9.3 (FPM smoke), §10, §12 P3, §13, plus the P3 task spec.
- Status:
  - **FPM release gate: green.**
  - **Utility gate (design §10.2 item 5): NOT MET** at N = 100,000.
  - Packaging docs: done.
- Code changes: **none** to `crates/ownership-core`, `crates/ownership-php`, `php/` or `Cargo.lock`. P3 only added files under `benchmarks/`, `tests/fpm/`, `docs/`, `logs/` and `README.md`. The release `.so` used for every P3 measurement has sha256 `c9405663ef5f95a4d657e7f4377e4b0baccdd7d1f8b27552693209ba6baa42cd`.

## 1. What was added

| Path | Contents |
|---|---|
| `benchmarks/run.sh` | End-to-end runner. It builds the release extension, records the environment, runs every (impl, workload, N) cell as fresh processes (2 warm-up + 7 measured, A/B/C interleaved, pinned with `taskset -c 3`), aborts on any verification failure, and regenerates `RESULTS.md` |
| `benchmarks/bench.php` | One measured run, printed as one JSON line. Setup (seeded data + independent reference result) is untimed. VmHWM and PHP peak are reset at workload start, the phases (import / ops / export) are timed with `hrtime`, and verification against the reference (accumulator + md5 of the final payload) is untimed |
| `benchmarks/lib/PureOwnedVec.php` | Baseline **B**: pure-PHP owner/lease classes with the same runtime checks as the extension. Its header lists what it does *not* mirror |
| `benchmarks/env.php`, `benchmarks/report.php` | Environment record (from a process with the benchmark's ini), and the report generator. Every number in `RESULTS.md` is computed from `results/raw.jsonl` |
| `benchmarks/RESULTS.md`, `benchmarks/results/` | Generated report, plus `raw.jsonl` (252 verified runs), `summary.csv`, `summary.json`, `env-opcache-{on,off}.json` |
| `tests/fpm/` | php-fpm smoke: `run.sh`, `smoke.php`, `app.php`, `fcgi.php`. See `docs/p3-fpm-smoke.md` |
| `README.md` | What it is, non-goals, build/install, how to run every suite, performance, status, known constraints |
| `logs/p3-*.log` | Outputs of the recorded P3 runs (§6) |

## 2. Benchmark outcome and utility verdict

Environment: AMD EPYC 9D25 (4 vCPU), 7.7 GiB RAM, Ubuntu 24.04.5, kernel 7.0.0-44, PHP 8.4.28 NTS non-debug (sury), `php -n`, OPcache on (`opcache.enable_cli=1`), JIT off (`opcache.jit=disable`, buffer 0), `memory_limit=2G`, rustc 1.100.1, ext-php-rs 0.17.1, release build. A secondary pass at N = 100,000 ran with OPcache off.

The workloads are the same for A, B and C (`bench.php`):

- **read**: import, then under one read lease 10 × `sum()` + N random `get()`.
- **write**: import, then under one write lease N × (`set`, `pop`, `push`).
- **mixed**: import, then N/100 blocks. Each block does a `move()`, then alternates between a read lease (100 `get`) and a write lease (100 × `set`/`pop`/`push`). Then `sum()`, then export with `toArray()`.

**Verdict at N = 100,000** (primary configuration; copied from `benchmarks/RESULTS.md`, run 2026-12-06T05:23:08Z):

| Workload | B / C end-to-end time | B / C ops phase only | Peak RSS, C vs B (negative = C lower) | RSS above baseline, C vs B | Gate |
|---|---:|---:|---:|---:|---|
| read | 1.74× | 2.45× | −3.2 % | −44.6 % | fail |
| write | 1.92× | 2.26× | −2.8 % | −45.9 % | fail |
| mixed | 1.51× | 2.22× | −0.1 % | +0.4 % | fail |

**The utility gate is not met.** The criterion is ≥ 2× median end-to-end speed-up **or** ≥ 30 % lower peak RSS on at least one primary workload. No workload reaches either.

How the verdict was read, so the figures cannot be cherry-picked:

- The verdict uses **end-to-end time** (import + ops + export) and **absolute process peak RSS** (VmHWM reset at workload start, so it includes the interpreter and the index/value arrays both implementations hold).
- Two less strict readings would pass, and they are reported here, not used:
  - The **ops phase alone** is 2.2–2.5× faster.
  - **RSS above the pre-workload baseline** is ~45 % lower for read/write.
- Picking either one after seeing the data would be choosing the favourable number (design §10.2 item 6). Whether the design *meant* one of them is a question for the maintainer.
- Other cells that clear 2× and are **not** used for the verdict:
  - the OPcache-off pass, write at 100k: 2.13×;
  - N = 1,000,000: read 2.18×, write 2.03×.
- Write at 100k (1.92×; min–max of C 20.36–22.88 ms, of B 38.78–41.22 ms) is close to the threshold. A different run could land on either side. An earlier full run on the same day, with identical harness code (its `RESULTS.md` was overwritten by the final run), gave 1.71× / 1.92× / 1.53× for read / write / mixed, the same verdict.

Where the time goes (100k, medians in ms; A / B / C):

| | import | ops | export | total |
|---|---:|---:|---:|---:|
| read | 0.00 / 3.19 / 4.51 | 4.74 / 14.76 / 6.02 | — | 4.76 / 18.19 / 10.48 |
| write | 0.00 / 3.10 / 4.50 | 6.94 / 36.49 / 16.11 | — | 6.95 / 39.74 / 20.67 |
| mixed | 0.00 / 3.22 / 4.63 | 6.34 / 26.31 / 11.83 | 0.00 / 0.00 / 3.17 | 6.35 / 29.67 / 19.66 |

- **Import is slower in C than in B.** It takes ~45 ns/element in `fromArray` (raw-zval type check per element, then a copy into a Rust `Vec`), against ~32 ns for B's PHP `foreach` copy. On the read workload, import is 43 % of C's total. The cause inside `fromArray` was not profiled.
- **Export is O(n) in C and O(1) in B.** C's `toArray` builds a new PHP array; B returns its array copy-on-write. That costs 3.2 ms at 100k on mixed.
- **Every implementation is slower than a plain array (A).** C is 1.7–4.3× slower than A in every cell, and B is 3.3–6.6× slower. The per-call FFI cost dominates the random `get` / `set` loops.
- **Memory.** C's payload is 8 bytes/element in Rust, against 16 for B's packed PHP array. C's PHP-side peak (`memory_get_peak_usage`) is ~0, because Rust allocations are invisible to it. Process peak RSS barely differs because the interpreter (~20 MB) and the setup arrays dominate it at 100k. In mixed, C's `toArray` creates a full PHP array, so it loses even the above-baseline advantage.

**About baseline B (important for interpreting the verdict).**

- Design §10.1/§10.2 describe B as "the original article's approach, adapted to similar guarantees", and expect C's advantage over a *copy-heavy* pure-PHP baseline.
- The B written here is the cheapest honest pure-PHP variant:
  - It copies once at import, which validates the input and strips references.
  - It does **not** deep-copy on `borrow()`. For a validated `list<int>` there are no references to cut, and PHP's copy-on-write already isolates snapshots.
- A copy-on-borrow B would be slower on lease-heavy workloads (mixed takes ~1,000 leases and 1,000 moves at 100k). It was **not** implemented or measured, and the original article's code was not read or reused (license not checked).
- So this verdict is against a strong baseline. Whether to add a copy-heavy B variant is open.

**What this means for §12's go/no-go.** Design §12 says: "If the performance target is not met, reconsider the use case / API." P3 does not make that decision. The options visible from the data are listed only as input:

- reduce `fromArray` per-element cost, which is profiling work;
- add batch operations so loops stay native (design §7 Phase 2 already says fine-grained getters are FFI-bound);
- re-scope the value claim to guarantees + memory (8 vs 16 B/element, payload invisible to `memory_limit`, which is both a benefit and a risk);
- measure against a copy-heavy B.

**Bugs found by the benchmarks: none.** All 252 measured runs (plus all warm-ups) of both full runs verified against the independent reference. There were no crashes, no wrong results, and no unexpected exceptions, including at the 1,000,000-element capacity limit (`fromArray` of exactly 1M elements, then `pop`-before-`push` keeps the size ≤ 1M). The slow `fromArray` is a performance finding, not a correctness bug.

### Harness deviations from design §10.1 (explicit)

- **Scenarios.** The task's three workloads at N = 10k / 100k / 1M were run. These §10.1 rows were **not** run as separate scenarios: import/export at 10 and 1k elements; move/acquire/release-only; nested shared acquire with 1/2/100 leases; repeated get/push at 1k/100k calls. Import, export and lease/move churn are timed as phases inside the three workloads.
- **No p95.** With 7 runs per cell, a nearest-rank p95 equals the max. Min–max is reported instead.
- **No native allocation/copy instrumentation.** The O(1) claim for move/acquire/release (design §10.2 item 2) rests on code review and the P1/P2 tests, not on a P3 measurement.
- **Process peak RSS comes from `/proc/self/status` VmHWM**, reset via `/proc/self/clear_refs` at workload start. `/usr/bin/time` is not installed. With this method the peak covers the workload rather than the whole process lifetime.
- **The extension is loaded in A and B processes too**, so every process has the same binary image. A runs no ownership code.
- In mixed, **A has no move/lease steps** (no analogue). A is reported for context and never treated as safety-equivalent.

## 3. php-fpm smoke (design §9.3 release gate)

Green. Details are in `docs/p3-fpm-smoke.md`.

- `php8.4-fpm 8.4.28` was installed from sury. The pool is static with 2 workers and `pm.max_requests=0`, driven over FastCGI by a PHP client.
- 146 requests: 30 sequential mixed, 24 `hold`, a 40-connection burst, 6 fatal paths + 18 follow-ups, 2 hard-limit kills + 6 follow-ups, and 20 final requests.
- **460 checks passed, 0 failed**, on both the release and the debug build of the extension.
- **No cross-request leakage.** Each request starts with no globals or statics and an identical object-store state. Worker RSS stays flat over 12 requests per worker, each abandoning an 8 MB payload with live leases.
- **Workers survive** all catchable errors, an uncaught ownership exception, and every soft `memory_limit` fatal from the P2 probe. The ownership state seen in shutdown is consistent.
- **Hard limit** (`_exit(137)`): only that worker dies, and the master respawns it at once. This resolves P2 note §9 item 4 (respawn measured) and the FPM part of item 6 / ADR §6.

## 4. Packaging

- Root `README.md` written.
- Installing the artifact as `ownership.so` and loading it with `extension=ownership` was checked (`php -n -d extension_dir=<tmp> -d extension=ownership`; `--ri ownership` reports version 0.0.0). This resolves P2 note §9 item 9 in documentation. There is no install script and no release artifact.
- The `==`-is-always-true behaviour (P2 note §9 item 8) is stated in the README.
- Not done: Docker build, CI workflows, LICENSE file, PECL/PIE/Packagist packaging, or a version bump. None of them was in the P3 task, and name and license are open decisions (design §15).

## 5. Remaining release risks and open decisions

These are listed, not resolved:

1. **Exception hierarchy (open decision, needs an ADR).** As built, `OwnershipException extends \RuntimeException`, with namespaced `OutOfBounds`/`Overflow`/`InvalidArray`/`LimitExceeded` classes. Design §6.3 has `LogicException` and the global SPL classes. `catch (\OutOfBoundsException)` does not catch ours. This is P2 note §5.1/§9.1. **Not decided in P3.**
2. **Scalar coercion (open decision).** `int` parameters reject `"1"`, `1.0`, `true` and `null` even in weak mode (ext-php-rs behaviour), and the extension never converts anything itself. Design §4.5 asks for PHP calling rules. The choice is between implementing weak-mode coercion in `ffi.rs` and recording strict-only behaviour in an ADR (P2 note §5.5/§9.1). **Not decided in P3.**
3. **PHP 8.5: not verified.** Only 8.4.28 is installed. Re-run `tests/spike`, `tests/php`, `tests/fpm` and `benchmarks` with `PHP`/`PHP_CONFIG` (and `FPM`) pointed at 8.5. Re-read test 10's results, not just the count: a build without delayed OOM changes which path S-hard/S-read/S-write take (P2 note §9.5).
4. **Debug-build PHP: not verified.** A `--enable-debug` PHP would check refcounts and report leaks at request end. Nothing here has run under one. ("Debug build" elsewhere in P3 means the *extension's* Cargo debug profile.)
5. **Valgrind / ASan: not run.** Design §9.3 and gate 3 ("no crash, UAF, double free") currently rest on the test suites and RSS observation only. Neither tool is installed.
6. **Utility gate not met** (§2). Per design §12, the API/use case should be reconsidered before a v0.1 on performance grounds.
7. **Native memory accounting.** Rust payloads are invisible to `memory_limit`, and there is no aggregate budget (design §11, P2 note §9.3). The FPM smoke shows they are freed at request end, but not that a single request is bounded.
8. **Hard-limit `_exit(137)`** costs one request plus a worker respawn under FPM (now measured). The mitigation is headroom only.
9. **JIT on: not tested** (P3 pinned it off). **ZTS, macOS/arm64: unsupported or untested.**
10. **No CI.** Design §9.3's matrix (fmt/clippy, 8.4/8.5 × debug/release, OPcache/JIT, FPM, memory checks) does not exist yet. Every result so far is from this one dev box.
11. **ext-php-rs internals relied on** (P2 note §9.7). Any upgrade from `=0.17.1` must re-run all suites.
12. **FPM coverage gaps:** no long soak, no `pm.max_requests > 0` recycling, no `dynamic`/`ondemand`, no non-root pool user, no web server in front.
13. Name, license and publication target are undecided (design §15).

Design §12's go/no-go for v0.1 needs every §10.2 gate. As of P3:

| Gate | Status |
|---|---|
| Correctness | green (tests) |
| Complexity | by code review; no instrumentation |
| Native safety | no Valgrind/ASan |
| Compatibility | FPM green; no CI, no 8.5 |
| Utility | **not met** |
| Honesty | README publishes the slower-than-array and boundary costs |

On this evidence **v0.1 is not ready**. That is a status statement; the release decision belongs to the maintainer.

## 6. Commands and results of this phase (all executed on 2026-12-06)

| Command | Result | Log |
|---|---|---|
| `benchmarks/run.sh` | exit 0; 252 measured runs, all verified; RESULTS.md regenerated | `logs/p3-bench-run.log` |
| `tests/fpm/run.sh` | 460 passed, 0 failed | `logs/p3-fpm-smoke.log` |
| `tests/fpm/run.sh --debug` | 460 passed, 0 failed | `logs/p3-fpm-smoke-debug.log` |
| `tests/php/run.sh --release` | 2061 passed, 0 failed (unchanged from P2) | `logs/p3-php-tests-release.log` |
| `cargo test --locked -p ownership-core` | 67 passed | `logs/p3-core-test.log` |
| `tests/spike/run.sh` | 77 passed, 0 failed | `logs/p3-spike-regression.log` |
| `cargo clippy --locked -p ownership-php --all-targets -- -D warnings`, `cargo fmt -p ownership-php -p ownership-core --check` | clean | — |
| `apt-get install -y php8.4-fpm` | installed; service start refused by `policy-rc.d` (expected, not used) | `logs/p3-apt-fpm.log` |

## 7. Recommended next PRs

1. ADRs for the two open decisions (exception hierarchy, scalar coercion). These are maintainer decisions.
2. CI skeleton: fmt/clippy/core tests, `tests/php` ×3 configs, `tests/fpm`, and a benchmark smoke (`SIZES=10000 RUNS=3`) that checks verification only, not timings.
3. A memory-check job: Valgrind on `tests/php`, or a debug-build PHP + ASan-built extension.
4. A PHP 8.5 run of all suites.
5. Profile `fromArray` and `toArray` (the two phases where C loses to B), and decide on the §12 utility re-scoping, optionally adding a copy-heavy B variant to the benchmarks.
