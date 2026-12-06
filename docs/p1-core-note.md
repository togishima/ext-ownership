# P1 completion note: `ownership-core` (pure Rust core)

- Date: 2026-12-06
- Scope: design.md §4.5, §5, §6.1, §6.3, §9.1, §11 (capacity), §12 P1. No P2 work (no PHP bindings).
- Crate: `crates/ownership-core/` (workspace member). There is no PHP/Zend dependency, the only dev-dependency is `proptest`, and `lib.rs` has `#![forbid(unsafe_code)]`.

**Semantic deviations from the design: none.** The structural adjustments that §6.1 permits ("types and naming may be adjusted") are listed in §5 below, along with every place where the design left a choice open.

## 1. How to run

```sh
export PATH=~/.cargo/bin:$PATH
cargo test   -p ownership-core                      # all tests (~16 s debug, dominated by the property test)
cargo clippy -p ownership-core -- -D warnings       # also clean with --all-targets
cargo fmt    -p ownership-core --check
PROPTEST_CASES=20000 cargo test --release -p ownership-core --test model   # longer soak
```

Output of the gate run: `logs/p1-core-test.log`.

## 2. Test results (all executed, all passing)

| Target | Tests | Covers |
|---|---|---|
| `src/` unit tests | 6 | borrow-counter overflow (forced state), inconsistent accounting → `InternalState` fail-closed, amortized growth, capacity never above the limit, `usize` arithmetic overflow in capacity math |
| `tests/state_table.rs` | 19 | every cell of the §5 table (borrow / borrowMut / move / owner destruction / isMoved × Available / Shared(n) / Exclusive / Moved). Failure cells assert the exact error, an unchanged state, an unchanged payload, and that no borrow leaked (a writer is acquirable after the fixture is released) |
| `tests/lifecycle.rs` | 22 | design §4.2 example; 100 shared leases; only the last release re-enables the writer; double release is a no-op (including after a new writer exists); every op on a released lease; lease `Drop` auto-releases; owner drop → `OwnerDropped`, then release is a no-op; move through `Rc` "PHP aliases"; move chains; §6.3 precedence (4 tests); `move_with` commit / rollback / foreign-owner rejection; `Debug` hides the payload |
| `tests/vec_ops.rs` | 13 | import copy isolation, limit at 1,000,000 / 1,000,001, `get`/`set` bounds incl. negative and `i64::MIN/MAX`, checked sum both directions, snapshot independence, push/pop incl. empty pop, push and append at the limit leave the payload untouched |
| `tests/model.rs` (proptest) | 1 (2048 cases × up to 120 ops) | random NewOwner / Borrow / BorrowMut / Move / DropOwner / State / Release / DropLease / Count / Get / Sum / ToVec / Set / Push / Pop / Append against a naive reference model. Owners and leases have stable handle IDs. Every return value is compared exactly (including error variant and payload), and after **every** step all live owners' states and all live leases' statuses are compared too |
| doctests | 1 + 5 `compile_fail` | usage example; `Owner`, `ReadLease`, `WriteLease` are not `Clone`; a read lease has no `push`; `Owner` is not `Send` |

**Total: 67 tests passed, 0 failed.** In release mode, 20,000 proptest cases also passed.

To check that the property test can fail, three bugs were injected one at a time and then reverted (source restored byte-for-byte): non-idempotent release, move allowed while shared, and wrapping instead of checked sum. The model test caught each one and shrank it to a minimal failing input.

**Not run:** Miri (design §9.1 bullet 4). The installed toolchain is stable-only and the `miri` component is unavailable. The crate is `forbid(unsafe_code)`, so Miri would mainly re-check std. Recommended for CI with a nightly toolchain: `cargo +nightly miri test -p ownership-core` (likely with `PROPTEST_CASES=16`).

## 3. Public API surface

