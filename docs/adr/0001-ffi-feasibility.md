# ADR 0001: FFI feasibility (P0 spike)

- Status: Accepted (P0 gate: **green** for the items below; open items listed in §6)
- Date: 2026-12-06
- Scope: design.md §6.2 and §12 P0. No P1/P2 work was done.

## 1. Decision

Use **ext-php-rs 0.17.1** (exact pin `=0.17.1`, transitive graph pinned by `Cargo.lock`) as the FFI layer for P2.
Its `#[php_class]` wrapper, plus the class flags below, gives the lifecycle and anti-forgery properties design §6.2 requires on PHP 8.4.28 NTS. None of the checked paths needed raw Zend API access.
The stop gate in §12 (UB or state corruption that cannot be prevented, or Drop/release not safely implementable) was **not** triggered by anything verified here.
It is not yet cleared for the unverified items in §6, in particular a bailout *inside* a Rust method while a borrow guard is held.

## 2. Environment

| Item | Value |
|---|---|
| OS | Ubuntu 24.04.5 LTS, Linux 7.0.0-44-generic x86_64 |
| PHP | 8.4.28 (cli) NTS, non-debug, `API20240924,NTS`, packages `php8.4-cli`/`php8.4-dev` `8.4.28-3+debsuryorg24.04.1+1` (packages.sury.org) |
| php-config | `/usr/bin/php-config8.4` |
| Rust | rustc 1.100.1 (20ddd0171 2026-11-25), cargo 1.100.1, edition 2024 |
| bindgen backend | Ubuntu clang / libclang 18.1.3 |
| ext-php-rs | 0.17.1 (ext-php-rs-derive 0.13.1) from crates.io |
| Cargo.lock sha256 | `e689e6aafeaca68f797b4d8ef78bba0ae500486e5bbfb20b939aee6b43a99a53` |

