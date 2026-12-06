# P2 completion note: `ownership-php` (PHP extension binding)

- Date: 2026-12-06
- Scope: design.md §4, §6.2, §6.3, §9.2, §12 P2, plus the P2 task spec. **P3 (benchmarks, packaging) was not started.**
- Status: **green**. Everything listed in §7 was built and run. Deviations from the design are listed in §5. None of them is silent.
- `crates/ownership-core` was **not modified**: no semantic change and no API addition. See §8.

## 1. What was built

| Path | Contents |
|---|---|
| `crates/ownership-php/` | cdylib on `ext-php-rs = "=0.17.1"` (same pin as the P0 spike) and `ownership-core`. PHP module name `ownership`; artifact `target/{debug,release}/libownership_php.so` |
| `crates/ownership-php/src/vec.rs` | `Ownership\OwnedVec`, `Ownership\VecReadLease`, `Ownership\VecWriteLease` (no `unsafe`) |
| `crates/ownership-php/src/error.rs` | exception classes (registered in MINIT) and the single core-error → exception mapping (no `unsafe`) |
| `crates/ownership-php/src/ffi.rs` | the only raw-zval / Zend-globals code: `find_class` (3 `unsafe` blocks) and `list_of_ints` (safe API, raw type checks) |
| `php/composer.json`, `php/src/OwnedVecHelper.php` | Composer package `ext-ownership/ownership`, PSR-4 `Ownership\` → `php/src/`, `require: ext-ownership` |
| `php/ownership.php.stub.php` | hand-written IDE stub for the full native API, checked against the built extension by `tests/php/01_load_api.php` |
| `tests/php/` | 12 integration scripts, `_lib.php` (strict assertions), `_reflect.php` (stub check), `run.sh` (runner) |
| `logs/p2-*.log` | outputs of the final runs (§7) |

Workspace change: `Cargo.toml` adds `crates/ownership-php` to `members`. `Cargo.lock` only gains the `ownership-php` package entry. No existing package changed version. New sha256: `cc5cac2203ccc75d0b73af50e57162d46fb47141562ab28ba89b5f79b0f1838b` (P1: `dfe0c541…`).

## 2. API as built

Full signatures with PHPDoc are in `php/ownership.php.stub.php`. Reflection of the built extension equals the stub, member for member, as checked by test.

```php
namespace Ownership;

final class OwnedVec {
    private function __construct();                 // always throws \Error
    public static function fromArray(array $values): OwnedVec;
    public function move(): OwnedVec;
    public function isMoved(): bool;
    public function borrow(): VecReadLease;
    public function borrowMut(): VecWriteLease;
    public function count(): int;                   // via a temporary shared borrow
    public function get(int $index): int;           // "
    public function sum(): int;                     // "
}
final class VecReadLease {
    private function __construct();                 // always throws \Error
    public function count(): int;  public function get(int $index): int;  public function sum(): int;
    public function toArray(): array;               // O(n) snapshot
    public function release(): void;                // idempotent
}
final class VecWriteLease {
    private function __construct();                 // always throws \Error
    public function count(): int;  public function get(int $index): int;  public function sum(): int;
    public function toArray(): array;
    public function set(int $index, int $value): void;
    public function push(int $value): void;
    public function append(array $values): void;    // validates everything before mutating
    public function pop(): int;
    public function release(): void;                // idempotent
}
class OwnershipException extends \RuntimeException {}
// MovedValue, BorrowConflict, ReleasedLease, OwnerDropped, InvalidArray,
// OutOfBounds, Overflow, LimitExceeded, InternalState: each `…Exception extends OwnershipException`