```rust
// owner (design: OwnedVec)
pub struct Owner<T>;                     // no Clone, !Send/!Sync
pub type OwnedVec = Owner<VecPayload>;
Owner::<T>::new(payload) -> Owner<T>
OwnedVec::from_vec(Vec<i64>) -> Result<OwnedVec>   // takes ownership, limit-checked
OwnedVec::from_slice(&[i64]) -> Result<OwnedVec>   // fallible copy (fromArray after P2 validation)
owner.state()      -> Result<OwnerState>  // Available | Shared(NonZeroUsize) | Exclusive | Moved
owner.is_moved()   -> Result<bool>
owner.borrow()     -> Result<ReadLease<T>>
owner.borrow_mut() -> Result<WriteLease<T>>
owner.move_out()   -> Result<Owner<T>>    // `move` is a Rust keyword
owner.move_with(|new_owner| Ok(r) | Err((new_owner, e))) -> Result<Result<R, E>>  // move with rollback, for P2

// leases (design: VecReadLease / VecWriteLease)
pub struct ReadLease<T>; pub struct WriteLease<T>;  // no Clone; hold Weak only
pub type VecReadLease = ReadLease<VecPayload>; pub type VecWriteLease = WriteLease<VecPayload>;
lease.status()  -> LeaseState            // Active | Released | OwnerDropped
lease.release() -> Result<()>            // idempotent; Drop does the same
read & write:  count() -> Result<usize>, get(i64) -> Result<i64>, sum() -> Result<i64>, to_vec() -> Result<Vec<i64>>
write only:    set(i64, i64), push(i64), append(&[i64]), pop() -> Result<i64>

// payload
pub struct VecPayload; pub const MAX_ELEMENTS: usize = 1_000_000;

// errors
pub enum OwnershipError { MovedValue, BorrowConflict(ConflictKind), ReleasedLease, OwnerDropped,
    OutOfBounds(OutOfBoundsKind), Overflow(OverflowKind), Capacity(CapacityError), InternalState(&'static str) }
ConflictKind  { ReadWhileWriting, WriteWhileReading, WriteWhileWriting, MoveWhileBorrowed }
OutOfBoundsKind { Index { index, len }, EmptyPop }
OverflowKind  { Sum, BorrowCounter }
CapacityError { LimitExceeded { requested, limit }, ArithmeticOverflow, AllocationFailed { requested } }
```

Indices are `i64` so P2 can pass PHP ints straight through. A negative index is `OutOfBounds`, not a conversion error.

## 4. Mapping to the design

### §5 state table

| Design | Core |
|---|---|
| Available / Shared(n) / Exclusive | `State.borrow: Cell<BorrowState>`, observable via `Owner::state()` |
| Moved | owner `slot == None` (`OwnerState::Moved`) |
| borrow: Available→Shared(1), Shared(n)→Shared(n+1), Exclusive→error, Moved→error | `Owner::borrow`: `BorrowConflict(ReadWhileWriting)` / `MovedValue`; `n+1` overflow → `Overflow(BorrowCounter)` |
| borrowMut: Available→Exclusive, else error | `Owner::borrow_mut`: `WriteWhileReading` / `WriteWhileWriting` / `MovedValue` |
| move: new owner + old Moved; error while borrowed or moved | `Owner::move_out` moves the `Rc` (O(1), no payload copy): `MoveWhileBorrowed` / `MovedValue` |
| owner destruction: Dropped in Available/Shared/Exclusive, no-op in Moved | dropping the `Owner` drops the only strong `Rc`. The payload is freed immediately and leases see `OwnerDropped`. A moved-from owner holds nothing, so its drop is a no-op |
| isMoved | `Owner::is_moved` |
| Lease Active / Released / OwnerDropped | `LeaseState` from `released: Cell<bool>` and `Weak::strong_count` |
| release idempotent in all states | `released.replace(true)` happens first, so the counter is given back at most once. If the `Weak` can't upgrade, release only marks the lease |
| lease Drop → auto-release through the same path | `impl Drop for LeaseCore` calls the same `release()`. It doesn't panic or call out |

### §6.1 invariants

