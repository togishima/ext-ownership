//! Design §5 transition table: every cell, success and failure (design §9.1).
//!
//! Failure cells assert the error, an unchanged owner state, and an
//! unchanged payload. Afterwards all fixture leases are released and a
//! writer must be acquirable, so no borrow was leaked either.

use std::cell::Cell;
use std::num::NonZeroUsize;
use std::rc::Rc;

use ownership_core::{
    ConflictKind, LeaseState, OwnedVec, Owner, OwnerState, OwnershipError, VecReadLease,
    VecWriteLease,
};

const PAYLOAD: [i64; 3] = [1, 2, 3];

#[derive(Clone, Copy, Debug, PartialEq)]
enum Start {
    Available,
    Shared2,
    Exclusive,
    Moved,
}

const ALL: [Start; 4] = [
    Start::Available,
    Start::Shared2,
    Start::Exclusive,
    Start::Moved,
];

struct Fixture {
    owner: OwnedVec,
    reads: Vec<VecReadLease>,
    write: Option<VecWriteLease>,
    /// The owner that received the payload when `start == Moved`.
    moved_to: Option<OwnedVec>,
}

fn n(v: usize) -> NonZeroUsize {
    NonZeroUsize::new(v).unwrap()
}

fn setup(start: Start) -> Fixture {
    let owner = OwnedVec::from_slice(&PAYLOAD).unwrap();
    let mut fx = Fixture {
        owner,
        reads: Vec::new(),
        write: None,
        moved_to: None,
    };
    match start {
        Start::Available => {}
        Start::Shared2 => {
            fx.reads.push(fx.owner.borrow().unwrap());
            fx.reads.push(fx.owner.borrow().unwrap());
        }
        Start::Exclusive => fx.write = Some(fx.owner.borrow_mut().unwrap()),
        Start::Moved => fx.moved_to = Some(fx.owner.move_out().unwrap()),
    }
    assert_eq!(fx.owner.state().unwrap(), expected_state(start));
    fx
}

fn expected_state(start: Start) -> OwnerState {
    match start {
        Start::Available => OwnerState::Available,
        Start::Shared2 => OwnerState::Shared(n(2)),
        Start::Exclusive => OwnerState::Exclusive,
        Start::Moved => OwnerState::Moved,
    }
}

/// Asserts the fixture is exactly as `setup(start)` left it, including payload.
fn assert_unchanged(fx: Fixture, start: Start) {
    assert_eq!(fx.owner.state().unwrap(), expected_state(start));
    for r in &fx.reads {
        assert_eq!(r.status(), LeaseState::Active);
        assert_eq!(r.to_vec().unwrap(), PAYLOAD);
    }
    if let Some(w) = &fx.write {
        assert_eq!(w.status(), LeaseState::Active);
        assert_eq!(w.to_vec().unwrap(), PAYLOAD);
    }
    let Fixture {
        owner,
        reads,
        write,
        moved_to,
    } = fx;
    drop(reads);
    drop(write);
    let live = moved_to.as_ref().unwrap_or(&owner);
    assert_eq!(live.state().unwrap(), OwnerState::Available);
    let w = live.borrow_mut().expect("no borrow leaked");
    assert_eq!(w.to_vec().unwrap(), PAYLOAD);
}

// ---- borrow row ----

#[test]
fn borrow_available_gives_shared_1() {
    let fx = setup(Start::Available);
    let r = fx.owner.borrow().unwrap();
    assert_eq!(fx.owner.state().unwrap(), OwnerState::Shared(n(1)));
    assert_eq!(r.status(), LeaseState::Active);
    assert_eq!(r.to_vec().unwrap(), PAYLOAD);
}

#[test]
fn borrow_shared_gives_shared_n_plus_1() {
    let fx = setup(Start::Shared2);
    let r = fx.owner.borrow().unwrap();
    assert_eq!(fx.owner.state().unwrap(), OwnerState::Shared(n(3)));
    assert_eq!(r.sum().unwrap(), 6);
    for existing in &fx.reads {
        assert_eq!(existing.status(), LeaseState::Active);
    }
}

#[test]
fn borrow_exclusive_is_conflict() {
    let fx = setup(Start::Exclusive);
    assert_eq!(
        fx.owner.borrow().unwrap_err(),
        OwnershipError::BorrowConflict(ConflictKind::ReadWhileWriting)
    );
    assert_unchanged(fx, Start::Exclusive);
}

#[test]
fn borrow_moved_is_moved_value() {
    let fx = setup(Start::Moved);
    assert_eq!(fx.owner.borrow().unwrap_err(), OwnershipError::MovedValue);
    assert_unchanged(fx, Start::Moved);
}

// ---- borrowMut row ----

#[test]
fn borrow_mut_available_gives_exclusive() {
    let fx = setup(Start::Available);
    let w = fx.owner.borrow_mut().unwrap();
    assert_eq!(fx.owner.state().unwrap(), OwnerState::Exclusive);
    assert_eq!(w.to_vec().unwrap(), PAYLOAD);
}

#[test]
fn borrow_mut_shared_is_conflict() {
    let fx = setup(Start::Shared2);
    assert_eq!(
        fx.owner.borrow_mut().unwrap_err(),
        OwnershipError::BorrowConflict(ConflictKind::WriteWhileReading)
    );
    assert_unchanged(fx, Start::Shared2);
}