final class OwnedVecHelper {                         // php/src (Composer)
    public static function withRead(OwnedVec $vec, callable $fn): mixed;
    public static function withWrite(OwnedVec $vec, callable $fn): mixed;
}
```

Properties of the three data classes, each one tested:

- `final`. The private constructor always throws, including through `ReflectionMethod::invoke` on a live object (ADR §5.1).
- Uncloneable (`clone` → `Error`, `isCloneable() === false`).
- `serialize`/`unserialize` (`O:` and `C:` payloads) → `Exception … is not allowed`.
- Dynamic properties → `Error`.
- No interfaces, no declared properties, no magic methods.
- `var_dump`/`print_r`/`var_export`/`json_encode`/`get_object_vars`/`(array)` show nothing and do not change state.
- `newInstanceWithoutConstructor`, `newInstance*`, `newLazyGhost/Proxy`, `Closure::bind` to class scope, and subclassing (named or anonymous) are all refused.
- **`==` between two distinct handles of the same class is `true`**, and `<=>` is `0`, regardless of payload or state (ADR §5.2). This is documented in the stub as *not* an ownership/equality API. `===` and `spl_object_id` distinguish handles.

Behaviour worth knowing as a user (each item is tested):

- A temporary owner dies right after `->borrow()` returns. So `OwnedVec::fromArray($a)->borrow()->toArray()` throws `OwnerDroppedException`. This is correct: leases never keep the owner alive.
- Owner-level `count/get/sum` take and drop a shared lease internally. They work while `Available`/`Shared` and throw `BorrowConflictException` while a write lease is active.
- With `zend.exception_ignore_args=0`, a lease passed as an argument to a function that throws is kept alive (still borrowed) for as long as the exception object lives (ADR §5.3).

## 3. Error → exception mapping

Every core error maps to exactly one class, in `error::to_php`. All classes are in `Ownership\` and extend `OwnershipException extends \RuntimeException`. The tests compare exact classes (`get_class ===`), not `instanceof`.

| Source | Condition | PHP exception | Covered by |
|---|---|---|---|
| core `MovedValue` | any op except `isMoved` on a moved owner | `MovedValueException` | 03 |
| core `BorrowConflict(ReadWhileWriting \| WriteWhileReading \| WriteWhileWriting \| MoveWhileBorrowed)` | acquire/move conflicts; owner-level reads during a write | `BorrowConflictException` | 03, 04, 09 |
| core `ReleasedLease` | any op except `release` on a released lease | `ReleasedLeaseException` | 05, 08 |
| core `OwnerDropped` | any op except `release` on an unreleased lease whose owner object was destroyed | `OwnerDroppedException` | 05, 09 |
| core `OutOfBounds(Index \| EmptyPop)` | bad index (incl. negative, `PHP_INT_MIN/MAX`); `pop` on empty | `OutOfBoundsException` | 06 |
| core `Overflow(Sum)` | checked sum overflow (both directions, intermediate) | `OverflowException` | 06 |
| core `Overflow(BorrowCounter)` | shared counter overflow | `OverflowException` | not reachable from PHP (`usize::MAX` leases); core unit test |
| core `Capacity(LimitExceeded \| ArithmeticOverflow \| AllocationFailed)` | > 1,000,000 elements via `fromArray`/`push`/`append`; failed Rust allocation | `LimitExceededException` | 02, 06 (`AllocationFailed`/`ArithmeticOverflow` not reachable from PHP) |
| core `InternalState` | inconsistent accounting / busy `RefCell` (fail-closed) | `InternalStateException` | not reachable through the public API; core unit tests |
| binding `list_of_ints` | not a list (keys ≠ `0..n-1` in order) or an element whose raw zval type ≠ `IS_LONG` | `InvalidArrayException` | 02, 06 |
| engine / ext-php-rs | wrong argument type or arity | `\TypeError` / `\ArgumentCountError` (unchanged) | 02, 06, 11 |
| binding | direct construction | `\Error` ("cannot be constructed directly; use …") | 07 |

Precedence follows design §6.3: argument type check, then `ReleasedLease`, then `OwnerDropped`, then `InternalState`, then operation validation. `append` checks the lease state before it validates the input array. So a released lease given `['x']` reports `ReleasedLeaseException`, and a dropped owner given an over-limit array reports `OwnerDroppedException` (tests 06, 11). For `fromArray`/`append`, the length limit is checked (O(1)) before the elements are inspected.

**Bug found and fixed during P2.** The first version registered the exceptions with `#[php_class]`. Its `create_object` override bypasses `zend_default_exception_new`, so every thrown exception had file `""`, line `0` and an empty trace. The exceptions are now registered by hand in a MINIT `startup_function` with `ClassBuilder`, without an object override, so they inherit `RuntimeException`'s `create_object`. File, line and trace are correct, and a regression check is in test 01. A side effect is that, like every PHP exception, they are serializable and not final.

