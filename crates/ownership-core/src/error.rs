//! Error model (design §6.3).
//!
//! Each variant corresponds to one PHP exception class in P2. The core never
//! decides the PHP class; it only reports which condition failed.
//!
//! Precedence for lease operations (enforced in `lease.rs`):
//! 1. [`OwnershipError::ReleasedLease`]
//! 2. [`OwnershipError::OwnerDropped`]
//! 3. [`OwnershipError::InternalState`]
//! 4. operation-specific validation ([`OutOfBounds`](OwnershipError::OutOfBounds),
//!    [`Overflow`](OwnershipError::Overflow), [`Capacity`](OwnershipError::Capacity)).
//!
//! Owner operations check, in order: internal state of the owner slot,
//! [`MovedValue`](OwnershipError::MovedValue), then
//! [`BorrowConflict`](OwnershipError::BorrowConflict) / borrow counter overflow.

use std::fmt;

/// Result alias used throughout the core.
pub type Result<T, E = OwnershipError> = std::result::Result<T, E>;

/// Every failure the core can report. A failed operation never changes
/// borrow state or payload.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum OwnershipError {
    /// The owner was moved from (`Ownership\MovedValueException`).
    MovedValue,
    /// Read/write conflict, or move while borrowed (`Ownership\BorrowConflictException`).
    BorrowConflict(ConflictKind),
    /// The lease was released (`Ownership\ReleasedLeaseException`).
    ReleasedLease,
    /// The owner was destroyed while this lease was unreleased (`Ownership\OwnerDroppedException`).
    OwnerDropped,
    /// Index out of range, or pop on an empty vec (`OutOfBoundsException`).
    OutOfBounds(OutOfBoundsKind),
    /// Checked arithmetic overflow (`OverflowException`).
    Overflow(OverflowKind),
    /// Capacity limit (design §11) or allocation failure.
    Capacity(CapacityError),
    /// Internal inconsistency or a detected re-entrant access
    /// (`Ownership\InternalStateException`).
    InternalState(&'static str),
}

/// Which acquisition conflicted with the current borrow state.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum ConflictKind {
    /// `borrow()` while exclusively borrowed.
    ReadWhileWriting,
    /// `borrowMut()` while shared-borrowed.
    WriteWhileReading,
    /// `borrowMut()` while exclusively borrowed.
    WriteWhileWriting,
    /// `move()` while borrowed (shared or exclusive).
    MoveWhileBorrowed,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum OutOfBoundsKind {
    /// `get`/`set` with an index outside `0..len`.
    Index { index: i64, len: usize },
    /// `pop` on an empty vec.
    EmptyPop,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum OverflowKind {
    /// `sum` overflowed i64.
    Sum,
    /// The shared-borrow counter would overflow.
    BorrowCounter,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum CapacityError {
    /// The resulting length would exceed [`crate::MAX_ELEMENTS`].
    LimitExceeded { requested: usize, limit: usize },
    /// `len + additional` overflowed `usize`.
    ArithmeticOverflow,
    /// The allocator refused the reservation (`try_reserve` failed).
    AllocationFailed { requested: usize },
}

impl fmt::Display for OwnershipError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::MovedValue => f.write_str("value has been moved"),
            Self::BorrowConflict(kind) => match kind {
                ConflictKind::ReadWhileWriting => {
                    f.write_str("cannot borrow: value is mutably borrowed")
                }
                ConflictKind::WriteWhileReading => {
                    f.write_str("cannot borrow mutably: value is borrowed")
                }
                ConflictKind::WriteWhileWriting => {
                    f.write_str("cannot borrow mutably: value is already mutably borrowed")
                }
                ConflictKind::MoveWhileBorrowed => f.write_str("cannot move: value is borrowed"),
            },
            Self::ReleasedLease => f.write_str("lease has been released"),
            Self::OwnerDropped => f.write_str("owner has been dropped"),
            Self::OutOfBounds(OutOfBoundsKind::Index { index, len }) => {
                write!(f, "index {index} out of bounds for length {len}")
            }
            Self::OutOfBounds(OutOfBoundsKind::EmptyPop) => f.write_str("cannot pop: vec is empty"),
            Self::Overflow(OverflowKind::Sum) => f.write_str("integer overflow in sum"),
            Self::Overflow(OverflowKind::BorrowCounter) => {
                f.write_str("shared borrow counter overflow")
            }
            Self::Capacity(CapacityError::LimitExceeded { requested, limit }) => {
                write!(
                    f,
                    "length {requested} exceeds the limit of {limit} elements"
                )
            }
            Self::Capacity(CapacityError::ArithmeticOverflow) => {
                f.write_str("capacity computation overflowed")
            }
            Self::Capacity(CapacityError::AllocationFailed { requested }) => {
                write!(f, "failed to allocate capacity for {requested} elements")
            }
            Self::InternalState(what) => write!(f, "internal state error: {what}"),
        }
    }
}

impl std::error::Error for OwnershipError {}
