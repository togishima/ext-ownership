//! `Ownership\OwnedVec`, `Ownership\VecReadLease`, `Ownership\VecWriteLease`.
//!
//! Concrete wrappers around the `ownership-core` types (design §6.2). Rules
//! followed by every method here:
//!
//! - `&self` only. All mutability is inside the core (`Cell`/`RefCell`), so
//!   PHP aliases of one object never produce overlapping `&mut`.
//! - No PHP callbacks, ever.
//! - A new PHP wrapper object is allocated *before* the core state changes
//!   (borrow / borrowMut / move / fromArray). The Zend allocation is the only
//!   step that can fail outside our control (a bailout on `memory_limit`), so
//!   when it fails nothing has been committed. Once the core has committed,
//!   the remaining step (`initialize` on the fresh, unshared object) cannot
//!   fail. If it did, the core value is dropped, which releases a lease or
//!   frees a payload: fail-closed, never a leaked borrow.
//! - PHP values are produced only after the core call has returned, so no
//!   core borrow guard is live while Zend allocates (ADR 0001 §6).
//! - Constructors are private *and* always throw (ADR 0001 §5.1).
//! - Class flags are set explicitly (ADR 0001 §5.6) and no `Clone`/`Default`
//!   is implemented, so `clone` and `newInstanceWithoutConstructor` are refused.

use ext_php_rs::boxed::ZBox;
use ext_php_rs::class::RegisteredClass;
use ext_php_rs::flags::ClassFlags;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendClassObject, ZendHashTable};
use ext_php_rs::zend::BailoutGuard;
use ownership_core as core;

use crate::error::{Exc, list_error, not_constructible, to_php};
use crate::ffi::list_of_ints;

/// Final, not serializable, no dynamic properties.
const FLAGS: ClassFlags = ClassFlags::Final
    .union(ClassFlags::NotSerializable)
    .union(ClassFlags::NoDynamicProperties);

type Obj<T> = ZBox<ZendClassObject<T>>;

fn internal(msg: impl Into<String>) -> PhpException {
    Exc::InternalState.throw(msg)
}

/// Step 1 of creating a wrapper: allocate the uninitialized PHP object.
/// Until [`fill`] runs, every method on it fails with
/// `Error: Object of class … is not initialized`, and freeing it is a no-op.
fn alloc<T: RegisteredClass>() -> Obj<T> {
    ZendClassObject::new_uninit(None)
}

/// Step 2: put the already-committed Rust value into the fresh object.
fn fill<T: RegisteredClass>(obj: Obj<T>, value: T) -> PhpResult<Obj<T>> {
    match obj.initialize(value) {
        Ok(None) => Ok(obj),
        Ok(Some(_)) | Err(_) => Err(internal(format!(
            "internal state error: fresh {} wrapper was already initialized or borrowed",
            T::CLASS_NAME
        ))),
    }
}

fn len_to_php(n: usize) -> PhpResult<i64> {
    i64::try_from(n).map_err(|_| internal("internal state error: length does not fit in int"))
}

/// Builds the `toArray` snapshot from an owned copy. The copy sits in a
/// `BailoutGuard` while Zend allocates the array, so a `memory_limit` bailout
/// here frees it instead of leaking it for the life of the process.
fn snapshot_to_php(items: Vec<i64>) -> PhpResult<ZBox<ZendHashTable>> {
    let items = BailoutGuard::new(items);
    let cap = u32::try_from(items.len())
        .map_err(|_| internal("internal state error: snapshot too large"))?;
    let mut ht = ZendHashTable::with_capacity(cap);
    for &v in items.iter() {
        ht.push(v)
            .map_err(|e| internal(format!("internal state error: toArray failed: {e}")))?;
    }
    Ok(ht)
}

// ---------------------------------------------------------------- OwnedVec

/// The unique owner of a `list<int>` payload held in Rust.
#[php_class]
#[php(name = "Ownership\\OwnedVec")]
#[php(flags = FLAGS)]
pub struct OwnedVec {
    inner: core::OwnedVec,
}

#[php_impl]
impl OwnedVec {
    /// Always throws. Use `OwnedVec::fromArray()`.
    #[php(vis = "private")]
    pub fn __construct() -> PhpResult<Self> {
        Err(not_constructible(
            "Ownership\\OwnedVec",
            "OwnedVec::fromArray()",
        ))
    }

    /// Copies a `list<int>` into a new owner. Throws `LimitExceededException`
    /// above 1,000,000 elements and `\InvalidArgumentException` for anything
    /// that is not a list of raw ints. On failure no owner exists.
    pub fn from_array(values: &ZendHashTable) -> PhpResult<Obj<OwnedVec>> {
        let obj = alloc::<OwnedVec>();
        let items = list_of_ints(values).map_err(list_error)?;
        let inner = core::OwnedVec::from_vec(items).map_err(to_php)?;
        fill(obj, OwnedVec { inner })
    }