## 4. Implementation notes (lifecycle, FFI)

- **Allocate before commit.** `fromArray`, `move`, `borrow` and `borrowMut` first allocate the *uninitialized* PHP wrapper (`ZendClassObject::new_uninit`), then change the core state, then `initialize` the fresh object. Initializing a fresh, unshared object cannot fail.
  - The only step that can fail outside our control is the Zend allocation, and it happens before anything is committed.
  - When validation or a conflict fails, the uninitialized object is freed; `free_obj` on `None` is a no-op. Test 02 confirms that no handle slot is retained, using handle-id reuse.
  - This made core `move_with` unnecessary; it is unused, and the core was not changed.
  - This closes P0 carry-over **(b)**: a failed `fromArray` (limit or invalid element) leaves no owner and no object behind.
- **Raw zval validation** (P0 carry-over **(a)**). `ffi::list_of_ints` checks each element's raw type *before* any dereference. `Zval::long()` alone would follow an `IS_REFERENCE`. References are rejected even when they point to an int and even when the refcount is 1 (left over after `unset($alias)` or a by-ref `foreach`). Nothing is coerced, and the input array is never modified.
- **No PHP conversion while a core guard is held.** `toArray` copies through the core into a `Vec` and releases all guards. It then builds the PHP array while the `Vec` sits in an ext-php-rs `BailoutGuard`, so a bailout there would free it instead of leaking it. All methods take `&self`. No PHP callbacks are made, and nothing request-scoped is held in statics.
- **`unsafe` inventory** (design gate 3): three blocks, all in `ffi::find_class`. They read `CG(class_table)` with `ext_php_rs_compiler_globals()` + `zend_hash_str_find_ptr_lc`, mirroring ext-php-rs's own `ensure_class_name_free`. The lookup is used at MINIT (to find `RuntimeException`, which `ce::*` does not expose) and when throwing. Class entries are never cached across calls, because they do not survive a module restart.
- Class flags `Final | NotSerializable | NoDynamicProperties` are set explicitly (ADR §5.6). Uncloneable still depends on ext-php-rs defaults (no `Clone`/`clone_fn`), and test 07 re-verifies it.

## 5. Deviations from the design (explicit)

1. **Exception hierarchy** (task spec over design §6.3).
   - Design: `OwnershipException extends LogicException`, plus the global SPL `InvalidArgumentException`/`OutOfBoundsException`/`OverflowException`.
   - Built: `Ownership\OwnershipException extends \RuntimeException`, plus namespaced `InvalidArrayException`, `OutOfBoundsException`, `OverflowException`, and a new `LimitExceededException` for capacity.
   - Consequence: `catch (\OutOfBoundsException)`, `catch (\InvalidArgumentException)` and `catch (\LogicException)` do **not** catch these.
   - This needs an ADR before v0.1 (design §13: API contract changes go to an ADR).
2. **`appendMany` → `append`** (task spec).
3. **`OwnedVec::count/get/sum` added** (task spec). They are defined as temporary shared borrows; see §2.
4. **Helpers are static methods** `Ownership\OwnedVecHelper::withRead/withWrite` (task spec). Design §4.4 used the functions `Ownership\withRead/withWrite`, which PSR-4 cannot autoload.
5. **Scalar arguments are never coerced** (design §4.5 said "follow PHP's calling rules").
   - ext-php-rs 0.17.1 rejects `"1"`, `1.0`, `true` and `null` for `int` parameters with `\TypeError` even in weak mode. The message is ext-php-rs's own (`Invalid value given for argument \`index\`.`), not the engine's.
   - The extension therefore behaves as if `strict_types=1` for its parameters.
   - It never converts anything itself, which is the half of §4.5 that matters for safety. It is stricter than PHP, not looser. Tests 11 pin this down.
   - Fixing it would mean taking `&Zval` and reimplementing `zend_parse_arg_long_weak` plus caller-strictness detection in `ffi.rs`. That is not done; it is a decision for P3/ADR.
