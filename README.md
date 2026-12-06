# ext-ownership

A PHP extension, written in Rust with [ext-php-rs](https://github.com/extphprs/ext-php-rs), that adds **Rust-style ownership and borrowing for data it manages**. You can move ownership explicitly, take many shared borrows or one exclusive borrow, and every handle that is no longer valid is refused at runtime. Normal PHP semantics are left alone: assignment, references and GC behave as they always do.

> **Status: experimental, pre-v0.1, not production-ready.** P0–P3 of [`docs/design.md`](docs/design.md) are done. The **performance utility gate (design §10.2 item 5) was not met** in P3. See [Status](#status).

The MVP has one payload type, `Ownership\OwnedVec`, a 64-bit `list<int>` owned by Rust:

```php
use Ownership\OwnedVec;
use Ownership\OwnedVecHelper;

$owner = OwnedVec::fromArray([1, 2, 3]);   // copies the list into Rust (O(n))

$r1 = $owner->borrow();                     // any number of shared borrows ...
$r2 = $owner->borrow();
$r1->sum();                                 // 6
$owner->borrowMut();                        // ... exclude a writer: BorrowConflictException
$r1->release(); $r2->release();             // release() is idempotent; a dropped lease releases itself

$w = $owner->borrowMut();                   // one exclusive borrow
$w->push(4); $w->set(0, 10); $w->pop();
$w->release();

$alias = $owner;                            // ordinary PHP assignment: same owner object
$next  = $owner->move();                    // O(1); old owner and all its aliases are now dead
$alias->borrow();                           // MovedValueException

$total = OwnedVecHelper::withRead($next, fn ($r) => $r->sum());   // acquire -> callback -> finally release
OwnedVecHelper::withWrite($next, fn ($w) => $w->push(5));
```

The guarantee is about **capabilities on the managed data**, not about PHP variables:

- A moved owner is dead through every alias.
- A released lease is dead through every alias and closure capture.
- A lease whose owner was destroyed fails with `OwnerDroppedException`.
- Shared XOR exclusive is enforced across Fibers too.
- `move`, `borrow`, `borrowMut` and `release` are O(1) and never copy the payload.
- No Rust pointer or reference is ever exposed to PHP.

The full API, with PHPDoc, is in [`php/ownership.php.stub.php`](php/ownership.php.stub.php). Ownership-specific exceptions extend `Ownership\OwnershipException extends \LogicException` (`MovedValueException`, `BorrowConflictException`, `ReleasedLeaseException`, `OwnerDroppedException`, `LimitExceededException`, `InternalStateException`), while invalid array inputs, bounds errors, and arithmetic/counter overflows throw the global SPL exceptions `\InvalidArgumentException`, `\OutOfBoundsException`, and `\OverflowException`.

## Non-goals (design §3)

This project does **not**:

- provide compile-time memory safety for PHP or a Rust-equivalent borrow checker;
- turn `$b = $a` into a move, or guarantee that a variable is the unique owner;
- own arbitrary PHP objects, resources, closures or zvals, or make ordinary PHP objects deeply immutable;
- replace PHP's GC or reference counting; it does not support parallel execution, or sharing handles across threads or requests;
- hook Zend VM opcodes, fork PHP, or modify the JIT;
- offer Laravel-specific features or transaction rollback (a write lease does **not** roll back on exception), nor guarantee linear types;
- make ordinary PHP arrays faster. It doesn't: see [Performance](#performance).

## Requirements and build (PHP 8.4 NTS, Linux x86_64)

Supported and tested: PHP **8.4 NTS** on **Linux x86_64** only. P0–P3 ran on PHP 8.4.28 from packages.sury.org on Ubuntu 24.04. ZTS is unsupported. PHP 8.5, macOS and debug-build PHP are not verified (see below).

```sh
# toolchain: Rust stable (tested with rustc 1.100.1) and the PHP headers + libclang for bindgen
sudo apt-get install -y php8.4-cli php8.4-dev clang libclang-dev
curl https://sh.rustup.rs -sSf | sh

# build: pin the PHP that ext-php-rs builds against
export PHP=/usr/bin/php8.4 PHP_CONFIG=/usr/bin/php-config8.4
cargo build --locked --release -p ownership-php
# -> target/release/libownership_php.so
```

The PHP module is named **`ownership`**. Install the artifact under that name, so that `extension=ownership` and Composer's `ext-ownership` requirement resolve:

```sh
sudo cp target/release/libownership_php.so "$(php-config8.4 --extension-dir)/ownership.so"
echo 'extension=ownership' | sudo tee /etc/php/8.4/mods-available/ownership.ini
sudo phpenmod -v 8.4 ownership
php8.4 --ri ownership
```

Loading the renamed file with `extension=ownership` was checked in P3. The `mods-available`/`phpenmod` steps are standard Debian/sury layout and were *not* exercised here: the test suites load the `.so` by path. There are no release artifacts yet (no PECL/PIE package, no prebuilt binaries).

The Composer package in [`php/`](php/) (`ext-ownership/ownership`, PSR-4 `Ownership\` → `php/src/`) provides `OwnedVecHelper::withRead/withWrite`. It requires `ext-ownership`, and on purpose it has **no silent pure-PHP fallback**.

## Running the tests and benchmarks

All commands run from the repository root. Each runner builds what it needs, exits non-zero on any failure, and fails rather than skips when the extension is not loaded.

| What | Command | Last result (logs) |
|---|---|---|
| Rust core: unit, property and compile-fail tests | `cargo test --locked -p ownership-core` | 67 passed (`logs/p3-core-test.log`) |
| PHP integration tests (12 scripts × 3 ini configs, incl. OPcache) | `tests/php/run.sh` (debug) / `tests/php/run.sh --release` | 2034 passed, 0 failed (`logs/p3-php-tests-release.log`, `logs/p2-php-tests.log`) |
| P0 FFI spike regression | `tests/spike/run.sh` | 79 passed |
| php-fpm worker-reuse smoke (needs `php8.4-fpm`) | `tests/fpm/run.sh` / `tests/fpm/run.sh --debug` | 460 passed, 146 requests (`logs/p3-fpm-smoke*.log`, [`docs/p3-fpm-smoke.md`](docs/p3-fpm-smoke.md)) |
| Lint | `cargo clippy --locked -p ownership-php --all-targets -- -D warnings`, `cargo fmt --check` | clean (re-run in P3) |
| Benchmarks (~75 s) | `benchmarks/run.sh` (env: `SIZES`, `RUNS`, `WARMUP`, `CPU`, `OPCACHE_OFF_SIZES`) | regenerates [`benchmarks/RESULTS.md`](benchmarks/RESULTS.md) |

Every script pins `PHP=/usr/bin/php8.4` and `PHP_CONFIG=/usr/bin/php-config8.4`; override them through the environment. The integration tests are plain PHP scripts with a strict runner, not PHPT or PHPUnit, because neither was available (P2 note §5.9).

## Examples

Runnable, self-checking samples live in [`examples/`](examples/). Each prints what it does and exits non-zero if an expectation fails.

| File | Shows |
|---|---|
| [`01_basic.php`](examples/01_basic.php) | `fromArray`, `count`/`get`/`sum`, read lease, `toArray`, `release` |
| [`02_move_and_conflicts.php`](examples/02_move_and_conflicts.php) | `move()` and `isMoved()`, borrow conflicts, idempotent `release()` |
| [`03_helpers.php`](examples/03_helpers.php) | `OwnedVecHelper::withRead/withWrite`, release when the callable throws |
| [`04_exceptions.php`](examples/04_exceptions.php) | the exception tree: `OwnershipException` vs the SPL exceptions |
| [`05_write_lease.php`](examples/05_write_lease.php) | `set`/`push`/`append`/`pop`, atomic `append`, the 1,000,000-element limit |

```sh
cargo build --locked --release -p ownership-php
examples/run.sh                     # OWNERSHIP_SO defaults to target/release/libownership_php.so
php8.4 -d extension=target/release/libownership_php.so examples/01_basic.php   # a single example
```

## Docker verification

[`docker/`](docker/) builds the extension on the official `php:8.4-cli-bookworm` image and runs the examples, the PHP integration suite and the spike suite against it:

```sh
docker compose run --rm verify
```

The image build has not been verified on the authoring machine yet; see [`docker/README.md`](docker/README.md).

## Performance

Measured on this project's dev box (AMD EPYC, 4 vCPU, PHP 8.4.28 NTS, OPcache on, JIT off; full record in [`benchmarks/RESULTS.md`](benchmarks/RESULTS.md)). Times are end-to-end medians of 7 runs, in ms (import + operations + export). **A** is a plain PHP array with no checks. **B** is a pure-PHP ownership class with the same runtime checks ([`benchmarks/lib/PureOwnedVec.php`](benchmarks/lib/PureOwnedVec.php)). **C** is this extension.

| N = 100,000 | A plain array | B pure-PHP ownership | C native | C vs B | C vs A |
|---|---:|---:|---:|---:|---:|
| read (10 × sum + N random get) | 4.76 | 18.19 | 10.48 | 1.74× faster | 2.20× slower |
| write (N × set + pop + push) | 6.95 | 39.74 | 20.67 | 1.92× faster | 2.98× slower |
| mixed (move + lease blocks, export) | 6.35 | 29.67 | 19.66 | 1.51× faster | 3.10× slower |

Read this honestly:

- **The native extension is always slower than a plain PHP array**: 1.7–4.3× slower in every measured cell (N = 10k to 1M). Use it for the guarantees, not for speed.
- At N = 100,000, the native operation phase alone is 2.2–2.5× faster than the pure-PHP baseline. But **importing is slower in C**: `fromArray` takes ~45 ns/element against ~32 ns for the PHP copy in B. **Exporting is O(n) in C**, because `toArray` builds a new PHP array, while it is O(1) copy-on-write in B. End-to-end, C is therefore 1.5–1.9× faster at N = 100,000. That is **below the design's 2× utility target**, and peak process RSS is only 0–3 % lower against the 30 % target. The verdict is **not met**; see [`docs/p3-note.md`](docs/p3-note.md).
- The payload uses 8 bytes per element in Rust against 16 in a packed PHP array. RSS above the process baseline is about 45 % lower for read/write workloads. Rust memory is **invisible to `memory_limit`** and to `memory_get_usage()`.
- Each method call crosses the FFI boundary, so fine-grained `get()` in a loop is dominated by call overhead. Prefer `sum()`-style batch operations.

## Status

| Phase | Result | Notes |
|---|---|---|
| P0 FFI feasibility | green | [`docs/adr/0001-ffi-feasibility.md`](docs/adr/0001-ffi-feasibility.md) |
| P1 pure Rust core | green | [`docs/p1-core-note.md`](docs/p1-core-note.md); `#![forbid(unsafe_code)]` |
| P2 PHP binding | green | [`docs/p2-binding-note.md`](docs/p2-binding-note.md); 3 `unsafe` blocks, all in `ffi::find_class` |
| P3 benchmarks, FPM smoke, packaging | FPM gate green. **Utility gate not met** | [`docs/p3-note.md`](docs/p3-note.md), [`docs/p3-fpm-smoke.md`](docs/p3-fpm-smoke.md), [`benchmarks/RESULTS.md`](benchmarks/RESULTS.md) |

### Known constraints and deviations (from the P0–P2 notes)

- **Scalar arguments are never coerced** (open decision). Even in weak mode, `int` parameters reject `"1"`, `1.0`, `true` and `null` with a `\TypeError` whose message comes from ext-php-rs. The extension behaves as if `strict_types=1`, which is stricter than design §4.5 asked.
- **`==` between two distinct handles of the same class is `true`**, and `<=>` is `0`, whatever the payload or state. `==` is not an ownership or equality API. Use `===` or `spl_object_id`.
- `fromArray`/`append` accept only real lists of real ints: keys `0..n-1` in order, raw `IS_LONG`. References are rejected even when they point to an int. Nothing is coerced.
- **Capacity: 1,000,000 elements per owner** (`LimitExceededException`). There is no aggregate budget. Rust payloads are invisible to `memory_limit`, so a request can hold `owners × 8 MB` outside PHP's accounting (design §11).
- **Hard memory limit**: exceeding PHP's hard limit, by default 2 × `memory_limit`, calls `_exit(137)`. Under FPM that worker dies and is respawned (verified in P3); only the request is lost. Soft `memory_limit` fatals leave ownership state consistent.
- A temporary owner dies right after `->borrow()` returns: `OwnedVec::fromArray($x)->borrow()->sum()` throws `OwnerDroppedException`. Keep the owner in a variable.
- With `zend.exception_ignore_args=0` (the development default), a handle passed as an argument stays alive while an exception trace references it.
- API names differ from design §4.1: `append` (not `appendMany`); `OwnedVec::count/get/sum` were added (each is a temporary shared borrow); the helpers are static methods `OwnedVecHelper::withRead/withWrite`, not functions.
- The Generator bodies returned from scoped helpers run after release, so they see a released lease. A Fiber suspended inside a helper keeps the lease.
- NTS only, one request at a time. Nothing is stored in module globals. Upgrading ext-php-rs (pinned `=0.17.1`) requires re-running `tests/spike` and `tests/php`.

### Not yet verified

PHP 8.5; debug-build PHP (refcount/leak assertions); Valgrind or ASan; JIT on; ZTS; macOS/arm64; long-running FPM soak. No CI is set up yet. All are listed with owners in [`docs/p3-note.md`](docs/p3-note.md).

## Repository layout

```
crates/ownership-core/   pure Rust state machine (no PHP), tests incl. proptest
crates/ownership-php/    cdylib: ext-php-rs binding (vec.rs, error.rs, ffi.rs)
crates/spike/            P0 FFI spike extension
php/                     Composer package (helpers) + IDE stub
tests/php/  tests/spike/  tests/fpm/    integration, spike regression, php-fpm smoke
benchmarks/              A/B/C harness, run.sh, RESULTS.md, results/ (raw JSONL, CSV, JSON)
docs/                    design, ADR, phase notes
logs/                    outputs of the recorded runs
```

## License

`MIT OR Apache-2.0` is declared in `Cargo.toml` as a placeholder. The final license, the project name, and the publication targets (Packagist/PECL/crates.io) are still open (design §8, §15).

The repository is released under the MIT License; see [`LICENSE`](LICENSE).
