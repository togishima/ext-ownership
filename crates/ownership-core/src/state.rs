//! Shared state behind an owner (design §5, §6.1).

use std::cell::{Cell, RefCell};
use std::num::NonZeroUsize;

/// The allocation the owner holds strongly and leases hold weakly.
///
/// The borrow accounting lives in a `Cell` next to the payload instead of
/// inside the payload's `RefCell`. Acquire and release therefore never
/// contend with a payload access. In particular, a release from `Drop`
/// cannot fail because the payload happens to be borrowed. The payload
/// `RefCell` is only borrowed for the duration of a single native operation.
///
/// `generation` counts every capability handed out from this allocation:
/// each `move_out` and each lease acquisition bumps it. `Owner::move_with`
/// compares it to decide whether a staged owner was left untouched.
pub(crate) struct State<T> {
    pub(crate) borrow: Cell<BorrowState>,
    pub(crate) generation: Cell<u64>,
    pub(crate) payload: RefCell<T>,
}

impl<T> State<T> {
    pub(crate) fn new(payload: T) -> Self {
        Self {
            borrow: Cell::new(BorrowState::Available),
            generation: Cell::new(0),
            payload: RefCell::new(payload),
        }
    }

    /// Records that a capability was handed out. Wrapping is harmless: a
    /// false match would need exactly 2^64 bumps inside one `move_with`.
    pub(crate) fn bump_generation(&self) {
        self.generation.set(self.generation.get().wrapping_add(1));
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum BorrowState {
    Available,
    Shared(NonZeroUsize),
    Exclusive,
}

/// Observable owner state, the columns of the design §5 table.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum OwnerState {
    Available,
    Shared(NonZeroUsize),
    Exclusive,
    Moved,
}

impl From<BorrowState> for OwnerState {
    fn from(b: BorrowState) -> Self {
        match b {
            BorrowState::Available => Self::Available,
            BorrowState::Shared(n) => Self::Shared(n),
            BorrowState::Exclusive => Self::Exclusive,
        }
    }
}

/// Independent lease state (design §5).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum LeaseState {
    Active,
    Released,
    OwnerDropped,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum LeaseKind {
    Read,
    Write,
}