6. **Return types** of `fromArray`/`move` are declared `OwnedVec` instead of `self`. ext-php-rs emits the class name; for a final class the two are equivalent.
7. **The constructor throws `\Error`**, not an `Ownership\` exception, because calling it is a programming error.
8. **Stubs are hand-written, not generated** (`cargo php stubs` is not installed). Design §4.1's "CI checks stub ↔ implementation" is met by `tests/php/01_load_api.php`. It reflects the stub in a child `php -n` without the extension and compares classes, parents, finality, methods, visibility, static-ness, parameter names, types and optionality, and return types against the loaded extension.
9. **Test format.** PHPUnit and Composer are not installed, so the integration tests are plain PHP scripts with a strict runner (`tests/php/`), not PHPT under `tests/phpt/` or PHPUnit under `php/tests/` (design §8 layout). The helper is loaded through a PSR-4 autoloader in `_lib.php`, which is equivalent to Composer's `autoload.psr-4`. No test was skipped.
10. **Capacity mapping** (P1 note §5.6, left open). Every `Capacity(*)` maps to `LimitExceededException`, including `AllocationFailed`.
11. **Names.** The module name is `ownership` (`extension_loaded('ownership')`, matching Composer's `ext-ownership`), and the artifact is `libownership_php.so`. Renaming the artifact is P3 packaging.

## 6. Probe: `memory_limit` fatal while a borrow is live (ADR §6 top open risk)

Test 10 runs every scenario in a child process and inspects the handles from a `register_shutdown_function`. The finding changes the risk picture, so here is the mechanism first.

**What the installed PHP actually does.** PHP 8.4.28 here is the sury.org build, and it has the delayed-OOM allocator. I read `Zend/zend_alloc.c` from php-src's `PHP-8.4` branch head; the `PHP-8.4.28` tag URL was not fetchable. The installed binary contains the same strings (`Hard memory limit of %zu bytes exhausted…`, `memory_hard_limit_percent`), and its runtime behaviour matches.

- Exceeding `memory_limit` (the soft limit) does **not** bail out in the allocating frame. The allocation succeeds, a delayed OOM error is queued, and `vm_interrupt` is set. The fatal is raised at the next VM interrupt check, which is after the native method has returned.
- Exceeding the hard limit (`memory_hard_limit_percent`; by default 200% of `memory_limit`, or `memory_limit` + 1G when the limit is ≥ 1G) calls `zend_mm_hard_limit_error`, which runs `_exit(137)`. No shutdown functions, destructors or `free_obj` run.

**Results (all asserted in test 10, identical in every config):**

| Scenario | Observed |
|---|---|
| `toArray()` of a 1M-element payload on a live **write** lease, `memory_limit=10M` (soft overflow, ~16 MB array) | `toArray` completed. The fatal "Allowed memory size…" was raised right after it returned and *before* `$arr` was assigned. Exit 255. In shutdown: lease active, payload intact (sum correct), writer still exclusive (`borrowMut` → conflict), `toArray` works again, `release()` ok, released lease refused, then `borrowMut` and `move` succeed. **State fully consistent; no leaked borrow** |
| same with a **read** lease | same result |
| same with `memory_limit=6M` (hard limit 12M exceeded inside `toArray`) | `Hard memory limit of 12582912 bytes exhausted …`, **exit 137**, no shutdown functions. The process is gone and the OS reclaims everything |
| fatal in user code (`str_repeat` loop) with a live write lease holding writes | shutdown sees the lease active with its writes, exclusivity enforced, release ok, owner usable |
| `for(;;) $leases[] = $o->borrow();` until OOM (soft) | about 32k leases held. Releasing every *reachable* lease frees the owner (`borrowMut` succeeds), so no borrow was committed for a lease that PHP code could not reach |
| same with `memory_hard_limit_percent=100` | exit 137, no shutdown |
| **`append()` of a large valid list, small `memory_limit`** (as the task asked): (a) list fits in 16M | append completes. Then 1,000,000 elements are filled into the Rust payload under `memory_limit=16M`. `memory_get_usage()` grows by ~0 bytes per append: **Rust memory is invisible to `memory_limit`** (design §11 accounting gap, now measured) |
| (b) building the list itself overflows 12M | the fatal fires inside `range()`, *before* `append` is entered. Payload unchanged, lease intact, release ok |
| uncaught `BorrowConflictException` | ordinary fatal; state consistent in shutdown |

**Honest conclusion.**

- In this PHP build, a `memory_limit` fatal cannot interrupt one of our Rust frames midway.
  - Soft overflows complete the native call, and the fatal follows at the next VM interrupt, with core state consistent.
  - Hard overflows kill the process without any cleanup. For CLI or a one-request process that is benign, because the OS reclaims everything. Under FPM the worker dies and is respawned; this was not tested.
- Our methods hold no core guard across a Zend allocation. Allocation happens before commit, and `toArray`'s Rust snapshot is wrapped in `BailoutGuard`. So even a PHP build that *does* bail out inside the allocation, like older 8.4.x releases or other distros (not tested here), should leave state consistent and lose at most the request.
- What remains **unverified**:
  - (i) A build without delayed OOM, where the bailout really does longjmp through our frame. In that case, any ext-php-rs `ClassRef` guard on `$this` would stay borrowed until request end. That is harmless for our `&self`-only methods, but untested.
  - (ii) Whether Rust payloads are freed after a hard-limit `_exit` under FPM. They are not freed; the process is gone. The relevant risk is the worker respawn rate, not leaks.
  - (iii) Drop of owners at shutdown after a soft fatal. The ADR spike verified this for its own class, but P2 has no drop counter in the real extension, so it is not re-measured here.

## 7. Test inventory and how to run

```sh
export PATH=~/.cargo/bin:$PATH
tests/php/run.sh             # cargo build --locked -p ownership-php (debug), then all scripts × 3 configs
tests/php/run.sh --release   # same against the release build
cargo test --locked -p ownership-core
tests/spike/run.sh           # P0 spike regression
cargo clippy --locked -p ownership-php --all-targets -- -D warnings
cargo fmt -p ownership-php --check
```

`run.sh` pins `PHP=/usr/bin/php8.4` and `PHP_CONFIG=/usr/bin/php-config8.4`, and runs each script with `php -n -d extension=… -d zend.assertions=1 -d memory_limit=1G` in three configurations: `zend.exception_ignore_args=0`, `=1`, and `=0` with opcache loaded and `opcache.enable_cli=1` (test 01 prints `opcache on`).

The runner exits non-zero if:

- any check fails;
- a script exits non-zero;
- a script prints no `-- N passed, M failed` summary (a crash);
- the extension is not loaded (`_lib.php` fails, it does not skip).

The runner's failure detection was itself verified with a deliberately failing script and a summary-less script (exit 1, `6 failed`), which were then removed. Child-process scenarios use `php -n` with the extension only.

| Script | Checks | Covers (design §9.2 rows / task items) |
|---|---|---|
| `01_load_api.php` | 81 | extension loaded; PHP 8.4 NTS; flags/finality/no props/interfaces/magic per class; **stub ↔ extension equality** for all 13 classes; exception hierarchy (`RuntimeException`, not `LogicException`); file/line/trace regression |
| `02_from_array.php` | 67 | accepted lists (incl. extremes, normalized keys); **rejection matrix**: float, integral float, -0.0, INF, NAN, numeric strings, strings, bools, null, nested arrays, objects, closures, resources, references (to int, via `&$arr[i]`, leftover refcount-1, by-ref foreach); non-list keys (gap, order, negative, string, `"01"`, holes); TypeErrors; **1,000,000 accepted / 1,000,001 rejected**; limit before content; **no object retained after failures**; input isolation |
| `03_owner_move_alias.php` | 48 | §4.2 example; **every op on a moved owner → `MovedValueException` except `isMoved`**; **alias semantics** (`$b=$a`, array element, `&`, property, closure capture, static, parameter); move chains; move while borrowed; unset one alias; owner-level reads vs borrows |
| `04_borrow_conflicts.php` | 18 | readers→writer, writer→reader/writer/move, readers→move, last-reader release, 100 readers, per-owner independence, aliased writer |
| `05_lease_lifecycle.php` | 68 | every op on released read/write leases; **release idempotence** and stale-release safety; lease aliases and **closure capture/use/escape**; static-var escape; **auto-release on destruction** (unset, reassignment, scope end, unwinding, array); **owner destruction → `OwnerDroppedException`** for every op; precedence; exception-args lifetime (asserted for both ini values) |
| `06_payload_ops.php` | 85 | get/set bounds; push/pop/empty pop; **sum overflow → `OverflowException`** (both directions, intermediate); **append validates fully before mutating** (bad element in the middle ×11 kinds, payload unchanged); append/push at limit; snapshot independence; precedence |
| `07_engine_protections.php` | 120 | for all three classes: **clone, serialize, unserialize (O:/C:), dynamic properties**, `__set_state`, array access, iteration, count, casts, var_dump/print_r/var_export/json/get_object_vars, Reflection bypasses, ctor re-entry, `Closure::bind`, subclassing; state unchanged afterwards; **`==`/`===`/`<=>` as documented**; WeakReference/WeakMap |
| `08_helpers.php` | 35 | `withRead`/`withWrite`: return values, release on return, nesting/conflicts, **release on exception with the same instance propagated unchanged and prior writes retained**, acquisition failure, escaped leases, generators, callable forms |
| `09_fiber_gc.php` | 35 | **Fiber suspended with a write lease blocks other fibers' reads**; suspended shared borrows allow reads, deny writes; helper across suspension; destroyed suspended fiber releases; lease passed out of a fiber; **GC cycles** (object, closure, array-reference) holding owners/leases |
| `10_fatal_probe.php` | 53 | §6 scenarios |
| `11_argument_types.php` | 72 | weak- and strict-mode TypeErrors for every int parameter × 13 values, arity, named args, array-parameter TypeErrors, TypeError precedence |
| `12_repeat_stress.php` | 5 | 22,000 create/borrow/move/write/drop cycles plus 15,000 failing operations. No stale access; **RSS growth ~0.3 MB** (it would be ~1.6 GB if payloads leaked) |
| **per config** | **687** | |

**Final results (all executed):**

| Run | Result | Log |
|---|---|---|
| `tests/php/run.sh` (debug) | **2061 passed, 0 failed** (687 × 3 configs) | `logs/p2-php-tests.log` |
| `tests/php/run.sh --release` | **2061 passed, 0 failed** | `logs/p2-php-tests-release.log` |
| `cargo test --locked -p ownership-core` | **67 passed** (6 + 22 + 1 proptest + 19 + 13 + 1 doctest + 5 compile_fail), unchanged from P1 | `logs/p2-core-test.log` |
| `tests/spike/run.sh` | **77 passed, 0 failed** (P0 regression) | `logs/p2-spike-regression.log` |
| clippy `-D warnings` / rustfmt `--check` on `ownership-php` | clean | — |

Environment: Ubuntu 24.04, PHP 8.4.28 NTS (sury), rustc 1.100.1, ext-php-rs 0.17.1.

## 8. Core changes

None. P2 needed nothing new from the core:

- `move_with` exists but is unused (§4).
- Owner-level reads use `borrow()` and then the lease's read ops.
- Validation lives in the binding.

## 9. Remaining risks and open items for P3

1. **Scalar coercion deviation** (§5.5). Decide whether to implement PHP-conformant weak-mode coercion in `ffi.rs` or to document strict-only behaviour in an ADR.
2. **Exception-hierarchy deviation** (§5.1). Write an ADR, decide on catch compatibility with SPL classes, and update design §6.3.
3. **Memory accounting.** Rust payloads (up to ~8 MB per owner, plus `toArray`/`append` temporaries) are invisible to `memory_limit`, as now measured. There is no aggregate budget. The FPM worker RSS behaviour needs measuring in P3.
4. **Hard-limit `_exit(137)`** kills FPM workers without shutdown. Measure the respawn behaviour; this is an engine choice, and a bigger `memory_limit` margin is the only mitigation.
5. **PHP builds without delayed OOM** (older 8.4.x, 8.5, other vendors). Re-run test 10 there and re-read the results, not just the pass count. S-hard asserts exit 137 and *will* fail on such a build. S-write/S-read check only externally visible state, so they could pass even if the bailout took the other path (longjmp through our frame). Passing does not by itself prove which path was taken there.
6. **Not verified in this environment:** php-fpm worker reuse, PHP 8.5, debug-build PHP (refcount and leak assertions), Valgrind/ASan, JIT. All are P3 CI items.
7. **ext-php-rs internals relied on:** uncloneable-by-default, the `new_uninit`/`initialize` order, `startup_function` running before class registration, and `free_obj` on uninitialized objects. Re-run `tests/spike` and `tests/php` on any ext-php-rs upgrade.
8. `== → true` between distinct handles should be stated in the README (P3).
9. Composer `ext-ownership` resolves only if the module is called `ownership`. Packaging should ship the artifact as `ownership.so` (P3).

## Addendum (2026-12-06): Exception hierarchy realigned to design §6.3

Per the user's decision (`docs/decisions-2026-12-06.md` item 3), the PHP exception hierarchy in `crates/ownership-php` and `php/ownership.php.stub.php` has been realigned to `docs/design.md` §6.3. The deviation recorded above in §5.1 and the ADR item flagged in §9.2 are resolved by following the design.

- **Old tree (`crates/ownership-php`, P2 initial):** `Ownership\OwnershipException extends \RuntimeException`, with nine custom subclasses (`MovedValueException`, `BorrowConflictException`, `ReleasedLeaseException`, `OwnerDroppedException`, `InvalidArrayException`, `OutOfBoundsException`, `OverflowException`, `LimitExceededException`, `InternalStateException`).
- **New tree (design §6.3, current):**
  - `Ownership\OwnershipException extends \LogicException` (registered in MINIT without a `create_object` override, inheriting `\LogicException`'s handler so file, line, and trace remain intact).
  - Six `Ownership\` subclasses extending `Ownership\OwnershipException`: `MovedValueException`, `BorrowConflictException`, `ReleasedLeaseException`, `OwnerDroppedException`, `LimitExceededException` (retained for design §11 capacity limits, rebased onto `OwnershipException`), and `InternalStateException`.
  - Three custom classes removed (`Ownership\InvalidArrayException`, `Ownership\OutOfBoundsException`, `Ownership\OverflowException`) and replaced by the global SPL exceptions with the same messages:
    - `\InvalidArgumentException` for invalid array shape, element type, or reference in `fromArray` and `append`
    - `\OutOfBoundsException` for out-of-range index (`get`/`set`) and `pop` on empty
    - `\OverflowException` for checked `sum` overflow and shared-borrow counter overflow
- **Verification after realignment (2026-12-06):**
  - `cargo fmt -p ownership-php --check` & `cargo clippy --locked -p ownership-php --all-targets -- -D warnings`: clean
  - `cargo test --locked -p ownership-core`: 73 passed, 0 failed (`6 + 28 + 1 + 19 + 13 + 1 doctest + 5 compile_fail`)
  - `tests/php/run.sh` (debug, 3 ini configs): 2034 passed, 0 failed (678 per config, including stub consistency for all 10 classes)
  - `tests/php/run.sh --release` (release, 3 ini configs): 2034 passed, 0 failed
  - `tests/spike/run.sh`: 79 passed, 0 failed
  - `tests/fpm/run.sh`: 460 passed, 0 failed across 146 FastCGI requests
