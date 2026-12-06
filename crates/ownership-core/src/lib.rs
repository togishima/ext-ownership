//! Pure Rust ownership core for the PHP Ownership Extension (design §6.1).
//!
//! No PHP/Zend dependency. The FFI layer (P2) wraps [`OwnedVec`],
//! [`VecReadLease`] and [`VecWriteLease`] in PHP objects and maps
//! [`OwnershipError`] to PHP exceptions.
//!
//! Single-threaded by construction: `Owner` and the leases are `!Send` and
//! `!Sync` because they hold `Rc`/`Weak`.
//!
//! ```
//! use ownership_core::OwnedVec;
//! let owner = OwnedVec::from_slice(&[1, 2, 3])?;
//! let r = owner.borrow()?;
//! assert_eq!(r.sum()?, 6);
//! r.release()?;
//! let next = owner.move_out()?;
//! assert!(owner.is_moved()?);
//! # let _ = next;
//! # Ok::<(), ownership_core::OwnershipError>(())
//! ```
//!
//! Compile-time guarantees (each block must fail to compile):
//!
//! Owners cannot be cloned:
//! ```compile_fail
//! let o = ownership_core::OwnedVec::from_slice(&[1]).unwrap();
//! let _c = o.clone();
//! ```
//! Read leases cannot be cloned:
//! ```compile_fail
//! let o = ownership_core::OwnedVec::from_slice(&[1]).unwrap();
//! let r = o.borrow().unwrap();
//! let _c = r.clone();
//! ```
//! Write leases cannot be cloned:
//! ```compile_fail
//! let o = ownership_core::OwnedVec::from_slice(&[1]).unwrap();
//! let w = o.borrow_mut().unwrap();
//! let _c = w.clone();
//! ```
//! A read lease has no mutating operations:
//! ```compile_fail
//! let o = ownership_core::OwnedVec::from_slice(&[1]).unwrap();
//! let r = o.borrow().unwrap();
//! r.push(2);
//! ```
//! Owners are not `Send`:
//! ```compile_fail
//! fn send<T: Send>(_: T) {}
//! send(ownership_core::OwnedVec::from_slice(&[1]).unwrap());
//! ```

#![forbid(unsafe_code)]

mod error;
mod lease;
mod owner;
mod state;
mod vec;

pub use error::{
    CapacityError, ConflictKind, OutOfBoundsKind, OverflowKind, OwnershipError, Result,
};
pub use lease::{ReadLease, WriteLease};
pub use owner::Owner;
pub use state::{LeaseKind, LeaseState, OwnerState};
pub use vec::{MAX_ELEMENTS, OwnedVec, VecPayload, VecReadLease, VecWriteLease};

#[cfg(test)]
mod tests {
    //! Unit tests that need crate internals. Behavioural tests are in `tests/`.

    use super::*;
    use crate::state::BorrowState;
    use std::num::NonZeroUsize;

    #[test]
    fn shared_counter_overflow_is_rejected_without_state_change() {
        let owner = OwnedVec::from_slice(&[1, 2]).unwrap();
        owner.force_borrow_state(BorrowState::Shared(NonZeroUsize::MAX));
        assert_eq!(
            owner.borrow().unwrap_err(),
            OwnershipError::Overflow(OverflowKind::BorrowCounter)
        );
        assert_eq!(
            owner.state().unwrap(),
            OwnerState::Shared(NonZeroUsize::MAX)
        );
        owner.force_borrow_state(BorrowState::Available);
        assert_eq!(owner.borrow().unwrap().to_vec().unwrap(), vec![1, 2]);
    }

    #[test]
    fn inconsistent_accounting_is_internal_state_and_fails_closed() {
        let owner = OwnedVec::from_slice(&[1]).unwrap();
        let r = owner.borrow().unwrap();
        // Corrupt: a read lease is active but the owner claims Exclusive.
        owner.force_borrow_state(BorrowState::Exclusive);
        assert!(matches!(r.get(0), Err(OwnershipError::InternalState(_))));
        // Release reports the inconsistency, marks the lease released and
        // does not touch the counter.
        assert!(matches!(r.release(), Err(OwnershipError::InternalState(_))));
        assert_eq!(r.status(), LeaseState::Released);
        assert_eq!(owner.state().unwrap(), OwnerState::Exclusive);
        // Precedence: a released lease reports ReleasedLease before InternalState.
        assert_eq!(r.get(0).unwrap_err(), OwnershipError::ReleasedLease);
        // A second release is a no-op.
        assert_eq!(r.release(), Ok(()));
    }

    #[test]
    fn push_growth_is_amortized_and_capped_at_limit() {
        let mut p = VecPayload::from_vec(Vec::new()).unwrap();
        let mut reallocs = 0;
        let mut last_cap = p.capacity();
        for i in 0..10_000 {
            p.push(i).unwrap();
            if p.capacity() != last_cap {
                reallocs += 1;
                last_cap = p.capacity();
            }
        }
        assert!(
            reallocs <= 20,
            "expected geometric growth, got {reallocs} reallocations"
        );

        let mut near = VecPayload::from_vec(vec![0; MAX_ELEMENTS - 1]).unwrap();
        near.push(1).unwrap();
        assert_eq!(near.len(), MAX_ELEMENTS);
        assert!(near.capacity() <= MAX_ELEMENTS);
    }

    #[test]
    fn growth_never_exceeds_limit_capacity() {
        let mut p = VecPayload::from_slice(&vec![0; 600_000]).unwrap();
        p.push(1).unwrap();
        assert!(p.capacity() <= MAX_ELEMENTS, "capacity {}", p.capacity());
    }

    #[test]
    fn from_vec_trims_capacity_above_limit() {
        let mut v = Vec::with_capacity(MAX_ELEMENTS + 10);
        v.push(1);
        let p = VecPayload::from_vec(v).unwrap();
        assert!(p.capacity() <= MAX_ELEMENTS);
    }
}
