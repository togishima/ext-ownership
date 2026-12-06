//! `Vec<i64>` payload and the `OwnedVec` / lease operations (design §4, §11).
//!
//! PHP array validation (keys, element types, references) belongs to P2.
//! This module starts from Rust integers.

use crate::error::{CapacityError, OutOfBoundsKind, OverflowKind, OwnershipError, Result};
use crate::lease::{ReadLease, WriteLease};
use crate::owner::Owner;

/// Maximum number of elements per owner (design §11, provisional MVP limit).
pub const MAX_ELEMENTS: usize = 1_000_000;

/// Smallest non-zero capacity used when growing from empty.
const MIN_GROWTH: usize = 4;
const _: () = assert!(MIN_GROWTH <= MAX_ELEMENTS);

/// The `list<int>` payload. Invariant: `len() <= MAX_ELEMENTS` and
/// `capacity() <= MAX_ELEMENTS` whenever this type controls the allocation.
pub struct VecPayload {
    items: Vec<i64>,
}

pub type OwnedVec = Owner<VecPayload>;
pub type VecReadLease = ReadLease<VecPayload>;
pub type VecWriteLease = WriteLease<VecPayload>;

fn check_len(requested: usize) -> Result<()> {
    if requested > MAX_ELEMENTS {
        Err(OwnershipError::Capacity(CapacityError::LimitExceeded {
            requested,
            limit: MAX_ELEMENTS,
        }))
    } else {
        Ok(())
    }
}

fn alloc_failed(requested: usize) -> OwnershipError {
    OwnershipError::Capacity(CapacityError::AllocationFailed { requested })
}

impl VecPayload {
    /// Takes ownership of `items` (no copy). Fails if it is over the limit.
    /// Surplus capacity above the limit is trimmed.
    pub fn from_vec(mut items: Vec<i64>) -> Result<Self> {
        check_len(items.len())?;
        if items.capacity() > MAX_ELEMENTS {
            items.shrink_to(MAX_ELEMENTS);
        }
        Ok(Self { items })
    }

    /// Copies `values` into a fresh allocation. The allocation is fallible.
    pub fn from_slice(values: &[i64]) -> Result<Self> {
        check_len(values.len())?;
        let mut items = Vec::new();
        items
            .try_reserve_exact(values.len())
            .map_err(|_| alloc_failed(values.len()))?;
        items.extend_from_slice(values);
        Ok(Self { items })
    }

    pub fn len(&self) -> usize {
        self.items.len()
    }

    pub fn is_empty(&self) -> bool {
        self.items.is_empty()
    }

    fn index(&self, index: i64) -> Result<usize> {
        usize::try_from(index)
            .ok()
            .filter(|&i| i < self.items.len())
            .ok_or(OwnershipError::OutOfBounds(OutOfBoundsKind::Index {
                index,
                len: self.items.len(),
            }))
    }

    pub fn get(&self, index: i64) -> Result<i64> {
        Ok(self.items[self.index(index)?])
    }

    /// Checked sum. Overflow is an error, not a wrap or a float.
    pub fn sum(&self) -> Result<i64> {
        self.items.iter().try_fold(0i64, |acc, &v| {
            acc.checked_add(v)
                .ok_or(OwnershipError::Overflow(OverflowKind::Sum))
        })
    }

    /// O(n) snapshot copy (`toArray`). The allocation is fallible.
    pub fn to_vec(&self) -> Result<Vec<i64>> {
        let mut out = Vec::new();
        out.try_reserve_exact(self.items.len())
            .map_err(|_| alloc_failed(self.items.len()))?;
        out.extend_from_slice(&self.items);
        Ok(out)
    }

    pub fn as_slice(&self) -> &[i64] {
        &self.items
    }

    pub fn set(&mut self, index: i64, value: i64) -> Result<()> {
        let i = self.index(index)?;
        self.items[i] = value;
        Ok(())
    }