- **I1**: there is exactly one strong `Rc`, inside one `Owner`. Neither `Owner` nor the leases implement `Clone` (doctest-checked). Moving takes the `Rc` out of the old slot.
- **I2**: there is a single `BorrowState` enum, so `Shared` and `Exclusive` can't both be set. The property test also asserts this on the model.
- **I3**: every lease op goes through `LeaseCore::live()`, which fails if the lease is released or the owner dropped.
- **I4**: `&mut` payload access exists only in `WriteLease::with_payload_mut`, which is crate-private. `ReadLease` has no mutators (checked with a `compile_fail` doctest).
- **I5**: nothing ever refills a `None` slot except `move_with`'s rollback, and that only happens before the move is committed (see §5.3).
- **I6**: acquire, release and move only touch the `Rc`, the `Cell` and the `Weak`. The `Probe` payload in `state_table.rs` is not `Clone` and counts its drops, and moving it causes no drop.
- **I7**: no public API returns a reference into the payload. The payload closure accessors are `pub(crate)`. Snapshots are owned `Vec<i64>` copies.

### §6.3 precedence

- **Lease operations:** `ReleasedLease` comes first, then `OwnerDropped`, then `InternalState` (lease kind inconsistent with the borrow state, or payload `RefCell` busy), then operation validation (`OutOfBounds`, `Overflow`, `Capacity`). This is implemented once, in `LeaseCore::live`, and tested in `lifecycle.rs` and the model.
- **Owner operations:** `InternalState` (owner slot busy) comes first, then `MovedValue`, then `BorrowConflict` or counter `Overflow`. The design states precedence only for leases, so this order is the natural extension.

### §4.5 and §11 payload rules

- Import copies the input (`from_slice`), or takes ownership of it without a copy (`from_vec`).
- `sum` uses checked addition, left to right. An intermediate overflow is an error even if later elements would bring the total back into range.
- `append` reserves (checking the limit, `usize` overflow and allocation) before writing anything.
- `pop` on an empty vec is `OutOfBounds(EmptyPop)`.
- `to_vec` makes an O(n) snapshot with a fallible allocation.
- The limit is `MAX_ELEMENTS = 1_000_000` per owner. All growth goes through `try_reserve_exact`. Growth doubles capacity, so push is amortized O(1) (about 20 reallocations for 10k pushes in the unit test), but capacity is clamped so it never exceeds the limit. `from_vec` trims surplus capacity above the limit.

## 5. Structural adjustments and decisions left open by the design

None of these change the published semantics.

1. **The borrow counter lives in a `Cell` next to the payload, not inside the payload's `RefCell`.** The §6.1 sketch is `Rc<RefCell<State { payload, borrow }>>`. The core uses `Rc<State { borrow: Cell<BorrowState>, payload: RefCell<T> }>` instead. The reason is the §6.1 rule that "ignoring an internal release conflict and leaving the borrow in place forever is not allowed". With this layout, release (and therefore lease `Drop`) never needs the payload `RefCell`, so a release can't fail because of a conflict. `RefCell::try_borrow*` is still used for payload access and for the owner slot, and both report `InternalState` if they are ever busy.
2. **Separate `ReadLease<T>` / `WriteLease<T>` types** sit on top of one private `LeaseCore { state: Weak, kind, released: Cell<bool> }`, instead of a single `Lease` with a runtime `kind`. This mirrors the two PHP classes, and it makes "write through a read lease" a compile error rather than an error cell.
3. **`Owner::move_with`** (an addition) lets P2 run the PHP object allocation for the new owner *after* the move is staged. If that allocation fails with a catchable error, it hands the owner back and the old owner becomes `Available` again (§6.1: "if creating the new owner fails with a catchable error, keep the old owner"; ADR 0001 §6 "wrapper creation failure → state rollback"). The old owner is observably `Moved` while the closure runs. Rollback accepts only the identical owner (checked with `Weak::ptr_eq`). A foreign owner or a moved-from husk gives `InternalState`, and the old owner stays `Moved` (fail-closed). Acquire needs no equivalent, because dropping the Rust lease is the RAII rollback.
4. **Release that contradicts the accounting** (unreachable unless an invariant is already broken) marks the lease released, leaves the counter unchanged, and returns `InternalState`. When this happens inside `Drop`, the error is discarded, because Drop must not panic and has no caller to report to.
5. **`state()` / `is_moved()` return `Result`**, because the owner slot is a `RefCell` and is checked with `try_borrow`. In practice they can't fail (nothing holds the slot borrow across a call).
6. **The PHP exception class for capacity errors is not specified in §6.3.** The core reports `Capacity(LimitExceeded | ArithmeticOverflow | AllocationFailed)`, and P2 must choose the mapping. A plausible choice is `LengthException` or `OverflowException` for the limit; an allocation failure is likely engine-level in PHP anyway. This should be recorded when P2 writes the exception mapping.
7. **`Released` takes priority over `OwnerDropped`** in `status()` once a lease whose owner was dropped is explicitly released. This follows the §6.3 precedence.

