//! Owner capability (design §5, §6.1).

use std::cell::RefCell;
use std::fmt;
use std::num::NonZeroUsize;
use std::rc::{Rc, Weak};

use crate::error::{ConflictKind, OverflowKind, OwnershipError, Result};
use crate::lease::{ReadLease, WriteLease};
use crate::state::{BorrowState, OwnerState, State};

/// The unique owner of a payload.
///
/// The owner is the only holder of a strong `Rc` to the state, and leases
/// hold `Weak` only. `slot == None` means the owner was moved from. Dropping
/// an owner frees the payload (if it still holds it), and every outstanding
/// lease then reports [`OwnershipError::OwnerDropped`].
///
/// `Owner` intentionally does not implement `Clone`. In PHP, aliases of one
/// owner are aliases of a single Zend object wrapping one `Owner`.
pub struct Owner<T> {
    slot: RefCell<Option<Rc<State<T>>>>,
}

impl<T> Owner<T> {
    /// Creates an `Available` owner. Validation of `payload` is the caller's
    /// job (see [`crate::VecPayload`] for the capacity-checked payload).
    pub fn new(payload: T) -> Self {
        Self {
            slot: RefCell::new(Some(Rc::new(State::new(payload)))),
        }
    }

    /// Runs `f` with the live state, or fails with `InternalState` / `MovedValue`.
    fn with_live<R>(&self, f: impl FnOnce(&Rc<State<T>>) -> Result<R>) -> Result<R> {
        let slot = self
            .slot
            .try_borrow()
            .map_err(|_| OwnershipError::InternalState("owner slot is busy"))?;
        match slot.as_ref() {
            None => Err(OwnershipError::MovedValue),
            Some(rc) => f(rc),
        }
    }

    /// Current state (design §5 table columns).
    pub fn state(&self) -> Result<OwnerState> {
        match self.with_live(|rc| Ok(OwnerState::from(rc.borrow.get()))) {
            Err(OwnershipError::MovedValue) => Ok(OwnerState::Moved),
            other => other,
        }
    }

    /// `isMoved()`: true exactly in the `Moved` state.
    pub fn is_moved(&self) -> Result<bool> {
        Ok(self.state()? == OwnerState::Moved)
    }

    /// `borrow()`: Available → Shared(1), Shared(n) → Shared(n+1).
    pub fn borrow(&self) -> Result<ReadLease<T>> {
        self.with_live(|rc| {
            let next = match rc.borrow.get() {
                BorrowState::Available => BorrowState::Shared(NonZeroUsize::MIN),
                BorrowState::Shared(n) => BorrowState::Shared(
                    n.checked_add(1)
                        .ok_or(OwnershipError::Overflow(OverflowKind::BorrowCounter))?,
                ),
                BorrowState::Exclusive => {
                    return Err(OwnershipError::BorrowConflict(
                        ConflictKind::ReadWhileWriting,
                    ));
                }
            };
            // The lease is built before the commit so nothing can fail
            // between the state change and handing out the lease.
            let lease = ReadLease::new(Rc::downgrade(rc));
            rc.borrow.set(next);
            rc.bump_generation();
            Ok(lease)
        })
    }

    /// `borrowMut()`: Available → Exclusive.
    pub fn borrow_mut(&self) -> Result<WriteLease<T>> {
        self.with_live(|rc| {
            match rc.borrow.get() {
                BorrowState::Available => {}
                BorrowState::Shared(_) => {
                    return Err(OwnershipError::BorrowConflict(
                        ConflictKind::WriteWhileReading,
                    ));
                }
                BorrowState::Exclusive => {
                    return Err(OwnershipError::BorrowConflict(
                        ConflictKind::WriteWhileWriting,
                    ));
                }
            }
            let lease = WriteLease::new(Rc::downgrade(rc));
            rc.borrow.set(BorrowState::Exclusive);
            rc.bump_generation();
            Ok(lease)
        })
    }

