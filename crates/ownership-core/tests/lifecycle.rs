//! Lease and owner lifecycle scenarios (design §5, §6.1, §6.3, §9.1).

use std::num::NonZeroUsize;
use std::rc::Rc;

use ownership_core::{
    ConflictKind, LeaseState, OutOfBoundsKind, OwnedVec, OwnerState, OwnershipError,
};

fn n(v: usize) -> NonZeroUsize {
    NonZeroUsize::new(v).unwrap()
}

#[test]
fn design_4_2_happy_path() {
    let owner = OwnedVec::from_slice(&[1, 2, 3]).unwrap();
    let r1 = owner.borrow().unwrap();
    let r2 = owner.borrow().unwrap();
    assert_eq!(r1.sum().unwrap(), 6);
    assert_eq!(r2.get(0).unwrap(), 1);
    r1.release().unwrap();
    r2.release().unwrap();

    let w = owner.borrow_mut().unwrap();
    w.push(4).unwrap();
    assert_eq!(w.sum().unwrap(), 10);
    w.release().unwrap();

    let next = owner.move_out().unwrap();
    assert!(owner.is_moved().unwrap());
    assert_eq!(next.borrow().unwrap().to_vec().unwrap(), vec![1, 2, 3, 4]);
}

#[test]
fn multiple_shared_leases_read_independently() {
    let owner = OwnedVec::from_slice(&[5, 6]).unwrap();
    let leases: Vec<_> = (0..100).map(|_| owner.borrow().unwrap()).collect();
    assert_eq!(owner.state().unwrap(), OwnerState::Shared(n(100)));
    for (i, l) in leases.iter().enumerate() {
        assert_eq!(l.get((i % 2) as i64).unwrap(), 5 + (i % 2) as i64);
        assert_eq!(l.count().unwrap(), 2);
    }
}

#[test]
fn only_last_release_re_enables_writer() {
    let owner = OwnedVec::from_slice(&[1]).unwrap();
    let r1 = owner.borrow().unwrap();
    let r2 = owner.borrow().unwrap();
    let r3 = owner.borrow().unwrap();

    r1.release().unwrap();
    assert_eq!(owner.state().unwrap(), OwnerState::Shared(n(2)));
    assert!(owner.borrow_mut().is_err());
    r2.release().unwrap();
    assert_eq!(owner.state().unwrap(), OwnerState::Shared(n(1)));
    assert!(owner.borrow_mut().is_err());
    assert!(owner.move_out().is_err());
    r3.release().unwrap();
    assert_eq!(owner.state().unwrap(), OwnerState::Available);

    let w = owner.borrow_mut().unwrap();
    w.set(0, 42).unwrap();
    w.release().unwrap();
    assert_eq!(owner.borrow().unwrap().get(0).unwrap(), 42);
}

#[test]
fn writer_release_re_enables_readers_writers_and_move() {
    let owner = OwnedVec::from_slice(&[1]).unwrap();
    let w = owner.borrow_mut().unwrap();
    w.release().unwrap();
    assert_eq!(owner.state().unwrap(), OwnerState::Available);
    drop(owner.borrow().unwrap());
    drop(owner.borrow_mut().unwrap());
    assert!(owner.move_out().is_ok());
}

#[test]
fn double_release_is_noop_and_does_not_corrupt_counter() {
    let owner = OwnedVec::from_slice(&[1]).unwrap();
    let r1 = owner.borrow().unwrap();
    let r2 = owner.borrow().unwrap();
    r1.release().unwrap();
    r1.release().unwrap();
    r1.release().unwrap();
    // A buggy double release would have returned r2's borrow too.
    assert_eq!(owner.state().unwrap(), OwnerState::Shared(n(1)));
    assert_eq!(r2.get(0).unwrap(), 1);
    drop(r1); // Drop after explicit release: also a no-op.
    assert_eq!(owner.state().unwrap(), OwnerState::Shared(n(1)));

    let w = {
        r2.release().unwrap();
        owner.borrow_mut().unwrap()
    };
    w.release().unwrap();
    w.release().unwrap();
    assert_eq!(owner.state().unwrap(), OwnerState::Available);
    let _other_writer = owner.borrow_mut().unwrap();
    w.release().unwrap(); // must not release `_other_writer`'s borrow
    assert_eq!(owner.state().unwrap(), OwnerState::Exclusive);
}