    /// Amortized O(1).
    pub fn push(&mut self, value: i64) -> Result<()> {
        self.reserve_for(1)?;
        self.items.push(value);
        Ok(())
    }

    /// `appendMany`: limit and allocation are checked before any element is
    /// written, so a failure leaves the payload untouched.
    pub fn append(&mut self, values: &[i64]) -> Result<()> {
        self.reserve_for(values.len())?;
        self.items.extend_from_slice(values);
        Ok(())
    }

    pub fn pop(&mut self) -> Result<i64> {
        self.items
            .pop()
            .ok_or(OwnershipError::OutOfBounds(OutOfBoundsKind::EmptyPop))
    }

    /// Ensures room for `additional` more elements. It checks length
    /// arithmetic and the limit, then reserves fallibly. Growth doubles
    /// capacity (amortized O(1) push) but never past `MAX_ELEMENTS`.
    fn reserve_for(&mut self, additional: usize) -> Result<()> {
        let len = self.items.len();
        let needed = len
            .checked_add(additional)
            .ok_or(OwnershipError::Capacity(CapacityError::ArithmeticOverflow))?;
        check_len(needed)?;
        let cap = self.items.capacity();
        if needed <= cap {
            return Ok(());
        }
        let target = needed
            .max(cap.saturating_mul(2))
            .clamp(MIN_GROWTH, MAX_ELEMENTS);
        // `target >= needed > cap >= len`, so the subtraction cannot underflow.
        self.items
            .try_reserve_exact(target - len)
            .map_err(|_| alloc_failed(target))
    }

    #[cfg(test)]
    pub(crate) fn capacity(&self) -> usize {
        self.items.capacity()
    }
}

impl Owner<VecPayload> {
    /// `OwnedVec::fromArray` after P2 has validated the PHP array.
    pub fn from_vec(items: Vec<i64>) -> Result<Self> {
        Ok(Owner::new(VecPayload::from_vec(items)?))
    }

    pub fn from_slice(values: &[i64]) -> Result<Self> {
        Ok(Owner::new(VecPayload::from_slice(values)?))
    }
}

macro_rules! read_ops {
    ($ty:ident) => {
        impl $ty<VecPayload> {
            pub fn count(&self) -> Result<usize> {
                self.with_payload(|p| Ok(p.len()))
            }

            pub fn get(&self, index: i64) -> Result<i64> {
                self.with_payload(|p| p.get(index))
            }

            pub fn sum(&self) -> Result<i64> {
                self.with_payload(VecPayload::sum)
            }

            /// `toArray` snapshot. The result is independent of the payload.
            pub fn to_vec(&self) -> Result<Vec<i64>> {
                self.with_payload(VecPayload::to_vec)
            }
        }
    };
}

read_ops!(ReadLease);
read_ops!(WriteLease);

impl WriteLease<VecPayload> {
    pub fn set(&self, index: i64, value: i64) -> Result<()> {
        self.with_payload_mut(|p| p.set(index, value))
    }

    pub fn push(&self, value: i64) -> Result<()> {
        self.with_payload_mut(|p| p.push(value))
    }

    pub fn append(&self, values: &[i64]) -> Result<()> {
        self.with_payload_mut(|p| p.append(values))
    }

    pub fn pop(&self) -> Result<i64> {
        self.with_payload_mut(VecPayload::pop)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn capacity_arithmetic_overflow_is_detected_before_mutation() {
        let mut p = VecPayload::from_slice(&[1]).unwrap();
        assert_eq!(
            p.reserve_for(usize::MAX),
            Err(OwnershipError::Capacity(CapacityError::ArithmeticOverflow))
        );
        assert_eq!(
            p.reserve_for(MAX_ELEMENTS),
            Err(OwnershipError::Capacity(CapacityError::LimitExceeded {
                requested: MAX_ELEMENTS + 1,
                limit: MAX_ELEMENTS
            }))
        );
        assert_eq!(p.as_slice(), &[1]);
    }
}