    /// `move()`: transfers the payload (O(1), no copy) to a new `Available`
    /// owner and leaves `self` in `Moved` permanently.
    pub fn move_out(&self) -> Result<Owner<T>> {
        let mut slot = self
            .slot
            .try_borrow_mut()
            .map_err(|_| OwnershipError::InternalState("owner slot is busy"))?;
        match slot.as_ref() {
            None => Err(OwnershipError::MovedValue),
            Some(rc) if rc.borrow.get() != BorrowState::Available => Err(
                OwnershipError::BorrowConflict(ConflictKind::MoveWhileBorrowed),
            ),
            Some(rc) => {
                rc.bump_generation();
                Ok(Owner {
                    slot: RefCell::new(slot.take()),
                })
            }
        }
    }

    /// `move()` with rollback, for the FFI layer (design §6.1: "if creating
    /// the new owner fails with a catchable error, keep the old owner").
    ///
    /// `wrap` receives the staged new owner, e.g. to allocate the PHP object
    /// around it. During `wrap`, `self` is observably `Moved`.
    ///
    /// - `wrap` returns `Ok(r)`: the move is committed and the call returns
    ///   `Ok(Ok(r))`.
    /// - `wrap` returns `Err((owner, e))` and `owner` is the staged owner,
    ///   *untouched*: the payload goes back into `self`, which is `Available`
    ///   again, and the call returns `Ok(Err(e))`. Untouched means it is the
    ///   same allocation (`Weak::ptr_eq`), no capability was handed out from
    ///   it since staging (no `move_out`, `borrow` or `borrow_mut`, even one
    ///   already released; tracked by the state's generation counter), and
    ///   its borrow state is `Available`. The payload is therefore exactly as
    ///   it was before the call, and no lease or later owner can observe it.
    /// - Any other hand-back (a different owner, a moved-from husk, the
    ///   result of a `move_out` inside `wrap`, an owner that was borrowed
    ///   inside `wrap`) fails with `InternalState`. Nothing is restored, `self`
    ///   stays `Moved` (fail-closed, invariant I5), and the handed-back owner
    ///   is dropped, so leases still held from it report `OwnerDropped`.
    pub fn move_with<R, E>(
        &self,
        wrap: impl FnOnce(Owner<T>) -> std::result::Result<R, (Owner<T>, E)>,
    ) -> Result<std::result::Result<R, E>> {
        let new_owner = self.move_out()?;
        let (identity, staged_generation) = {
            let slot = new_owner.slot.borrow();
            let rc = slot
                .as_ref()
                .ok_or(OwnershipError::InternalState("staged owner is empty"))?;
            (Rc::downgrade(rc), rc.generation.get())
        };
        match wrap(new_owner) {
            Ok(r) => Ok(Ok(r)),
            Err((back, e)) => {
                let rc = back.slot.into_inner().ok_or(OwnershipError::InternalState(
                    "move rollback received a moved-from owner",
                ))?;
                if !Weak::ptr_eq(&identity, &Rc::downgrade(&rc)) {
                    return Err(OwnershipError::InternalState(
                        "move rollback received a different owner",
                    ));
                }
                if rc.generation.get() != staged_generation {
                    return Err(OwnershipError::InternalState(
                        "move rollback received an owner that was moved or borrowed after staging",
                    ));
                }
                if rc.borrow.get() != BorrowState::Available {
                    return Err(OwnershipError::InternalState(
                        "move rollback received a borrowed owner",
                    ));
                }
                let mut slot = self.slot.try_borrow_mut().map_err(|_| {
                    OwnershipError::InternalState("owner slot is busy during rollback")
                })?;
                if slot.is_some() {
                    return Err(OwnershipError::InternalState(
                        "moved-from owner was refilled before rollback",
                    ));
                }
                *slot = Some(rc);
                Ok(Err(e))
            }
        }
    }

    /// Test hook: forces the raw borrow state, used to reach states that are
    /// unreachable in practice (counter overflow, inconsistent accounting).
    #[cfg(test)]
    pub(crate) fn force_borrow_state(&self, b: BorrowState) {
        if let Some(rc) = self.slot.borrow().as_ref() {
            rc.borrow.set(b);
        }
    }
}

impl<T> fmt::Debug for Owner<T> {
    /// Shows the ownership state only, never the payload.
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Owner")
            .field("state", &self.state())
            .finish()
    }
}