#[test]
fn released_lease_rejects_every_operation() {
    let owner = OwnedVec::from_slice(&[1, 2]).unwrap();
    let r = owner.borrow().unwrap();
    r.release().unwrap();
    assert_eq!(r.status(), LeaseState::Released);
    assert_eq!(r.count().unwrap_err(), OwnershipError::ReleasedLease);
    assert_eq!(r.get(0).unwrap_err(), OwnershipError::ReleasedLease);
    assert_eq!(r.sum().unwrap_err(), OwnershipError::ReleasedLease);
    assert_eq!(r.to_vec().unwrap_err(), OwnershipError::ReleasedLease);

    let w = owner.borrow_mut().unwrap();
    w.release().unwrap();
    assert_eq!(w.set(0, 9).unwrap_err(), OwnershipError::ReleasedLease);
    assert_eq!(w.push(9).unwrap_err(), OwnershipError::ReleasedLease);
    assert_eq!(w.append(&[9]).unwrap_err(), OwnershipError::ReleasedLease);
    assert_eq!(w.pop().unwrap_err(), OwnershipError::ReleasedLease);
    assert_eq!(w.count().unwrap_err(), OwnershipError::ReleasedLease);
    assert_eq!(owner.borrow().unwrap().to_vec().unwrap(), vec![1, 2]);
}

#[test]
fn lease_drop_auto_releases() {
    let owner = OwnedVec::from_slice(&[1]).unwrap();
    {
        let _r1 = owner.borrow().unwrap();
        let _r2 = owner.borrow().unwrap();
        assert_eq!(owner.state().unwrap(), OwnerState::Shared(n(2)));
    }
    assert_eq!(owner.state().unwrap(), OwnerState::Available);
    {
        let _w = owner.borrow_mut().unwrap();
        assert_eq!(owner.state().unwrap(), OwnerState::Exclusive);
    }
    assert_eq!(owner.state().unwrap(), OwnerState::Available);
    let w = owner.borrow_mut().unwrap();
    w.push(2).unwrap();
}

#[test]
fn lease_drop_after_owner_drop_is_harmless() {
    let owner = OwnedVec::from_slice(&[1]).unwrap();
    let r = owner.borrow().unwrap();
    let w_owner = OwnedVec::from_slice(&[2]).unwrap();
    let w = w_owner.borrow_mut().unwrap();
    drop(owner);
    drop(w_owner);
    drop(r);
    drop(w);
}

#[test]
fn owner_drop_invalidates_live_leases_then_release_is_noop() {
    let owner = OwnedVec::from_slice(&[1, 2, 3]).unwrap();
    let r = owner.borrow().unwrap();
    drop(owner);
    assert_eq!(r.status(), LeaseState::OwnerDropped);
    assert_eq!(r.to_vec().unwrap_err(), OwnershipError::OwnerDropped);
    assert_eq!(r.release(), Ok(()));
    assert_eq!(r.status(), LeaseState::Released);
    assert_eq!(r.release(), Ok(()));

    let owner = OwnedVec::from_slice(&[1]).unwrap();
    let w = owner.borrow_mut().unwrap();
    drop(owner);
    assert_eq!(w.status(), LeaseState::OwnerDropped);
    assert_eq!(w.pop().unwrap_err(), OwnershipError::OwnerDropped);
    assert_eq!(w.append(&[1]).unwrap_err(), OwnershipError::OwnerDropped);
    assert_eq!(w.release(), Ok(()));
}

