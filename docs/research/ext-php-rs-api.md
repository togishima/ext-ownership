# `ext-php-rs` API & Runtime Research for `ext-ownership`

- **Research date:** 2026-12-06
- **Target extension context:** `ext-ownership` (`OwnedVec`, `VecReadLease`, `VecWriteLease`, PHP 8.4/8.5 NTS, `docs/design.md` §§4–6)
- **Upstream snapshot verified:** `ext-php-rs` `v0.17.1` (tag [`ext-php-rs-v0.17.1`](https://github.com/extphprs/ext-php-rs/releases/tag/ext-php-rs-v0.17.1), released 2026-12-05) and live guide at <https://ext-php.rs/>

### Evidence labels used in this document
- **`[verified from docs/source]`** — Directly confirmed in `ext-php-rs` source code, tests, changelog, GitHub issues/PRs, or `https://ext-php.rs` documentation.
- **`[inferred]`** — Technical implication reasoned from verified `ext-php-rs` source/docs combined with PHP/Zend or Rust semantics; requires confirmation in the P0 spike.
- **`[not found]`** — Explicitly searched in `ext-php.rs`, `extphprs/ext-php-rs` source/tests, and GitHub issues/PRs with no documented coverage found.

---

## 1. Latest Stable Version for PHP 8.4 & Supported PHP Versions

### Latest stable version
- **`[verified from docs/source]`** **`ext-php-rs` `0.17.1`** (released `2026-12-05`, git tag `ext-php-rs-v0.17.1`, Rust edition `2024`). Companion workspace crates: `ext-php-rs-derive = "=0.13.1"`, `ext-php-rs-build = "0.2.2"`, `cargo-php` `0.2.5`.
  - Release: <https://github.com/extphprs/ext-php-rs/releases/tag/ext-php-rs-v0.17.1>
  - Manifest: <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/Cargo.toml>
  - Changelog: <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/CHANGELOG.md>

### Supported PHP versions
- **`[verified from docs/source]`** `ext-php-rs-build` (`ApiVersion`) recognizes PHP API versions **8.0 through 8.6**:
  - `Php80` (`20200930`), `Php81` (`20210902`), `Php82` (`20220829`), `Php83` (`20230831`), `Php84` (`20240924`), `Php85` (`20250925`), `Php86` (`20260924`, upper bound `MAX_API_VERSION = 20_261_112`).
  - Source: <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/crates/php-build/src/lib.rs>
- **`[verified from docs/source]`** Effective minimum supported version in `build.rs` is **PHP 8.1** when the default `enum` Cargo feature is enabled (`PHP 8.0` only compiles with `default-features = false` and emits an EOL warning). `README.md` states: *"PHP 8.1 or later... PHP versions, that no longer receive security updates, will no longer be supported."*
  - Sources:
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/build.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/README.md>
- **`[verified from docs/source]`** Upstream CI tests PHP **`8.1`, `8.2`, `8.3`, `8.4`, `8.5`, `8.6`** on both `nts` and `ts` (ZTS) across Linux, macOS, and Windows (Windows requires nightly Rust for `abi_vectorcall`; Linux/macOS support stable Rust).
  - Source: <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/.github/workflows/build.yml>

### Relevance to `ext-ownership`
- **`[verified from docs/source]`** Both targets in `docs/design.md` (**PHP 8.4 and PHP 8.5 NTS on Linux x86_64**) are first-class supported and CI-tested in `0.17.1`.
- **`[verified from docs/source]`** Pinning `0.17.1` (rather than `0.16.x`) is strongly advantageous because `0.17.0` added borrow-checked `RefCell<Option<T>>` payloads in `ZendClassObject<T>` (turning reentrant `&mut self` / aliasing UB into PHP `Error`s), true uncloneable classes (`clone_obj = None`, `ReflectionClass::isCloneable() === false`), `#[php(no_constructor)]`, `GcTrace`, and bailout-safe `PhpException::throw`.
  - Source: <https://ext-php.rs/migration-guides/v0.17.html>

---

## 2. Class-Level Requirements vs. `ext-php-rs` Public API

### Summary matrix

| Requirement (`docs/design.md` §§4, 6.2) | Expressible via public API? | Mechanism (macro / attribute / flag) | Status |
|---|---|---|---|
| `final` class | **Yes** | `#[php(flags = ClassFlags::Final)]` | `[verified from docs/source]` |
| Private constructor (no direct `new`) | **Yes** (2 options; doc discrepancy noted) | Omit constructor (throws in synthesized public `__construct`) **or** `#[php(vis = "private")] pub fn __construct(...)` | `[verified from docs/source]` |
| Uncloneable | **Yes** (automatic) | Do **not** implement `Clone` on the `#[php_class]` struct | `[verified from docs/source]` |
| Non-serializable | **Yes** (automatic + flag) | Auto-applied `ClassFlags::NotSerializable` (`ZEND_ACC_NOT_SERIALIZABLE`) on PHP 8.1+ for all `#[php_class]` | `[verified from docs/source]` |
| No dynamic properties | **Yes** | `#[php(flags = ClassFlags::NoDynamicProperties)]` (combine with `.union(...)`) | `[verified from docs/source]` |
| Custom object handlers / `free_obj` hook | **No** (not in public API) | `ClassMetadata::handlers()` is immutable `&ZendObjectHandlers`; `ClassBuilder` hides `ce`/`object_override` | `[verified from docs/source]` |
| `Drop` integration for wrapped Rust struct | **Yes** (automatic) | Standard `impl Drop for MyStruct`; invoked in `ZendObjectHandlers::free_obj` | `[verified from docs/source]` |

### Detailed findings

#### 2.1 `final` class
- **`[verified from docs/source]`** Expressible via `#[php_class]` + `#[php(flags = ext_php_rs::flags::ClassFlags::Final)]`, which maps to `ZEND_ACC_FINAL`.
  - Sources:
    - <https://ext-php.rs/macros/classes.html>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/flags.rs>
- **`[verified from docs/source]`** + **`[inferred]`** Combining multiple flags: `#[php_class]` emits `const FLAGS: ClassFlags = <expr>;` verbatim (`crates/macros/src/class.rs`). Because `ClassFlags` is generated with `bitflags = "2"`, `|` (`BitOr`) is not `const fn`; combine flags in `#[php(flags = ...)]` using `.union(...)`, e.g.:
  ```rust
  #[php_class]
  #[php(name = "Ownership\\OwnedVec")]
  #[php(flags = ClassFlags::Final.union(ClassFlags::NoDynamicProperties))]
  pub struct OwnedVec { /* ... */ }
  ```
  - Source: <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/crates/macros/src/class.rs>
- **`[verified from docs/source]`** **Pitfall:** Do **not** call `builder.flags(...)` inside a `#[php(modifier = ...)]` function. In `ModuleBuilder::class`, `T::BUILDER_MODIFIER` runs *before* `.flags(T::FLAGS)` (which assigns `self.ce.ce_flags = flags.bits()`), so flags set in a modifier are overwritten.
  - Sources:
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/builders/module.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/builders/class.rs>

#### 2.2 Private constructor (no direct `new` from PHP)
- **`[verified from docs/source]`** **Option A — Default behavior (omit constructor and omit `#[php(no_constructor)]`):** `ClassBuilder::object_override` registers a `public function __construct()` whose handler throws `Exception("You cannot instantiate this class from PHP.")`. The class can still be created and returned from Rust static methods such as `OwnedVec::fromArray(...)`. Note that reflection/stubs will show a `public` constructor rather than `private function __construct()`.
  - Sources:
    - <https://ext-php.rs/macros/impl.html>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/builders/class.rs>
- **`[verified from docs/source]`** **Option B — Explicit `private function __construct()` via `#[php(vis = "private")]`:** In `#[php_impl]`, a method named `__construct` (or annotated with `#[php(constructor)]`) accepts `#[php(vis = "private")]` (e.g., returning `PhpResult<Self>` with `Err(...)`). The macro stores `opts.vis` into `ConstructorMeta { flags: Some(MethodFlags::Private), .. }`, and `ClassBuilder::object_override` passes `flags.unwrap_or(MethodFlags::Public)` to `self.method(...)`.
  - **Docs/source discrepancy `[verified from docs/source]`:** `guide/src/macros/impl.md` is internally inconsistent: its Abstract Methods section demonstrates `#[php(vis = "protected")] pub fn __construct() -> Self`, whereas its Constructors section still contains an outdated sentence stating *"Constructors cannot use the visibility or rename attributes listed above."* The macro source confirms `vis` is wired through to `MethodFlags` (while `abstract` and `final` are rejected on constructors). Verify generated stubs (`cargo php stubs`) and `ReflectionMethod::isPrivate()` in the P0 spike.
  - Sources:
    - <https://ext-php.rs/macros/impl.html>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/crates/macros/src/impl_.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/crates/macros/src/function.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/builders/class.rs>
- **`[verified from docs/source]`** **Defense against `ReflectionClass::newInstanceWithoutConstructor()`:** Do **not** implement `Default` on `OwnedVec`, `VecReadLease`, or `VecWriteLease`. When `T` does not implement `Default`, `T::default_init()` returns `None` and `create_object` constructs `ZendClassObject::new_uninit` (`RefCell::new(None)`). Any subsequent method call (`&self`/`&mut self`) or `clone` returns `BorrowError::Uninitialized`, throwing PHP `Error("Object of class ... is not initialized")`, and `free_obj` handles `None` safely. (If `T` implemented `Default`, `newInstanceWithoutConstructor()` would silently produce a default-initialized instance.)
  - Sources:
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/builders/class.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/types/payload.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/zend/handlers.rs>

#### 2.3 Uncloneable
- **`[verified from docs/source]`** Expressible automatically by **not implementing `std::clone::Clone`** on the `#[php_class]` struct.
  - `#[php_class]` generates `RegisteredClass::clone_fn()` via autoref specialization (`CloneProbe`), returning `None` when `!Clone`.
  - `ZendObjectHandlers::init` sets `(*ptr).clone_obj = T::clone_fn().map(|_| Self::clone_obj::<T> as _)` — i.e., `NULL` (`None`).
  - In v0.17+, `clone $obj` throws `Error("Trying to clone an uncloneable object of class ...")`, `ReflectionClass::isCloneable()` returns `false`, and failed clones do not call `__destruct`.
  - **Pitfall:** Do not define a PHP `__clone` method on the class; doing so makes `ReflectionClass::isCloneable()` return `true` even though `clone` still throws.
  - Sources:
    - <https://ext-php.rs/macros/classes.html>
    - <https://ext-php.rs/migration-guides/v0.17.html>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/class.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/zend/handlers.rs>

#### 2.4 Non-serializable (block `serialize` / `unserialize`)
- **`[verified from docs/source]`** Automatically enforced by `ext-php-rs` for every `#[php_class]`. In `ClassBuilder::register`, whenever `self.object_override.is_some()`, `ext-php-rs` unconditionally sets `class.ce_flags |= ClassFlags::NotSerializable.bits()` (`ZEND_ACC_NOT_SERIALIZABLE`) on PHP 8.1+ (and `zend_class_serialize_deny` / `zend_class_unserialize_deny` on PHP 8.0).
- **`[verified from docs/source]`** `ClassFlags::NotSerializable` (`#[cfg(php81)]`) is also publicly exposed in `ext_php_rs::flags::ClassFlags` if you wish to state it explicitly in `#[php(flags = ...)]`.
- **`[inferred]`** On PHP 8.4/8.5, `ZEND_ACC_NOT_SERIALIZABLE` causes Zend to reject both `serialize()` and `unserialize()` (including crafted `O:...` payloads) with an `Exception` (`Serialization/Unserialization of '...' is not allowed`). Confirm both `serialize()` and `unserialize()` payloads in the P0 spike.
  - Sources:
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/builders/class.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/flags.rs>

#### 2.5 No dynamic properties
- **`[verified from docs/source]`** Expressible via `#[php(flags = ClassFlags::NoDynamicProperties)]` (or `ClassFlags::Final.union(ClassFlags::NoDynamicProperties)`), mapping to `ZEND_ACC_NO_DYNAMIC_PROPERTIES`.
  - Source: <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/flags.rs>
- **`[verified from docs/source]`** + **`[inferred]`** For any property name not registered as a Rust field/getter/setter, `ZendObjectHandlers::write_property` delegates to `zend_std_write_property`, which enforces `ZEND_ACC_NO_DYNAMIC_PROPERTIES` and throws `Error("Cannot create dynamic property ...")`. Verify in the P0 spike.
  - Source: <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/zend/handlers.rs>

#### 2.6 Custom object handlers or `free_obj` hooks
- **`[verified from docs/source]`** **Not expressible via the high-level public API.**
  - `ClassMetadata<T>` stores `handlers: OnceCell<ZendObjectHandlers>` privately and only exposes `pub fn handlers(&self) -> &ZendObjectHandlers` (immutable), initialized once by `ZendObjectHandlers::new::<T>()`.
  - `ZendObjectHandlers::init::<T>(ptr)` copies `std_object_handlers` and hardcodes exactly 10 handler slots: `free_obj`, `clone_obj` (only if `T::clone_fn().is_some()`), `read_property`, `write_property`, `get_properties`, `get_gc`, `has_property`, `get_property_ptr_ptr`, `unset_property`, and `compare`. Other handlers (e.g., `get_debug_info`, `cast_object`, `dtor_obj`, `do_operation`) remain the defaults from `std_object_handlers`.
  - `ClassBuilder` keeps `ce`, `object_override`, and `register` private; `object_override::<T>()` hardcodes `create_object::<T>` which assigns `obj.std.handlers = meta.handlers()`. Even a `#[php(modifier = ...)]` callback cannot override `registration` or `object_override`, because `ModuleBuilder::class` applies `.object_override::<T>().registration(...)` *after* calling `modifier`.
  - Sources:
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/class.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/zend/handlers.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/builders/class.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/builders/module.rs>
- **`[verified from docs/source]`** + **`[inferred]`** **Impact on `ext-ownership` (§6.2):**
  - A custom `free_obj` hook is **not needed** for MVP (`OwnedVec` / `VecReadLease` / `VecWriteLease`), because `ZendObjectHandlers::free_obj::<T>` already runs Rust `Drop` (see §2.7).
  - With zero `#[php(prop)]` / getter properties declared, `get_properties` returns only the empty `zend_std_get_properties` table and `compare` calls `zend_std_compare_objects` without exposing Rust internals.
  - If custom `var_dump()` output is desired without raw handlers, `__debugInfo()` can be exported as a normal PHP magic method in `#[php_impl]` (`"__debug_info"` is recognized in `crates/macros/src/parsing.rs`).
  - Source: <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/crates/macros/src/parsing.rs>

#### 2.7 `Drop` integration for the wrapped Rust struct
- **`[verified from docs/source]`** Fully supported out of the box via standard Rust `impl Drop for T`.
- `ZendObjectHandlers::free_obj::<T>` (automatically installed on every `#[php_class]`) does:
  1. Looks up `ZendClassObject::<T>::from_zend_obj(obj)` (safely skips if uninitialized / `None`).
  2. Runs `drop(unsafe { obj.take_unguarded() })` inside `std::panic::catch_unwind`.
     - Using `take_unguarded()` moves `Option<T>` out **even if a prior Zend bailout skipped releasing a `RefCell` borrow guard**, so `Drop` still runs at request shutdown.
     - Moving the value out before calling `drop()` ensures that if `Drop` somehow re-enters PHP on `$this`, PHP sees an uninitialized object rather than aliasing/UAF.
     - If `Drop` panics, `catch_unwind` prevents UB across `extern "C"` and emits `E_WARNING` (`"Rust panic in Drop for <Class>: ..."`) instead of throwing (exceptions are illegal during GC and shutdown).
  3. Always calls `zend_object_std_dtor(object)` afterwards.
- Sources:
  - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/zend/handlers.rs>
  - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/types/class_object.rs>
  - <https://ext-php.rs/exceptions.html>

---

## 3. Escape Hatch for Features Outside the Public API & Risk Profile

### What the escape hatch actually is
- **`[verified from docs/source]`** **There is no separate `ext-php-rs-sys` crate.** Raw `bindgen`-generated bindings to the Zend C API live directly in **`ext_php_rs::ffi`** (`src/lib.rs`, `src/ffi.rs`, generated by `build.rs` against `src/wrapper.h`).
- **`[verified from docs/source]`** **Allowlist extension via `EXT_PHP_RS_ALLOWED_BINDINGS`:** By default, `build.rs` only emits bindings for symbols listed in `allowed_bindings.rs`. Extensions can expose additional Zend C symbols by setting a comma-separated list in `EXT_PHP_RS_ALLOWED_BINDINGS` (e.g., via `.cargo/config.toml` `[env]`). Those symbols then appear under `ext_php_rs::ffi`.
  - Sources:
    - <https://ext-php.rs/advanced/allowed_bindings.html>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/ffi.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/build.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/allowed_bindings.rs>
- **`[verified from docs/source]`** **Header boundary limitation:** `bindgen` only parses `src/wrapper.h` (which includes `php.h`, `zend_exceptions.h`, `zend_inheritance.h`, `zend_interfaces.h`, `zend_attributes.h`, `zend_ini.h`, `main/SAPI.h`, etc., plus `zend_observer.h` / `zend_extensions.h` under feature `observer`). Symbols from headers **not** included in `src/wrapper.h` (e.g., `ext/spl/spl_exceptions.h` for `spl_ce_*` or `zend_fibers.h`) are **not** generated even if added to `EXT_PHP_RS_ALLOWED_BINDINGS`. Reaching them requires either runtime lookup (e.g., `ClassEntry::try_find` or `zend_hash_str_find_ptr_lc` on `CG(class_table)`), manual `unsafe extern "C"` declarations, or a small C shim compiled by the extension's own `build.rs`.
  - Source: <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/wrapper.h>
- **`[verified from docs/source]`** **Direct raw-struct access:** `ZendObjectHandlers`, `ClassEntry`, `ModuleEntry`, and `Zval` are direct `type` aliases (or `#[repr(C)]` wrappers) over raw `ffi::*` structs, so low-level mutations are possible via `unsafe` (e.g., manual `ClassBuilder` registration without `ModuleBuilder::class`, or mutating `ClassEntry` in a custom MINIT hook).
  - Sources:
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/zend/handlers.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/zend/class.rs>

### Risk assessment
1. **PHP minor-version ABI / signature drift `[verified from docs/source]`:** The `allowed_bindings` guide explicitly warns that raw symbols may not exist or may change signatures across PHP versions. Examples visible in `ext-php-rs` itself: `zend_is_true` changed from `c_int` to `bool` in PHP 8.4 (`src/zend/handlers.rs`), and `zend_object_handlers.offset` / `zend_call_known_function` changed in PHP 8.6 (`src/ffi.rs`, `src/zend/handlers.rs`).
   - Sources: <https://ext-php.rs/advanced/allowed_bindings.html>, <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/ffi.rs>
2. **Loss of panic & bailout boundaries `[verified from docs/source]`:** Hand-written `extern "C"` callbacks bypass `ext-php-rs` macro wrappers. Any Rust panic crossing `extern "C"` aborts the process unless wrapped in `ext_php_rs::zend::run_handler` (or `catch_unwind`), and any Zend `longjmp` bailout across raw FFI skips Rust `Drop`s unless guarded with `BailoutGuard`.
   - Sources: <https://ext-php.rs/exceptions.html>, <https://ext-php.rs/advanced/bailout_guard.html>
3. **Invariants on `ZendClassObject<T>` layout & handlers `[inferred]`:** Replacing `create_object` or `ZendObjectHandlers` manually risks violating `ZendClassObject::<T>::std_offset()`, `RefCell<Option<T>>` initialization/borrow state, `get_gc`, or `free_obj` destruction, leading directly to UAF, double-free, or leaks.
4. **Module-restart UAF `[verified from docs/source]`:** Caching raw `*mut zend_class_entry` / `&'static ClassEntry` across module restarts (e.g., FrankenPHP worker restarts or `opcache_reset()`) dangles after MSHUTDOWN frees class entries.
   - Source: <https://ext-php.rs/advanced/minit_memory.html>
5. **Build-config fragility `[inferred]`:** Relying on `EXT_PHP_RS_ALLOWED_BINDINGS` in `.cargo/config.toml` couples build correctness to Cargo env configuration (easy to miss in downstream builds or custom CI invocations).

**Recommendation for `ext-ownership`:** Keep MVP (`v0`) 100% on the safe public API for class flags, uncloneable, non-serializable, `Drop`, and exceptions where possible; isolate any unavoidable raw Zend access (e.g., raw `zval` `IS_REFERENCE` inspection from §4.5 or MINIT `LogicException` lookup from §6.3) inside a single, narrowly audited adapter module (`crates/ownership-php/src/ffi.rs`, matching `docs/design.md` §6.2).

---

## 4. Panics, Returning Errors as PHP Exceptions, & Custom Exception Classes

### How Rust panics surface in PHP
- **`[verified from docs/source]`** Rust panics **never cross `extern "C"`** at any `ext-php-rs`-generated or installed PHP call entry point:
  - Exported functions, methods, static methods, constructors, `#[php_impl_interface]` methods, and `Closure` calls run inside `ext_php_rs::zend::run_handler`, which runs `try_catch` (`zend_try` + `std::panic::catch_unwind`).
  - Object handlers (`read_property`, `write_property`, `get_properties`, `get_property_ptr_ptr`, `unset_property`, `has_property`, `compare`, `clone_obj`) wrap bodies in `catch_panic` (`catch_unwind` without `setjmp`).
  - On panic, Rust unwinds frames inside the handler (running their `Drop`s), catches the payload, and throws a PHP **`\Error`** (`ce::error()`) with message `"Rust panic: <message>"` (or `"Rust panic: non-string panic payload"` for non-string payloads). Catchable by `catch (\Error)` or `catch (\Throwable)`, **not** `catch (\Exception)`. The process continues normally.
  - If a PHP exception is already pending, `PhpException::throw()` is a no-op so the existing exception and stack trace are preserved.
  - A panic inside `Drop` during `free_obj` emits an **`E_WARNING`** (`"Rust panic in Drop for <Class>: ..."`), not an exception.
- **`[verified from docs/source]`** **Cases that still abort the process:**
  - Double panic (e.g., a `Drop` panics while unwinding).
  - Building with `panic = "abort"`.
  - Panics in engine-internal hooks outside PHP call frames (observer, `zend_extension`, module globals ctor/dtor, embed `Sapi` trampolines).
  - Panics in hand-written `extern "C"` hooks (`info_function`, RINIT, RSHUTDOWN, `post_deactivate_function`, `startup_function`, stream wrappers, or manual `FunctionBuilder::new` handlers that omit `zend::run_handler`).
- Sources:
  - <https://ext-php.rs/exceptions.html>
  - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/zend/try_catch.rs>
  - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/zend/handlers.rs>

### How Rust errors return as PHP exceptions
- **`[verified from docs/source]`** Return `PhpResult<T>` (alias for `Result<T, PhpException>`) or `Result<T, E>` where `E: Into<PhpException>`. `IntoZval` is implemented for `Result<T, E>`, and `ConstructorResult<T>` converts from `Result<T, E>`; returning `Err(e)` automatically calls `PhpException::throw()`.
- **`[verified from docs/source]`** `PhpException` constructors and helpers:
  - `PhpException::new(message: String, code: i32, ex: &'static ClassEntry)`
  - `PhpException::from_message(message: String)` (uses `ce::exception()`)
  - `PhpException::from_class::<T: RegisteredClass>(message: String)` (uses `T::get_metadata().ce()`)
  - `.with_object(zval)` / `.set_object(Some(zval))` for throwing an instantiated exception object with custom properties.
  - `From` is implemented for `String`, `&str`, `ext_php_rs::error::Error` (and `anyhow::Error` behind feature `anyhow`).
- **`[verified from docs/source]`** **Bailout-safe throwing (fixed in `0.17.0`, PR #863):** `PhpException::throw` copies the Rust `String` message into a request-scoped `ZendStr` and drops the Rust `String` *before* calling `zend_throw_exception`, preventing Rust heap leaks if Zend bails out while throwing. If the target class cannot be thrown (e.g., interface/abstract class or NUL byte in message), `throw()` falls back to throwing `\Error` describing the failure.
- Sources:
  - <https://ext-php.rs/exceptions.html>
  - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/exception.rs>
  - <https://github.com/extphprs/ext-php-rs/pull/863>

### Registering custom exception classes (and SPL caveats for `docs/design.md` §6.3)
- **`[verified from docs/source]`** Custom exception classes are registered as `#[php_class]` structs using `#[php(name = "...")]` and `#[php(extends(...))]`, registered via `module.class::<MyException>()` in `#[php_module]`:
  ```rust
  #[php_class]
  #[php(name = "Ownership\\OwnershipException")]
  #[php(extends(ce = ce::exception, stub = "\\Exception"))]
  #[php(no_constructor)]
  #[derive(Default)]
  pub struct OwnershipException;

  #[php_class]
  #[php(name = "Ownership\\MovedValueException")]
  #[php(extends(OwnershipException))]
  #[php(no_constructor)]
  #[derive(Default)]
  pub struct MovedValueException;
  ```
  - **Register parent before children** in `ModuleBuilder::class::<...>()`, because `#[php(extends(OwnershipException))]` calls `OwnershipException::get_metadata().ce()` during MINIT (`crates/macros/src/class.rs`, `src/builders/class.rs`).
  - **Derive `Default`** (and optionally `#[php(no_constructor)]` so PHP subclasses/callers inherit `Exception::__construct`): `zend_throw_exception` calls `create_object` without calling `__construct`, so `T::default_init()` initializes the Rust backing immediately (`src/builders/class.rs` lines 324–337, `guide/src/macros/impl.md`).
  - Sources:
    - <https://ext-php.rs/macros/classes.html>
    - <https://ext-php.rs/macros/impl.html>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/tests/src/integration/exception/mod.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/builders/class.rs>
- **`[verified from docs/source]`** **Critical caveat for `docs/design.md` §6.3 (SPL exceptions `LogicException`, `InvalidArgumentException`, `OutOfBoundsException`, `OverflowException`):**
  1. `ext_php_rs::zend::ce` (`src/zend/ce.rs`) **only** provides core Zend class entries (`ce::exception()`, `ce::error()`, `ce::error_exception()`, `ce::type_error()`, `ce::value_error()`, `ce::arithmetic_error()`, `ce::division_by_zero_error()`, `ce::compile_error()`, `ce::parse_error()`, `ce::argument_count_error()`, `ce::unhandled_match_error()`). It does **not** expose SPL exceptions (`LogicException`, `InvalidArgumentException`, `OutOfBoundsException`, `OverflowException`).
  2. **At request time (throwing built-in SPL exceptions):** `ClassEntry::try_find("InvalidArgumentException")` (and `"OutOfBoundsException"`, `"OverflowException"`) works via the public API during request execution because `EG(class_table)` is populated after RINIT. Do not cache the returned `&'static ClassEntry` in a `static` across module restarts (`minit_memory.md`).
  3. **At MINIT (`Ownership\OwnershipException extends LogicException`):** `ClassEntry::try_find("LogicException")` calls `ExecutorGlobals::get().class_table()?` (`src/zend/class.rs`), which is **`NULL` during MINIT** (confirmed by comment in `src/builders/class.rs`: *"`EG(class_table)` is only set at request startup, so this reads `CG(class_table)`"*). Additionally, `ModuleBuilder` sets `deps: ptr::null()` on `zend_module_entry` (`src/builders/module.rs`), so there is no public API to declare a `zend_module_dep` on `spl`.
  4. **`[inferred]`** **P0 options for `OwnershipException extends LogicException`:** (a) Look up `"logicexception"` in `CG(class_table)` during MINIT via `ext_php_rs::ffi` (`ext_php_rs_compiler_globals` + `zend_hash_str_find_ptr_lc`, matching `src/builders/class.rs::ensure_class_name_free`), relying on `spl` being statically compiled into PHP 8.4/8.5 and initialized before dynamically loaded extensions — verify in P0; or (b) have `OwnershipException` extend `ce::exception()` if avoiding raw `CG(class_table)` lookup.
  - Sources:
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/zend/ce.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/zend/class.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/builders/class.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/builders/module.rs>

---

## 5. Known Issues: Fibers, GC, and Request Shutdown Ordering

### 5.1 Fibers
- **`[not found]`** **No Fiber-specific documentation, tests, or reported issues exist** in `ext-php.rs`, `extphprs/ext-php-rs` source/tests, or GitHub issues/PRs (searching `fiber`/`fibers` on `extphprs/ext-php-rs` returns only 3 unrelated closed async-Tokio items: `#629`, `#191`, `#274`).
  - Search endpoint checked: <https://github.com/extphprs/ext-php-rs/issues?q=fiber>
- **`[inferred]`** **Architectural interactions deduced from verified `ext-php-rs` internals:**
  - **Safe path (matches `docs/design.md` §§4.4 & 6.2):** When Rust native methods never call back into PHP userland, PHP cannot call `Fiber::suspend()` while a Rust stack frame is active. Because `ext-ownership` keeps logical borrow state on the heap (`State<T>` via `Rc`/`Weak`) rather than holding `ClassRef`/`ClassRefMut` across PHP calls, suspending a Fiber between `borrow()`/`borrowMut()` and `release()` does not conflict with `ZendClassObject`'s `RefCell` or `BailoutGuard`.
  - **Hazard if a Rust method calls a PHP callback that suspends a Fiber:**
    1. Any `ClassRef` / `ClassRefMut` (`RefCell` guard in `ZendClassObject<T>`) held on the suspended Fiber's C stack remains active while another Fiber runs on the same OS thread, causing `BorrowError` (`Error: Cannot use/modify object...`) if the other Fiber accesses that object (`src/types/payload.rs`).
    2. `BailoutGuard` stores cleanup entries in a single OS-thread-local `CLEANUP_STACK` (`thread_local!`, `src/zend/bailout_guard.rs`), and `try_catch` snapshots its `depth`. Because PHP Fibers switch C stacks on the **same OS thread**, interleaved `try_catch`/`BailoutGuard` frames across suspended Fibers could corrupt stack-depth assumptions or run the wrong Fiber's cleanups on bailout.
  - Sources examined for inference:
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/zend/bailout_guard.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/types/payload.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/zend/try_catch.rs>

### 5.2 Garbage Collection (GC)
- **`[verified from docs/source]`** **Historical cycle-collection bug resolved in `0.17.0` (Issue #822 / PR #824):** Before `0.17.0`, PHP values stored inside Rust struct fields were invisible to PHP's cycle collector, leaking cycles until request shutdown; additionally, using `zend_std_get_gc` with a custom `get_properties` handler risked tripping `HT_ASSERT_RC1` and freeing zvals mid-walk (explained in `src/zend/handlers.rs`). `0.17.0` added `ZendObjectHandlers::get_gc` and `unsafe trait GcTrace` (`src/gc.rs`), automatically tracing `Zval`, `ZBox<ZendObject>`, `ZBox<ZendClassObject<T>>`, owned `ZendCallable`, and standard containers (`Option`, `Box`, `Vec`, `[T; N]`, `HashMap`, `BTreeMap`).
  - Sources:
    - <https://github.com/extphprs/ext-php-rs/issues/822>
    - <https://github.com/extphprs/ext-php-rs/pull/824>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/gc.rs>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/zend/handlers.rs>
    - <https://ext-php.rs/macros/classes.html>
- **`[verified from docs/source]`** **Remaining documented GC limitations in `0.17.1`:**
  - PHP values stored inside `ZBox<ZendHashTable>`, `Rc`, `Arc`, `RefCell`, `Cell`, `Mutex`, or Rust closures are **not** traced by `GcTrace`; cycles through them stay allocated until request shutdown (`guide/src/macros/classes.md`, `src/gc.rs`).
  - While a `&mut self` method is running, `get_gc` skips tracing the object's Rust fields (`unguarded()` returns `None`); collection of cycles involving that object is deferred to a later GC pass.
  - `Drop` invoked by the GC cannot throw PHP exceptions; panics become `E_WARNING`.
- **`[inferred]`** **Impact on `ext-ownership`:** Because `OwnedVec`, `VecReadLease`, and `VecWriteLease` store no PHP `Zval`s or objects inside Rust (`docs/design.md` §6.1), no GC cycle can pass through Rust fields. External PHP cycles (e.g., closures capturing `$owner` or `$lease`) are collected normally by PHP's GC, which then triggers `free_obj` and Rust `Drop`.

### 5.3 Request Shutdown Ordering, Bailouts, Worker Mode, & Module Restarts
- **`[verified from docs/source]`** **Zend bailout skips Rust destructors and leaves `ZendClassObject` borrowed until request end:**
  - Fatal errors, `memory_limit` exhaustion, and `E_USER_ERROR` trigger a C `longjmp` bailout that skips Rust stack frames on Linux/macOS (without running local `Drop`s unless wrapped in `BailoutGuard`).
  - `guide/src/macros/classes.md` explicitly notes: *"A PHP fatal error during the call stops the function without the release of the borrow. The object stays borrowed until the end of the request."*
  - Crucially, `ZendObjectHandlers::free_obj` uses `take_unguarded()`, so when Zend frees the object store at request shutdown, the wrapped Rust struct's `Drop` **still runs** even if a bailout left the `RefCell` borrowed (`src/zend/handlers.rs`).
  - `exit()` and `die()` throw an internal exception on PHP 8 rather than bailing out, so Rust destructors run normally (`guide/src/advanced/bailout_guard.md`).
  - Sources:
    - <https://ext-php.rs/advanced/bailout_guard.html>
    - <https://ext-php.rs/macros/classes.html>
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/zend/handlers.rs>
- **`[verified from docs/source]`** **RSHUTDOWN / `post_deactivate` / MSHUTDOWN hooks & panic rules:**
  - `ModuleBuilder` exposes `request_startup_function`, `request_shutdown_function`, `post_deactivate_function`, `shutdown_function`, and `sapi_activate_function` (`src/builders/module.rs`).
  - None of the raw `extern "C"` lifecycle hooks (`startup_function`, `request_startup_function`, `request_shutdown_function`, `post_deactivate_function`) are wrapped in `run_handler`; panicking in them aborts the process (`guide/src/exceptions.md`).
  - `ext-php-rs` intentionally installs no automatic MSHUTDOWN cleanup hook; MINIT registration tables live in per-extension `static`s (`StaticModuleEntry`, `ClassMetadata<T>`) for the process lifetime (`guide/src/advanced/minit_memory.md`).
  - Sources:
    - <https://github.com/extphprs/ext-php-rs/blob/ext-php-rs-v0.17.1/src/builders/module.rs>
    - <https://ext-php.rs/exceptions.html>
    - <https://ext-php.rs/advanced/minit_memory.html>
- **`[not found]`** **Exact `free_obj` vs. `RSHUTDOWN` ordering guarantees** are not explicitly documented in `ext-php-rs` docs or tests.
  - **`[inferred]`** Because `ext-ownership` holds no request-scoped `Rc`/`Zval` in module globals (`docs/design.md` §6.2), each `OwnedVec` and lease cleans up independently inside `free_obj` (`Weak::upgrade()` safely handles arbitrary destruction order between owner and leases during shutdown).
- **`[verified from docs/source]`** **Worker mode & module restarts (PHP-FPM / FrankenPHP / embedded workers):**
  - In worker mode (including FrankenPHP workers), PHP does **not** run extension RINIT/RSHUTDOWN per request unless a fatal or memory-limit error forces a full `php_request_shutdown()` / `php_request_startup()` (`guide/src/advanced/worker_mode.md`; worker-reset and PHP 8.5 shutdown issues were fixed in Issue `#835` / PR `#847`). Use `ModuleBuilder::sapi_activate_function` if per-request initialization is needed in worker mode.
  - SAPIs that restart modules in-process (FrankenPHP worker restarts, `opcache_reset()`) free all `ClassEntry`s at MSHUTDOWN and re-run MINIT (PR `#807`). **Never cache `&'static ClassEntry`** (from `ClassMetadata::ce()`, `ce::*`, or `ClassEntry::try_find()`) in a `static`, `OnceLock`, or thread-local (`guide/src/advanced/minit_memory.md`).
  - Sources:
    - <https://ext-php.rs/advanced/worker_mode.html>
    - <https://ext-php.rs/advanced/minit_memory.html>
    - <https://github.com/extphprs/ext-php-rs/issues/835>
    - <https://github.com/extphprs/ext-php-rs/pull/847>
    - <https://github.com/extphprs/ext-php-rs/pull/807>
- **`[verified from docs/source]`** **Open issue relevant to memory accounting:** Issue `#854` (*Scoped Zend MM allocator (`ZendAlloc`)*) is still open; standard Rust heap allocations (`Vec<i64>`) bypass Zend's memory manager and are not counted toward PHP's `memory_limit` (confirming `docs/design.md` §11's rationale for explicit capacity bounds and FPM RSS testing).
  - Source: <https://github.com/extphprs/ext-php-rs/issues/854>

---

## 6. Checklist for P0 Feasibility Spike (`docs/design.md` §12)

Based on the verified gaps and inferences above, the P0 spike should explicitly verify on PHP 8.4 and 8.5 NTS with `ext-php-rs = "0.17.1"`:
1. `#[php(flags = ClassFlags::Final.union(ClassFlags::NoDynamicProperties))]` compiles and enforces both `final` and dynamic-property rejection (`Error`).
2. `#[php(vis = "private")] pub fn __construct(...)` works with `#[php_impl]`, reports `private` in `ReflectionMethod` and `cargo php stubs`, and blocks `new OwnedVec()`.
3. Omitting `Default` causes `ReflectionClass::newInstanceWithoutConstructor()` followed by any method call to throw `Error("Object of class ... is not initialized")` and drop cleanly.
4. Omitting `Clone` makes `clone` throw `Error` and `ReflectionClass::isCloneable() === false`; `serialize()` and `unserialize()` are rejected via auto-applied `ClassFlags::NotSerializable`.
5. `Ownership\OwnershipException extends LogicException` via `CG(class_table)` lookup at MINIT (or fallback decision to extend `\Exception`), plus request-time `ClassEntry::try_find` for `InvalidArgumentException`, `OutOfBoundsException`, and `OverflowException`.
6. `Drop` execution order across normal unset, exceptions, GC cycles, suspended Fibers (with userland `withRead`/`withWrite`), and PHP-FPM repeated requests.