## 6. Other notes for P2

- **`Cargo.lock` changed.** Adding `proptest` (dev-only) added 22 third-party packages plus `ownership-core` itself. The diff only adds entries: no existing package version changed, so the spike's resolved graph is identical. The sha256 is now `dfe0c5417157974bb64ab50cb046d25b9d141a1b9c8a04f5975100100d45d376`. ADR 0001 §2 records the pre-P1 hash (`e689e6aa…`), and the ADR was not edited, as instructed.
- The core is `!Send`/`!Sync` (`Rc`). P2 must not store owners or leases in module globals (ADR §7).
- Keep PHP conversions outside core calls. `to_vec()` returns an owned `Vec`, so a `toArray` conversion that hits `memory_limit` can't do so while a core borrow is held (ADR §6, bailout item).
- `OwnedVec::from_vec` expects P2 to have already validated the PHP array (keys `0..n`, real ints, no references), and to have checked `count ≤ MAX_ELEMENTS` *before* building the `Vec`.

## 7. Recommended next PR

P2 binding crate `crates/ownership-php`: three concrete wrapper classes using the always-failing constructor (ADR §5.1), exception mapping per §6.3 plus item 6 above, the `move_with` rollback for `move()`, and PHPT cases from design §9.2 plus the carried-over `tests/spike/*`.

## Addendum (2026-12-06): Miri verification

- **Toolchain:** `rustc 1.102.0-nightly (522d96a57 2026-12-05)`, `miri 0.1.0 (522d96a570 2026-12-05)` (`nightly-x86_64-unknown-linux-gnu`, components `miri` and `rust-src`).
- **Strict isolation run (non-proptest targets):**
  ```sh
  export PATH=~/.cargo/bin:$PATH
  cargo +nightly miri test -p ownership-core --lib --test state_table --test lifecycle --test vec_ops
  cargo +nightly miri test -p ownership-core --doc
  ```
  All 72 tests passed under Miri's default strict isolation (`src/lib.rs`: 6, `tests/lifecycle.rs`: 28, `tests/state_table.rs`: 19, `tests/vec_ops.rs`: 13, doctests: 1 run + 5 `compile_fail`).
- **Property test (`tests/model.rs`) isolation note:** Running `tests/model.rs` with `MIRIFLAGS="-Zmiri-env-forward=PROPTEST_CASES"` failed immediately in `proptest::test_runner::FileFailurePersistence` with `unsupported operation: getcwd not available when isolation is enabled`. Because `PROPTEST_CASES=16` must also be visible to `model.rs` and `proptest` accesses `cwd` for failure persistence, the full suite was run with `-Zmiri-disable-isolation`:
  ```sh
  export PATH=~/.cargo/bin:$PATH
  PROPTEST_CASES=16 MIRIFLAGS="-Zmiri-disable-isolation" cargo +nightly miri test -p ownership-core
  ```
- **Combined single-command results (73 passed, 0 failed; no UB or leaks reported):**
  - `src/lib.rs` unit tests: 6 passed, 0 failed (7.19s)
  - `tests/lifecycle.rs`: 28 passed, 0 failed (5.38s; includes the 6 `move_with` generation-counter regression tests)
  - `tests/model.rs` (`PROPTEST_CASES=16`): 1 passed, 0 failed (710.83s)
  - `tests/state_table.rs`: 19 passed, 0 failed (3.34s)
  - `tests/vec_ops.rs`: 13 passed, 0 failed (55.67s)
  - doctests: 6 passed (1 run + 5 `compile_fail`), 0 failed (0.33s)