/// Design §4.3: PHP aliases share one owner object, modelled here with `Rc`.
#[test]
fn move_invalidates_old_owner_through_every_alias() {
    let a = Rc::new(OwnedVec::from_slice(&[1, 2, 3]).unwrap());
    let alias = Rc::clone(&a);
    let b = a.move_out().unwrap();
    for o in [&a, &alias] {
        assert!(o.is_moved().unwrap());
        assert_eq!(o.borrow().unwrap_err(), OwnershipError::MovedValue);
        assert_eq!(o.borrow_mut().unwrap_err(), OwnershipError::MovedValue);
        assert_eq!(o.move_out().unwrap_err(), OwnershipError::MovedValue);
    }
    assert_eq!(b.borrow().unwrap().sum().unwrap(), 6);
    // Unsetting one alias of the new owner's wrapper is not modelled. The old
    // owner can never come back (I5).
    drop(alias);
    assert!(a.is_moved().unwrap());
}

#[test]
fn move_chain_only_last_owner_is_live() {
    let a = OwnedVec::from_slice(&[7]).unwrap();
    let b = a.move_out().unwrap();
    let c = b.move_out().unwrap();
    assert!(a.is_moved().unwrap());
    assert!(b.is_moved().unwrap());
    assert!(!c.is_moved().unwrap());
    drop(a);
    drop(b);
    assert_eq!(c.borrow().unwrap().get(0).unwrap(), 7);
}

#[test]
fn leases_from_new_owner_are_independent_of_old() {
    let a = OwnedVec::from_slice(&[1]).unwrap();
    // Leases taken and released before the move stay released afterwards.
    let before = a.borrow().unwrap();
    before.release().unwrap();
    let b = a.move_out().unwrap();
    assert_eq!(before.get(0).unwrap_err(), OwnershipError::ReleasedLease);
    let w = b.borrow_mut().unwrap();
    w.push(2).unwrap();
    assert_eq!(
        b.borrow().unwrap_err(),
        OwnershipError::BorrowConflict(ConflictKind::ReadWhileWriting)
    );
}

// ---- error precedence (design §6.3) ----

#[test]
fn precedence_released_before_owner_dropped() {
    let owner = OwnedVec::from_slice(&[1]).unwrap();
    let r = owner.borrow().unwrap();
    r.release().unwrap();
    drop(owner);
    assert_eq!(r.status(), LeaseState::Released);
    assert_eq!(r.get(0).unwrap_err(), OwnershipError::ReleasedLease);
}

#[test]
fn precedence_owner_dropped_before_validation() {
    let owner = OwnedVec::from_slice(&[]).unwrap();
    let w = owner.borrow_mut().unwrap();
    drop(owner);
    assert_eq!(w.get(99).unwrap_err(), OwnershipError::OwnerDropped);
    assert_eq!(w.pop().unwrap_err(), OwnershipError::OwnerDropped);
}

#[test]
fn precedence_released_before_validation() {
    let owner = OwnedVec::from_slice(&[]).unwrap();
    let w = owner.borrow_mut().unwrap();
    w.release().unwrap();
    assert_eq!(w.get(-1).unwrap_err(), OwnershipError::ReleasedLease);
    assert_eq!(w.pop().unwrap_err(), OwnershipError::ReleasedLease);
}

#[test]
fn precedence_validation_last_for_live_lease() {
    let owner = OwnedVec::from_slice(&[]).unwrap();
    let w = owner.borrow_mut().unwrap();
    assert_eq!(
        w.pop().unwrap_err(),
        OwnershipError::OutOfBounds(OutOfBoundsKind::EmptyPop)
    );
}

// ---- move rollback for the FFI layer ----

#[test]
fn move_with_success_commits() {
    let a = OwnedVec::from_slice(&[1, 2]).unwrap();
    let b = a
        .move_with(|new_owner| {
            assert!(a.is_moved().unwrap(), "old owner is Moved during wrap");
            Ok::<_, (OwnedVec, ())>(new_owner)
        })
        .unwrap()
        .unwrap();
    assert!(a.is_moved().unwrap());
    assert_eq!(b.borrow().unwrap().to_vec().unwrap(), vec![1, 2]);
}