    /// Transfers the payload (O(1)) to a new owner; this object and all its
    /// PHP aliases become moved.
    #[php(name = "move")]
    pub fn move_(&self) -> PhpResult<Obj<OwnedVec>> {
        let obj = alloc::<OwnedVec>();
        let inner = self.inner.move_out().map_err(to_php)?;
        fill(obj, OwnedVec { inner })
    }

    pub fn is_moved(&self) -> PhpResult<bool> {
        self.inner.is_moved().map_err(to_php)
    }

    pub fn borrow(&self) -> PhpResult<Obj<VecReadLease>> {
        let obj = alloc::<VecReadLease>();
        let inner = self.inner.borrow().map_err(to_php)?;
        fill(obj, VecReadLease { inner })
    }

    pub fn borrow_mut(&self) -> PhpResult<Obj<VecWriteLease>> {
        let obj = alloc::<VecWriteLease>();
        let inner = self.inner.borrow_mut().map_err(to_php)?;
        fill(obj, VecWriteLease { inner })
    }

    // Owner-level reads go through a temporary shared lease, so they follow
    // the borrow rules exactly: allowed while Available or Shared,
    // BorrowConflictException while a write lease is active.

    pub fn count(&self) -> PhpResult<i64> {
        let n = self
            .inner
            .borrow()
            .and_then(|r| r.count())
            .map_err(to_php)?;
        len_to_php(n)
    }

    pub fn get(&self, index: i64) -> PhpResult<i64> {
        self.inner
            .borrow()
            .and_then(|r| r.get(index))
            .map_err(to_php)
    }

    pub fn sum(&self) -> PhpResult<i64> {
        self.inner.borrow().and_then(|r| r.sum()).map_err(to_php)
    }
}

// ------------------------------------------------------------- read lease

/// Shared, read-only access to an `OwnedVec` payload.
#[php_class]
#[php(name = "Ownership\\VecReadLease")]
#[php(flags = FLAGS)]
pub struct VecReadLease {
    inner: core::VecReadLease,
}

#[php_impl]
impl VecReadLease {
    /// Always throws. Use `OwnedVec::borrow()`.
    #[php(vis = "private")]
    pub fn __construct() -> PhpResult<Self> {
        Err(not_constructible(
            "Ownership\\VecReadLease",
            "OwnedVec::borrow()",
        ))
    }

    pub fn count(&self) -> PhpResult<i64> {
        len_to_php(self.inner.count().map_err(to_php)?)
    }

    pub fn get(&self, index: i64) -> PhpResult<i64> {
        self.inner.get(index).map_err(to_php)
    }

    pub fn sum(&self) -> PhpResult<i64> {
        self.inner.sum().map_err(to_php)
    }

    /// O(n) snapshot; later changes to the payload do not affect it.
    pub fn to_array(&self) -> PhpResult<ZBox<ZendHashTable>> {
        snapshot_to_php(self.inner.to_vec().map_err(to_php)?)
    }

    /// Idempotent. Valid in every lease state.
    pub fn release(&self) -> PhpResult<()> {
        self.inner.release().map_err(to_php)
    }
}

// ------------------------------------------------------------ write lease

/// Exclusive read-write access to an `OwnedVec` payload.
#[php_class]
#[php(name = "Ownership\\VecWriteLease")]
#[php(flags = FLAGS)]
pub struct VecWriteLease {
    inner: core::VecWriteLease,
}

#[php_impl]
impl VecWriteLease {
    /// Always throws. Use `OwnedVec::borrowMut()`.
    #[php(vis = "private")]
    pub fn __construct() -> PhpResult<Self> {
        Err(not_constructible(
            "Ownership\\VecWriteLease",
            "OwnedVec::borrowMut()",
        ))
    }

    pub fn count(&self) -> PhpResult<i64> {
        len_to_php(self.inner.count().map_err(to_php)?)
    }

    pub fn get(&self, index: i64) -> PhpResult<i64> {
        self.inner.get(index).map_err(to_php)
    }

    pub fn sum(&self) -> PhpResult<i64> {
        self.inner.sum().map_err(to_php)
    }

    /// O(n) snapshot; later changes to the payload do not affect it.
    pub fn to_array(&self) -> PhpResult<ZBox<ZendHashTable>> {
        snapshot_to_php(self.inner.to_vec().map_err(to_php)?)
    }

    pub fn set(&self, index: i64, value: i64) -> PhpResult<()> {
        self.inner.set(index, value).map_err(to_php)
    }

    pub fn push(&self, value: i64) -> PhpResult<()> {
        self.inner.push(value).map_err(to_php)
    }

    /// Validates the whole input, then appends it. Any failure leaves the
    /// payload unchanged.
    pub fn append(&self, values: &ZendHashTable) -> PhpResult<()> {
        // Lease state errors take precedence over input validation (§6.3).
        self.inner.count().map_err(to_php)?;
        let items = list_of_ints(values).map_err(list_error)?;
        self.inner.append(&items).map_err(to_php)
    }

    pub fn pop(&self) -> PhpResult<i64> {
        self.inner.pop().map_err(to_php)
    }

    /// Idempotent. Valid in every lease state.
    pub fn release(&self) -> PhpResult<()> {
        self.inner.release().map_err(to_php)
    }
}
