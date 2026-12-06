# Codex independent review — P0/P1 (2026-12-06)

Reviewer: Codex (codex-cli 0.164.0-alpha.9, read-only). Scope: crates/ownership-core, crates/spike, ADR-0001 vs docs/design.md §§5, 6.1, 6.3, 9.1, 11.

## Blocker

### `move_with` can restore an owner after a successful move

[owner.rs:138](/home/hatch/workspace/ext-ownership/crates/ownership-core/src/owner.rs:138) moves the payload out before calling a public closure. That closure can call `move_out()` on the new owner, return the resulting owner in `Err`, and pass the identity check at [owner.rs:145](/home/hatch/workspace/ext-ownership/crates/ownership-core/src/owner.rs:145). The original owner is then refilled at [owner.rs:154](/home/hatch/workspace/ext-ownership/crates/ownership-core/src/owner.rs:154).

The closure has observed a successful second move, yet an earlier moved-from owner becomes live again. This violates design §5 invariant I5 and means a failed `move_with` does not necessarily leave observable ownership state unchanged. The same closure can acquire and retain a lease before returning the owner: rollback then restores the original owner in `Shared` or `Exclusive`, although the API documents restoration to `Available` at [owner.rs:125](/home/hatch/workspace/ext-ownership/crates/ownership-core/src/owner.rs:125). The existing identity check proves allocation identity, not that the staged owner was untouched.

## Should-fix

### The §9.1 Miri requirement remains unmet

Design [§9.1](/home/hatch/workspace/ext-ownership/docs/design.md:339) requires Miri on applicable core tests. The [P1 note](/home/hatch/workspace/ext-ownership/docs/p1-core-note.md) explicitly says it was not run. `forbid(unsafe_code)` is useful but does not constitute that test. This is an outstanding validation requirement, not evidence of a detected memory-safety defect.

### Spike panic assertion does not prove the claimed exception

The ADR claims a Rust panic becomes a catchable PHP `Error` with a particular message at [ADR:86](/home/hatch/workspace/ext-ownership/docs/adr/0001-ffi-feasibility.md:86). The test at [07_panic_bailout.php:9](/home/hatch/workspace/ext-ownership/tests/spike/07_panic_bailout.php:9) catches any `Throwable` and prints it, but its assertion at [line 14](/home/hatch/workspace/ext-ownership/tests/spike/07_panic_bailout.php:14) checks only exit status and subsequent object usability. It would pass if `panicNow()` returned normally, or raised a different catchable exception. The recorded output supports the particular observed run; the regression assertion does not enforce the claim.

### Shutdown tests prove an observed Drop, not exactly-once Drop

The child-process checks at [07_panic_bailout.php:19](/home/hatch/workspace/ext-ownership/tests/spike/07_panic_bailout.php:19) only search for a Drop trace. They do not count occurrences, and the Fiber bailout case at [line 32](/home/hatch/workspace/ext-ownership/tests/spike/07_panic_bailout.php:32) does not assert the memory-limit failure or exit status. They support the ADR’s narrower statement that a trace was observed on those runs, but not exactly-once destruction or, for that Fiber assertion alone, that the intended bailout occurred. The lifecycle test’s purported final accounting at [04_drop_lifecycle.php:111](/home/hatch/workspace/ext-ownership/tests/spike/04_drop_lifecycle.php:111) is unconditional (`check(..., true, ...)`).

### Two GC claims assert less than the ADR states

The ADR says all three cycle types remain undropped until collection at [ADR:81](/home/hatch/workspace/ext-ownership/docs/adr/0001-ffi-feasibility.md:81). The object cycle checks that precondition at [04_drop_lifecycle.php:90](/home/hatch/workspace/ext-ownership/tests/spike/04_drop_lifecycle.php:90); the array-reference and closure cycles at [lines 94–109](/home/hatch/workspace/ext-ownership/tests/spike/04_drop_lifecycle.php:94) only check the count after collection. They do not establish when the Drop occurred.

## Notes

### Core table, precedence, and limits

For ordinary `OwnedVec` operations, the implementation follows the §5 table: checked shared acquisition, conflict rejection, move only from available, idempotent release, and weak leases that expire when the owner is dropped. Lease operations check released, owner existence, internal consistency, and payload borrowing before operation validation at [lease.rs:44](/home/hatch/workspace/ext-ownership/crates/ownership-core/src/lease.rs:44). The vector code checks the one-million-element limit and growth arithmetic before mutation, and uses checked addition for sums at [vec.rs:27](/home/hatch/workspace/ext-ownership/crates/ownership-core/src/vec.rs:27), [vec.rs:87](/home/hatch/workspace/ext-ownership/crates/ownership-core/src/vec.rs:87), and [vec.rs:137](/home/hatch/workspace/ext-ownership/crates/ownership-core/src/vec.rs:137). Shared-counter overflow is checked before state commit at [owner.rs:64](/home/hatch/workspace/ext-ownership/crates/ownership-core/src/owner.rs:64).

One exceptional internal-error path deserves explicit qualification: `release` marks the lease released before detecting contradictory accounting at [lease.rs:87](/home/hatch/workspace/ext-ownership/crates/ownership-core/src/lease.rs:87). Thus an `InternalState` return changes the lease state. The implementation documents this as fail-closed; it is an exception to a blanket claim that *every* failed operation changes no state. I found no normal public `OwnedVec` path to that contradictory accounting.