#[test]
fn move_with_wrap_failure_restores_old_owner() {
    let a = OwnedVec::from_slice(&[1, 2]).unwrap();
    let out = a
        .move_with(|new_owner| Err::<OwnedVec, _>((new_owner, "allocation failed")))
        .unwrap();
    assert_eq!(out.unwrap_err(), "allocation failed");
    assert_eq!(a.state().unwrap(), OwnerState::Available);
    let w = a.borrow_mut().unwrap();
    w.push(3).unwrap();
    assert_eq!(w.to_vec().unwrap(), vec![1, 2, 3]);
}

#[test]
fn move_with_rollback_rejects_foreign_owner() {
    let a = OwnedVec::from_slice(&[1]).unwrap();
    let mut kept = None;
    let err = a
        .move_with(|new_owner| {
            kept = Some(new_owner);
            Err::<(), _>((OwnedVec::from_slice(&[666]).unwrap(), ()))
        })
        .unwrap_err();
    assert!(matches!(err, OwnershipError::InternalState(_)));
    assert!(a.is_moved().unwrap(), "fail-closed: old owner stays Moved");
    assert_eq!(kept.unwrap().borrow().unwrap().get(0).unwrap(), 1);
}

#[test]
fn move_with_rollback_rejects_moved_from_husk() {
    let a = OwnedVec::from_slice(&[1]).unwrap();
    let mut escaped = None;
    let err = a
        .move_with(|new_owner| {
            escaped = Some(new_owner.move_out().unwrap());
            Err::<(), _>((new_owner, ()))
        })
        .unwrap_err();
    assert!(matches!(err, OwnershipError::InternalState(_)));
    assert!(a.is_moved().unwrap());
    assert_eq!(escaped.unwrap().borrow().unwrap().get(0).unwrap(), 1);
}

#[test]
fn move_with_on_borrowed_or_moved_owner_fails_without_calling_wrap() {
    let a = OwnedVec::from_slice(&[1]).unwrap();
    let r = a.borrow().unwrap();
    let res = a.move_with(|_o| -> Result<(), (OwnedVec, ())> { panic!("must not run") });
    assert_eq!(
        res.unwrap_err(),
        OwnershipError::BorrowConflict(ConflictKind::MoveWhileBorrowed)
    );
    drop(r);
    let _b = a.move_out().unwrap();
    let res = a.move_with(|_o| -> Result<(), (OwnedVec, ())> { panic!("must not run") });
    assert_eq!(res.unwrap_err(), OwnershipError::MovedValue);
}

#[test]
fn debug_output_does_not_expose_payload() {
    let owner = OwnedVec::from_slice(&[123_456_789]).unwrap();
    let r = owner.borrow().unwrap();
    let s = format!("{owner:?} {r:?}");
    assert!(!s.contains("123456789"), "{s}");
    assert!(s.contains("Shared"), "{s}");
}

// ---- move_with rollback must only accept an untouched staged owner ----
// (Codex review P0/P1, blocker: invariant I5 and "restored as Available")

#[test]
fn move_with_rollback_happy_path_restores_available_payload() {
    let a = OwnedVec::from_slice(&[7, 8]).unwrap();
    let out = a
        .move_with(|new_owner| {
            assert!(a.is_moved().unwrap());
            // Observing the state is not a capability; it does not count as a touch.
            assert_eq!(new_owner.state().unwrap(), OwnerState::Available);
            Err::<(), _>((new_owner, "wrap failed"))
        })
        .unwrap();
    assert_eq!(out.unwrap_err(), "wrap failed");
    assert_eq!(a.state().unwrap(), OwnerState::Available);
    assert_eq!(a.borrow().unwrap().to_vec().unwrap(), vec![7, 8]);
    // A second move after a rollback works normally.
    let b = a.move_out().unwrap();
    assert!(a.is_moved().unwrap());
    assert_eq!(b.borrow().unwrap().to_vec().unwrap(), vec![7, 8]);
}