Environment note: the dev container's system packages were reset between the interrupted run and this one, and only the workspace survived.
To restore PHP 8.4, the sury repository was re-added (`/etc/apt/sources.list.d/sury-php.sources`, key fingerprint `15058500A0235D97F5D10063B188E2B695BD4743`) and `php8.4-cli php8.4-dev php8.4-opcache php8.4-readline` were installed.
`update-alternatives` then pointed `php`/`php-config`/`phpize` at 8.4.
PHP 8.3.6 (Ubuntu) and a php8.6-cli (pulled in by sury's `php-xml` metapackage) are also present on the box. The build and tests pin 8.4 explicitly via `PHP`/`PHP_CONFIG` in `tests/spike/run.sh`.
apt output: `logs/apt-php84.log`.

## 3. Spike code

- `crates/spike/src/lib.rs`: one class `Spike\Handle` wrapping `struct Handle { id: i64, touches: i64 }`.
  It has a `Drop` impl that bumps a global counter, appends to a log and (with `SPIKE_TRACE=1`) writes `[spike] drop Handle#N` to stderr.
  Methods: `create(int)` (static factory), `id()`, `touch()` (`&mut self`), `panicNow()`. Functions: `Spike\drop_count()`, `Spike\drop_log()`.
- `tests/spike/_lib.php`: `check` / `expect_throw` helpers and `run_child`, which runs a child `php` with the extension for fatal and bailout paths.
- `tests/spike/01_…07_*.php`: the checks; `tests/spike/run.sh` builds them and runs them all, exiting non-zero on any FAIL.

### ext-php-rs APIs used

| Need | API (0.17.1) | Mechanism actually observed |
|---|---|---|
| Export class | `#[php_class]`, `#[php(name = "Spike\\Handle")]`, `#[php_impl]`, `#[php_module]`, `ModuleBuilder::class::<T>()` | `create_object` override allocates `ZendClassObject<T>` |
| final | `#[php(flags = ClassFlags::Final…)]` | `ce_flags`; Reflection `isFinal()`; extending is a compile fatal |
| no dynamic properties | `ClassFlags::NoDynamicProperties` | engine error `Cannot create dynamic property` (`ZEND_ACC_NO_DYNAMIC_PROPERTIES`) |
| non-serializable | `ClassFlags::NotSerializable` (also **set automatically** by `ClassBuilder::register` for every class with an object override, `src/builders/class.rs:581`) | engine `Serialization/Unserialization of … is not allowed` |
| uncloneable | nothing to opt into: `ZendObjectHandlers::init` sets `clone_obj = NULL` unless the type provides `clone_fn` (`src/zend/handlers.rs:81`), and `Handle` does not derive/implement `Clone` | engine `Trying to clone an uncloneable object` |
| private constructor | `#[php(vis = "private")]` on `__construct`, which returns `PhpResult<Self>` and always `Err` | private visibility, plus the constructor itself refuses |
| Drop | plain Rust `impl Drop`; ext-php-rs `free_obj` handler takes the value and drops it inside `catch_unwind`, reporting a Drop panic as an E_WARNING (`src/zend/handlers.rs:149`) | Drop observed on every path in §4 |
| panic in method | `run_handler` = `zend_try` + `catch_unwind` (`src/zend/try_catch.rs:57`) | panic → PHP `Error: Rust panic: <msg>`; a caught bailout is re-raised with `bailout()` |

Quirk: `ClassFlags::A | ClassFlags::B` is not `const`. The macro emits flags into a const item, so the flags are combined with `.union(...)`.

## 4. Verified results

Command (from the repo root):

```sh
tests/spike/run.sh            # debug build + all checks; exit status 0
tests/spike/run.sh --release  # release build + all checks; exit status 0, same 77/77
```

which runs, per script:
`PATH=~/.cargo/bin:$PATH PHP=/usr/bin/php8.4 PHP_CONFIG=/usr/bin/php-config8.4 cargo build --locked -p ownership-spike` then
`php8.4 -d extension=target/debug/libownership_spike.so -d zend.assertions=1 tests/spike/NN_*.php`.

Totals: **77 passed, 0 failed** (debug and release). Summary:

| P0 item | Result |
|---|---|
| Extension loads | ✅ `extension_loaded('ownership-spike')`, `php --re ownership-spike` lists the class and functions |
| Private construction | ✅ `new` → `Error: Call to private …__construct()`. `Closure::bind` to the class scope is refused by PHP for internal classes. `ReflectionMethod::invoke(__construct)` on a live object reaches the constructor, which throws, and the live object is unchanged (id intact, 0 drops) |
| final | ✅ `isFinal()`; `class Sub extends …` and anonymous subclass → compile-time fatal |
| Clone rejected | ✅ `Error: Trying to clone an uncloneable object of class Spike\Handle`; original intact |
| serialize / unserialize rejected | ✅ `serialize` and `unserialize` of `O:`, `C:` and `O:` with properties all throw `Exception: … is not allowed` |
| Dynamic properties rejected | ✅ `Error: Cannot create dynamic property` (also via `$h->bar[] = 1`) |
| Drop on unset / reassignment | ✅ immediate, exactly once |
| Drop on last alias | ✅ no drop while any alias (var, array element, `&` reference) remains; one drop when the last goes |
| Drop on exception path | ✅ a function-local handle is dropped during unwind, before the `catch` body runs. With `zend.exception_ignore_args=0` the exception's trace args keep the handle alive until the exception is freed |
| Drop on GC cycle | ✅ object self-cycle, array `&` self-cycle and closure-capture cycle: no drop until `gc_collect_cycles()`, then one drop |
| Drop at request end | ✅ uncaught exception, `exit()`, `memory_limit` bailout, and a bailout with the handle in a suspended Fiber frame each produce `[spike] drop Handle#N` at shutdown, with `opcache.enable_cli` both 0 and 1 |
| Alias sharing | ✅ `$b = $a`, by-value parameter and array element all share one Rust value (mutations visible through every alias, same `spl_object_id`). `WeakReference`/`WeakMap` do not keep it alive |
| Reflection cannot construct | ✅ `newInstanceWithoutConstructor` → `ReflectionException: … internal class marked as final that cannot be instantiated without invoking its constructor`; `newInstance(Args)` → non-public constructor; `newLazyGhost/Proxy` → `Cannot make instance of internal class lazy` |
| Fiber | ✅ `touch()` interleaved across suspend/resume from both sides stays consistent. Destroying a suspended fiber drops its local handle; a handle passed out via `suspend` outlives the fiber; an exception inside a fiber drops its local |
| Rust panic | ✅ becomes catchable `Error: Rust panic: spike panic in Handle#1`; the object stays usable afterwards |
| Exposure (§6.2) | ✅ `get_object_vars`, `(array)`, `json_encode` are empty; `var_dump` shows `object(Spike\Handle)#1 (0) {}` |

Full output of the debug run is saved in `logs/p0-spike-run.log`. Selected lines:

```
PASS  new Handle() from global scope  [Error: Call to private Spike\Handle::__construct() from global scope]
PASS  Closure::bind to internal class scope refused  [Cannot bind closure to scope of internal class Spike\Handle]
PASS  Reflection newInstanceWithoutConstructor  [ReflectionException: Class Spike\Handle is an internal class marked as final that cannot be instantiated without invoking its constructor]
PASS  Reflection newLazyGhost (8.4)  [Error: Cannot make instance of internal class lazy: Spike\Handle is internal]
PASS  ReflectionMethod::invoke(__construct) on live object  [Exception: Spike\Handle cannot be constructed directly; use Handle::create()]
PASS  live object intact after constructor re-entry  [id=7 drops_delta=0]
PASS  clone  [Error: Trying to clone an uncloneable object of class Spike\Handle]
PASS  unserialize O: payload  [Exception: Unserialization of 'Spike\Handle' is not allowed]
PASS  dynamic property write  [Error: Cannot create dynamic property Spike\Handle::$foo]
PASS  == between distinct handles (recorded, not a guarantee)  [$a == $b is true]
PASS  exception_ignore_args=0: trace keeps handle until exception freed  [held=yes after_unset=1]
PASS  gc_collect_cycles drops handle in cycle  [collected=2]
PASS  destroying suspended fiber drops its handle
PASS  panic -> catchable exception, object still usable  [exit=0 out=Error: Rust panic: spike panic in Handle#1 after panic id=1 touch=1 err=thread '<unnamed>' (27996) panicked at crates/spike/src/lib.rs:51:9: …]
PASS  memory_limit bailout: Drop at shutdown (opcache.enable_cli=1)  [exit=255  err=PHP Fatal error: Allowed memory size of 16777216 bytes exhausted (tried to allocate 2097152 bytes) in Command line code on line 1 [spike] drop Handle#4]
```

## 5. Findings that constrain P2

1. **The constructor must always fail, not merely be private.** `ReflectionMethod::invoke($live, '__construct')` reaches the Rust constructor on an *already initialized* object, because private visibility does not stop Reflection invocation.
   The ext-php-rs constructor trampoline calls `initialize(this)` on success. A constructor that ever returns `Ok` could therefore re-initialize a live wrapper. In the spike it always returns `Err`, which is what keeps the object intact. P2 wrappers (`OwnedVec`, `VecReadLease`, `VecWriteLease`) must keep this pattern, or declare no constructor at all. In that case ext-php-rs registers a *public* `__construct` that always throws "You cannot instantiate this class from PHP." (`src/builders/class.rs:404-407`, not exercised in this spike). The private, always-failing form was the one tested.
2. **`==` between two distinct handles is `true`.** ext-php-rs's `compare` handler falls back to comparing declared properties, and the wrapper has none. This matches design §6.2 ("v0 `==` is not an ownership-equality API"), but it should be documented in the stubs and README. `===` and `spl_object_id` distinguish handles correctly.
3. **Exception traces can extend lifetime.** With `zend.exception_ignore_args=0`, the development default, a handle passed as an argument stays alive for as long as the exception lives. For owners, a moved-from or dropped state can therefore be observed later than a reader expects. Leases rely on owner-side Weak, so this does not break fail-closed semantics, but the PHPT suite should run under both ini values.
4. **The default Rust panic hook prints to stderr** (`thread '<unnamed>' panicked at …`) before the panic becomes a PHP `Error`. P2 should decide whether to install a quiet hook. Panics are bugs (InternalState), not control flow.
5. **Drop runs at shutdown after a bailout** for objects still in the object store, including those in a suspended Fiber frame, with or without opcache. This is the engine calling `free_obj` from `zend_objects_store_free_object_storage`. The spike did not check that the Rust value is dropped when a bailout unwinds *through* a Rust frame (see §6).
6. `NotSerializable` is applied by ext-php-rs automatically, and uncloneable is the default when there is no `clone_fn`. P2 should still set the flags explicitly and keep these checks as regression tests, because both behaviours are ext-php-rs internals that can change on upgrade.

## 6. Not verified / open questions

Recorded rather than worked around:

| Item | Status | Notes / proposed owner |
|---|---|---|
| php-fpm request reuse (multiple requests per worker, Drop and statics across requests) | **Not verified** (no FPM in this environment) | P2/P3: run PHPT under php-fpm with `pm.max_requests>1`; check that no Rust value or `Rc` survives in module globals. The spike's `DROPS`/`DROP_LOG` statics are process-global and must not be copied into the real extension |
| Bailout raised *inside* a Rust method while a `ClassRefMut` borrow guard / `RefCell` borrow is live (e.g. a PHP allocation failure while converting a return array) | **Not verified** | ext-php-rs re-raises the bailout via longjmp after `zend_try`; captured values leak and skipped guards are "never used again" (handlers.rs comment). P2 must keep PHP conversions outside state guards (design §6.2) and add a test that forces `memory_limit` during array conversion |
| Raw zval list / int / reference argument validation (§12 P0 item 4) | **Not verified** | Deferred to P2 binding work: needs the real `OwnedVec::fromArray` signature |
| Owner/lease wrapper creation failure → state rollback (§12 P0 item 4) | **Not verified** | Requires the P1 core; test by forcing failure between state commit and PHP object allocation |
| Reentrancy of `&mut self` methods via PHP callbacks | **Not exercised** | The spike has no callback-taking methods. ext-php-rs guards `&mut self` with a runtime borrow (`try_borrow`); P2 should use `&self` plus interior mutability as §6.2 prescribes |
| PHP 8.5 | **Not verified** | Only 8.4.28 is installed. Re-run `tests/spike/run.sh` with `PHP`/`PHP_CONFIG` pointing at 8.5 |
| ZTS | Out of scope (design: unsupported) | — |
| Debug-build PHP (`--enable-debug`, leak/refcount assertions) | **Not verified** | Worth doing in CI before P3; it would catch refcount and leak bugs the release PHP hides |
| Which layer enforces NotSerializable (flag vs ext-php-rs auto-flag) | Not isolated | Both are set, and the behaviour is verified |

## 7. Consequences

- P1 (pure Rust core) can proceed without Zend constraints beyond: no Zend types in the core, no `Rc`/zval in module globals, and Drop must not panic or call PHP.
- P2 must adopt the always-failing constructor (or no constructor), set the class flags explicitly, keep conversions outside guards, and carry `tests/spike/*` forward as PHPT regression cases.
- Upgrading ext-php-rs past 0.17.1 requires re-running this spike; the flag, clone and serialize behaviours above depend on its internals.
