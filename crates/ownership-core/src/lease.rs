//! Lease capabilities (design §5, §6.1).

use std::cell::Cell;
use std::fmt;
use std::num::NonZeroUsize;
use std::rc::{Rc, Weak};

use crate::error::{OwnershipError, Result};
use crate::state::{BorrowState, LeaseKind, LeaseState, State};

/// Shared implementation of read and write leases.
///
/// Holds only a `Weak` to the owner's state, so a lease never keeps the
/// payload alive. `released` makes release exactly-once for the borrow
/// accounting, whether it comes from [`release`](Self::release) or `Drop`.
struct LeaseCore<T> {
    state: Weak<State<T>>,
    kind: LeaseKind,
    released: Cell<bool>,
}

impl<T> LeaseCore<T> {
    fn new(state: Weak<State<T>>, kind: LeaseKind) -> Self {
        Self {
            state,
            kind,
            released: Cell::new(false),
        }
    }

    fn status(&self) -> LeaseState {
        if self.released.get() {
            LeaseState::Released
        } else if self.state.strong_count() == 0 {
            LeaseState::OwnerDropped
        } else {
            LeaseState::Active
        }
    }

    /// Error precedence (design §6.3): released, then owner dropped, then
    /// internal state. Returns a temporary strong reference that lives only
    /// for the current native operation.
    fn live(&self) -> Result<Rc<State<T>>> {
        if self.released.get() {
            return Err(OwnershipError::ReleasedLease);
        }
        let rc = self.state.upgrade().ok_or(OwnershipError::OwnerDropped)?;
        let consistent = matches!(
            (self.kind, rc.borrow.get()),
            (LeaseKind::Read, BorrowState::Shared(_)) | (LeaseKind::Write, BorrowState::Exclusive)
        );
        if !consistent {
            return Err(OwnershipError::InternalState(
                "active lease does not match the owner's borrow state",
            ));
        }
        Ok(rc)
    }

    fn read<R>(&self, f: impl FnOnce(&T) -> Result<R>) -> Result<R> {
        let rc = self.live()?;
        let payload = rc
            .payload
            .try_borrow()
            .map_err(|_| OwnershipError::InternalState("payload is busy"))?;
        f(&payload)
    }

    fn write<R>(&self, f: impl FnOnce(&mut T) -> Result<R>) -> Result<R> {
        debug_assert_eq!(self.kind, LeaseKind::Write);
        let rc = self.live()?;
        let mut payload = rc
            .payload
            .try_borrow_mut()
            .map_err(|_| OwnershipError::InternalState("payload is busy"))?;
        f(&mut payload)
    }

    /// Idempotent. Gives the borrow back exactly once. If the owner is gone
    /// this only marks the lease released.
    ///
    /// The lease is marked released *before* the counter is touched, so no
    /// path can return the same borrow twice. The only error is
    /// `InternalState`, for accounting that contradicts this lease. The lease
    /// still ends up released in that case, and the counter is left as found.
    fn release(&self) -> Result<()> {
        if self.released.replace(true) {
            return Ok(());
        }
        let Some(rc) = self.state.upgrade() else {
            return Ok(());
        };
        let next = match (self.kind, rc.borrow.get()) {
            (LeaseKind::Read, BorrowState::Shared(n)) => match NonZeroUsize::new(n.get() - 1) {
                Some(m) => BorrowState::Shared(m),
                None => BorrowState::Available,
            },
            (LeaseKind::Write, BorrowState::Exclusive) => BorrowState::Available,
            _ => {
                return Err(OwnershipError::InternalState(
                    "release does not match the owner's borrow state",
                ));
            }
        };
        rc.borrow.set(next);
        Ok(())
    }
}

impl<T> Drop for LeaseCore<T> {
    /// Auto-release through the same path as an explicit release. It never
    /// panics or calls out. The only possible error is the unreachable
    /// `InternalState` above, and Drop has no one to report it to.
    fn drop(&mut self) {
        let _ = self.release();
    }
}

macro_rules! lease_type {
    ($(#[$doc:meta])* $name:ident, $kind:expr) => {
        $(#[$doc])*
        pub struct $name<T>(LeaseCore<T>);

        impl<T> $name<T> {
            pub(crate) fn new(state: Weak<State<T>>) -> Self {
                Self(LeaseCore::new(state, $kind))
            }

            /// `Active`, `Released` or `OwnerDropped`. `Released` wins if both apply.
            pub fn status(&self) -> LeaseState {
                self.0.status()
            }

            /// Idempotent explicit release. Dropping the lease does the same.
            pub fn release(&self) -> Result<()> {
                self.0.release()
            }

            pub(crate) fn with_payload<R>(&self, f: impl FnOnce(&T) -> Result<R>) -> Result<R> {
                self.0.read(f)
            }
        }

        impl<T> fmt::Debug for $name<T> {
            /// Shows the lease state only, never the payload.
            fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
                f.debug_struct(stringify!($name))
                    .field("status", &self.status())
                    .finish()
            }
        }
    };
}

lease_type!(
    /// Shared (read-only) lease from [`crate::Owner::borrow`]. No `Clone`.
    ReadLease,
    LeaseKind::Read
);

lease_type!(
    /// Exclusive (read-write) lease from [`crate::Owner::borrow_mut`]. No `Clone`.
    WriteLease,
    LeaseKind::Write
);

impl<T> WriteLease<T> {
    pub(crate) fn with_payload_mut<R>(&self, f: impl FnOnce(&mut T) -> Result<R>) -> Result<R> {
        self.0.write(f)
    }
}