#[test]
fn move_with_rollback_rejects_owner_from_move_out_inside_wrap() {
    let a = OwnedVec::from_slice(&[1, 2]).unwrap();
    let err = a
        .move_with(|staged| {
            // A second, successful move. Its result is the same allocation,
            // so the identity check alone would accept it.
            let moved_again = staged.move_out().unwrap();
            assert!(staged.is_moved().unwrap());
            Err::<(), _>((moved_again, ()))
        })
        .unwrap_err();
    assert!(matches!(err, OwnershipError::InternalState(_)), "{err:?}");
    assert!(a.is_moved().unwrap(), "fail-closed: no resurrection after a second move");
    assert_eq!(a.borrow().unwrap_err(), OwnershipError::MovedValue);
    assert_eq!(a.move_out().unwrap_err(), OwnershipError::MovedValue);
}

#[test]
fn move_with_rollback_rejects_owner_with_retained_read_lease() {
    let a = OwnedVec::from_slice(&[1, 2]).unwrap();
    let mut kept = None;
    let err = a
        .move_with(|staged| {
            kept = Some(staged.borrow().unwrap());
            Err::<(), _>((staged, ()))
        })
        .unwrap_err();
    assert!(matches!(err, OwnershipError::InternalState(_)), "{err:?}");
    assert!(a.is_moved().unwrap(), "not restored in Shared");
    // The handed-back owner was dropped, so the retained lease is dead.
    let r = kept.unwrap();
    assert_eq!(r.status(), LeaseState::OwnerDropped);
    assert_eq!(r.sum().unwrap_err(), OwnershipError::OwnerDropped);
}

#[test]
fn move_with_rollback_rejects_owner_with_retained_write_lease() {
    let a = OwnedVec::from_slice(&[1]).unwrap();
    let mut kept = None;
    let err = a
        .move_with(|staged| {
            kept = Some(staged.borrow_mut().unwrap());
            Err::<(), _>((staged, ()))
        })
        .unwrap_err();
    assert!(matches!(err, OwnershipError::InternalState(_)), "{err:?}");
    assert!(a.is_moved().unwrap(), "not restored in Exclusive");
    let w = kept.unwrap();
    assert_eq!(w.push(2).unwrap_err(), OwnershipError::OwnerDropped);
}

#[test]
fn move_with_rollback_rejects_owner_borrowed_then_released_inside_wrap() {
    // Available again, but a capability was handed out (and could have
    // mutated the payload), so the owner is not provably untouched.
    let a = OwnedVec::from_slice(&[1]).unwrap();
    let err = a
        .move_with(|staged| {
            let w = staged.borrow_mut().unwrap();
            w.push(99).unwrap();
            w.release().unwrap();
            assert_eq!(staged.state().unwrap(), OwnerState::Available);
            Err::<(), _>((staged, ()))
        })
        .unwrap_err();
    assert!(matches!(err, OwnershipError::InternalState(_)), "{err:?}");
    assert!(a.is_moved().unwrap());
}

#[test]
fn move_with_rollback_rejects_wrong_owner_even_if_untouched() {
    let a = OwnedVec::from_slice(&[1]).unwrap();
    let other = OwnedVec::from_slice(&[2]).unwrap();
    let mut kept = None;
    let err = a
        .move_with(|staged| {
            kept = Some(staged);
            Err::<(), _>((other, ()))
        })
        .unwrap_err();
    assert!(matches!(err, OwnershipError::InternalState(_)), "{err:?}");
    assert!(a.is_moved().unwrap());
    // The staged owner the closure kept is still the live, sole owner.
    assert_eq!(kept.unwrap().borrow().unwrap().to_vec().unwrap(), vec![1]);
}