In the single-threaded design, leases hold `Weak` references and a temporary upgrade is confined to a native operation; I found no ordinary Weak-upgrade race or Drop ordering that creates simultaneous read and write capabilities. This conclusion excludes the `move_with` misuse described above.

### Reference model has independent structure, with bounded coverage

The property model uses separate owner IDs, payload records, reader counts, writer flags, and lease IDs at [model.rs:55](/home/hatch/workspace/ext-ownership/crates/ownership-core/tests/model.rs:55), rather than calling the implementation to calculate expected transitions. Its sum oracle uses `i128` at [model.rs:218](/home/hatch/workspace/ext-ownership/crates/ownership-core/tests/model.rs:218). It is therefore not simply executing the core twice. It still encodes the same assumptions manually, and its generated operations do not exercise `move_with`, forced internal inconsistency, or realistic counter overflow; passing it does not validate those paths.

### Spike scope remains limited

The ADR correctly records that FPM request reuse, bailout through a live Rust frame, wrapper allocation rollback, and callback reentrancy were not verified at [ADR:125](/home/hatch/workspace/ext-ownership/docs/adr/0001-ffi-feasibility.md:125). The alias, ordinary lifecycle, and Fiber tests provide useful evidence for the specific exercised paths; they do not establish all possible engine lifecycle paths. No tests were run during this read-only review.

## Fix pass (2026-12-06)

1. **Item 1 — `move_with` rollback blocker (fixed by Claude Code):**
   - [state.rs](/home/hatch/workspace/ext-ownership/crates/ownership-core/src/state.rs) adds a `generation: Cell<u64>` counter bumped on every `borrow`, `borrow_mut`, and `move_out` in [owner.rs](/home/hatch/workspace/ext-ownership/crates/ownership-core/src/owner.rs). On `Err((back, e))`, `Owner::move_with` verifies `Weak::ptr_eq`, unchanged generation, `BorrowState::Available`, and an empty source slot, failing closed with `OwnershipError::InternalState` (leaving `self` in `Moved`) if any check fails.
   - Verified the 6 regression tests in [lifecycle.rs](/home/hatch/workspace/ext-ownership/crates/ownership-core/tests/lifecycle.rs#L350-L455) (`move_with_rollback_happy_path_restores_available_payload`, `move_with_rollback_rejects_owner_from_move_out_inside_wrap`, `move_with_rollback_rejects_owner_with_retained_read_lease`, `move_with_rollback_rejects_owner_with_retained_write_lease`, `move_with_rollback_rejects_owner_borrowed_then_released_inside_wrap`, `move_with_rollback_rejects_wrong_owner_even_if_untouched`); all 73 `ownership-core` tests pass natively (`cargo test -p ownership-core`).

2. **Item 2 — Miri verification (§9.1):**
   - Installed/verified `nightly-x86_64-unknown-linux-gnu` (`rustc 1.102.0-nightly (522d96a57 2026-12-05)`, `miri 0.1.0 (522d96a570 2026-12-05)`, `rust-src`).
   - Non-proptest targets (`--lib`, `state_table`, `lifecycle`, `vec_ops`, `--doc`: 72 tests) all passed under Miri's default strict isolation.
   - `tests/model.rs` requires `getcwd` (for `proptest` failure persistence) and `PROPTEST_CASES` forwarding, so the full suite ran with `PROPTEST_CASES=16 MIRIFLAGS="-Zmiri-disable-isolation" cargo +nightly miri test -p ownership-core`. All 73 tests passed (0 failed, no UB or memory leaks; `tests/model.rs` took 710.83s). Recorded in [docs/p1-core-note.md](/home/hatch/workspace/ext-ownership/docs/p1-core-note.md).

3. **Item 3 — Spike test strengthening (`tests/spike/`):**
   - [07_panic_bailout.php](/home/hatch/workspace/ext-ownership/tests/spike/07_panic_bailout.php): `panicNow()` now emits an explicit `NO_EXCEPTION_THROWN` sentinel if no exception is thrown and asserts `exit=0`, `CAUGHT Error: Rust panic: spike panic in Handle#1`, post-panic usability (`after panic id=1 touch=1`), and exact-once shutdown drop (`drops=1/1`). All four shutdown scenarios across `opcache.enable_cli=0` and `1` (`uncaught exception`, `exit()`, `memory_limit` bailout, and suspended-Fiber `memory_limit` bailout) assert exact-once `[spike] drop Handle#N` (`drops=1/1`), plus the expected exit code (`255` for fatal/uncaught, `0` for `exit(0)`) and fatal message (`Uncaught Exception: uncaught` / `Allowed memory size`).
   - [04_drop_lifecycle.php](/home/hatch/workspace/ext-ownership/tests/spike/04_drop_lifecycle.php): added pre-collection assertions (`drops() - $b === 0` before `gc_collect_cycles()`) for both the array-reference cycle and closure-capture cycle, and replaced the unconditional `check('drop log', true, ...)` with an exact check that `drops() === 11`, `count($log) === 11`, and `$log === range(101, 111)`.
   - Ran both `tests/spike/run.sh` (debug) and `tests/spike/run.sh --release` on PHP 8.4.28 NTS: **79 passed, 0 failed** across all 7 scripts in both profiles (9 + 11 + 15 + 19 + 6 + 10 + 9). All strengthened assertions matched [ADR 0001](/home/hatch/workspace/ext-ownership/docs/adr/0001-ffi-feasibility.md), so no ADR correction was needed.