#[test]
fn borrow_mut_exclusive_is_conflict() {
    let fx = setup(Start::Exclusive);
    assert_eq!(
        fx.owner.borrow_mut().unwrap_err(),
        OwnershipError::BorrowConflict(ConflictKind::WriteWhileWriting)
    );
    assert_unchanged(fx, Start::Exclusive);
}

#[test]
fn borrow_mut_moved_is_moved_value() {
    let fx = setup(Start::Moved);
    assert_eq!(
        fx.owner.borrow_mut().unwrap_err(),
        OwnershipError::MovedValue
    );
    assert_unchanged(fx, Start::Moved);
}

// ---- move row ----

#[test]
fn move_available_gives_new_owner_and_old_moved() {
    let fx = setup(Start::Available);
    let new_owner = fx.owner.move_out().unwrap();
    assert_eq!(fx.owner.state().unwrap(), OwnerState::Moved);
    assert_eq!(new_owner.state().unwrap(), OwnerState::Available);
    assert_eq!(new_owner.borrow().unwrap().to_vec().unwrap(), PAYLOAD);
}

#[test]
fn move_shared_is_conflict() {
    let fx = setup(Start::Shared2);
    assert_eq!(
        fx.owner.move_out().unwrap_err(),
        OwnershipError::BorrowConflict(ConflictKind::MoveWhileBorrowed)
    );
    assert_unchanged(fx, Start::Shared2);
}

#[test]
fn move_exclusive_is_conflict() {
    let fx = setup(Start::Exclusive);
    assert_eq!(
        fx.owner.move_out().unwrap_err(),
        OwnershipError::BorrowConflict(ConflictKind::MoveWhileBorrowed)
    );
    assert_unchanged(fx, Start::Exclusive);
}

#[test]
fn move_moved_is_moved_value() {
    let fx = setup(Start::Moved);
    assert_eq!(fx.owner.move_out().unwrap_err(), OwnershipError::MovedValue);
    assert_unchanged(fx, Start::Moved);
}

// ---- owner destruction row ----

/// Payload that counts its own drops, to observe when the payload is freed.
/// Deliberately not `Clone`: the core cannot deep-copy it.
struct Probe(Rc<Cell<usize>>);

impl Drop for Probe {
    fn drop(&mut self) {
        self.0.set(self.0.get() + 1);
    }
}

#[test]
fn owner_destruction_available_frees_payload() {
    let drops = Rc::new(Cell::new(0));
    let owner = Owner::new(Probe(drops.clone()));
    drop(owner);
    assert_eq!(drops.get(), 1);
}

#[test]
fn owner_destruction_shared_frees_payload_and_drops_leases() {
    let drops = Rc::new(Cell::new(0));
    let owner = Owner::new(Probe(drops.clone()));
    let r1 = owner.borrow().unwrap();
    let r2 = owner.borrow().unwrap();
    drop(owner);
    assert_eq!(
        drops.get(),
        1,
        "weak leases must not keep the payload alive"
    );
    assert_eq!(r1.status(), LeaseState::OwnerDropped);
    assert_eq!(r2.status(), LeaseState::OwnerDropped);
}

#[test]
fn owner_destruction_exclusive_frees_payload_and_drops_lease() {
    let drops = Rc::new(Cell::new(0));
    let owner = Owner::new(Probe(drops.clone()));
    let w = owner.borrow_mut().unwrap();
    drop(owner);
    assert_eq!(drops.get(), 1);
    assert_eq!(w.status(), LeaseState::OwnerDropped);
}

#[test]
fn owner_destruction_shared_vec_leases_report_owner_dropped() {
    let fx = setup(Start::Shared2);
    let Fixture { owner, reads, .. } = fx;
    drop(owner);
    for r in &reads {
        assert_eq!(r.get(0).unwrap_err(), OwnershipError::OwnerDropped);
        assert_eq!(r.sum().unwrap_err(), OwnershipError::OwnerDropped);
    }
}

#[test]
fn owner_destruction_exclusive_vec_lease_reports_owner_dropped() {
    let fx = setup(Start::Exclusive);
    let Fixture { owner, write, .. } = fx;
    drop(owner);
    let w = write.unwrap();
    assert_eq!(w.push(9).unwrap_err(), OwnershipError::OwnerDropped);
    assert_eq!(w.count().unwrap_err(), OwnershipError::OwnerDropped);
}

#[test]
fn owner_destruction_moved_is_noop() {
    let drops = Rc::new(Cell::new(0));
    let old = Owner::new(Probe(drops.clone()));
    let new_owner = old.move_out().unwrap();
    assert_eq!(drops.get(), 0, "move must not drop or copy the payload");
    drop(old);
    assert_eq!(drops.get(), 0, "dropping a moved-from owner is a no-op");
    assert_eq!(new_owner.state().unwrap(), OwnerState::Available);
    let _w = new_owner.borrow_mut().unwrap();
    drop(new_owner);
    assert_eq!(drops.get(), 1);
}

// ---- isMoved row ----

#[test]
fn is_moved_row() {
    for start in ALL {
        let fx = setup(start);
        assert_eq!(
            fx.owner.is_moved().unwrap(),
            start == Start::Moved,
            "{start:?}"
        );
        assert_unchanged(fx, start);
    }
}
