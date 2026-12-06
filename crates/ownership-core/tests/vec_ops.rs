//! `Vec<i64>` payload semantics (design §4.5) and capacity limit (design §11).

use ownership_core::{
    CapacityError, MAX_ELEMENTS, OutOfBoundsKind, OverflowKind, OwnedVec, OwnershipError,
    VecPayload,
};

fn oob(index: i64, len: usize) -> OwnershipError {
    OwnershipError::OutOfBounds(OutOfBoundsKind::Index { index, len })
}

fn limit(requested: usize) -> OwnershipError {
    OwnershipError::Capacity(CapacityError::LimitExceeded {
        requested,
        limit: MAX_ELEMENTS,
    })
}

fn contents(owner: &OwnedVec) -> Vec<i64> {
    owner.borrow().unwrap().to_vec().unwrap()
}

#[test]
fn construction_copies_slice_and_takes_vec() {
    let mut src = vec![1, 2, 3];
    let owner = OwnedVec::from_slice(&src).unwrap();
    src[0] = 99; // input mutated after import
    assert_eq!(contents(&owner), vec![1, 2, 3]);

    let owner = OwnedVec::from_vec(vec![4, 5]).unwrap();
    assert_eq!(contents(&owner), vec![4, 5]);
    assert_eq!(
        contents(&OwnedVec::from_vec(vec![]).unwrap()),
        Vec::<i64>::new()
    );
}

#[test]
fn construction_limit() {
    let at = vec![0i64; MAX_ELEMENTS];
    assert_eq!(
        OwnedVec::from_slice(&at).unwrap().borrow().unwrap().count(),
        Ok(MAX_ELEMENTS)
    );
    assert!(VecPayload::from_vec(at).is_ok());

    let over = vec![0i64; MAX_ELEMENTS + 1];
    assert_eq!(
        OwnedVec::from_slice(&over).unwrap_err(),
        limit(MAX_ELEMENTS + 1)
    );
    assert_eq!(
        OwnedVec::from_vec(over).unwrap_err(),
        limit(MAX_ELEMENTS + 1)
    );
}

#[test]
fn count_get_bounds() {
    let owner = OwnedVec::from_slice(&[10, 20, 30]).unwrap();
    let r = owner.borrow().unwrap();
    assert_eq!(r.count(), Ok(3));
    assert_eq!(r.get(0), Ok(10));
    assert_eq!(r.get(2), Ok(30));
    assert_eq!(r.get(3), Err(oob(3, 3)));
    assert_eq!(r.get(-1), Err(oob(-1, 3)));
    assert_eq!(r.get(i64::MIN), Err(oob(i64::MIN, 3)));
    assert_eq!(r.get(i64::MAX), Err(oob(i64::MAX, 3)));

    let empty = OwnedVec::from_slice(&[]).unwrap();
    assert_eq!(empty.borrow().unwrap().get(0), Err(oob(0, 0)));
}

#[test]
fn sum_is_checked() {
    let ok = OwnedVec::from_slice(&[i64::MAX, -1, 1]).unwrap();
    assert_eq!(ok.borrow().unwrap().sum(), Ok(i64::MAX));

    let empty = OwnedVec::from_slice(&[]).unwrap();
    assert_eq!(empty.borrow().unwrap().sum(), Ok(0));

    let pos = OwnedVec::from_slice(&[i64::MAX, 1]).unwrap();
    assert_eq!(
        pos.borrow().unwrap().sum(),
        Err(OwnershipError::Overflow(OverflowKind::Sum))
    );
    let neg = OwnedVec::from_slice(&[i64::MIN, -1]).unwrap();
    let w = neg.borrow_mut().unwrap();
    assert_eq!(w.sum(), Err(OwnershipError::Overflow(OverflowKind::Sum)));
    // Overflow of a read does not change the payload.
    assert_eq!(w.to_vec().unwrap(), vec![i64::MIN, -1]);
}

#[test]
fn to_vec_is_an_independent_snapshot() {
    let owner = OwnedVec::from_slice(&[1, 2]).unwrap();
    let w = owner.borrow_mut().unwrap();
    let mut snap = w.to_vec().unwrap();
    w.push(3).unwrap();
    snap.push(100);
    assert_eq!(snap, vec![1, 2, 100]);
    assert_eq!(w.to_vec().unwrap(), vec![1, 2, 3]);
}

#[test]
fn set_valid_and_invalid() {
    let owner = OwnedVec::from_slice(&[1, 2, 3]).unwrap();
    let w = owner.borrow_mut().unwrap();
    w.set(1, -7).unwrap();
    assert_eq!(w.set(3, 0), Err(oob(3, 3)));
    assert_eq!(w.set(-1, 0), Err(oob(-1, 3)));
    assert_eq!(w.to_vec().unwrap(), vec![1, -7, 3]);
}

#[test]
fn push_pop() {
    let owner = OwnedVec::from_slice(&[]).unwrap();
    let w = owner.borrow_mut().unwrap();
    assert_eq!(
        w.pop(),
        Err(OwnershipError::OutOfBounds(OutOfBoundsKind::EmptyPop))
    );
    for i in 0..100 {
        w.push(i).unwrap();
    }
    assert_eq!(w.count(), Ok(100));
    assert_eq!(w.pop(), Ok(99));
    assert_eq!(w.count(), Ok(99));
    for _ in 0..99 {
        w.pop().unwrap();
    }
    assert_eq!(
        w.pop(),
        Err(OwnershipError::OutOfBounds(OutOfBoundsKind::EmptyPop))
    );
    assert_eq!(w.count(), Ok(0));
}

#[test]
fn push_at_limit_is_rejected_without_change() {
    let owner = OwnedVec::from_vec(vec![1; MAX_ELEMENTS - 1]).unwrap();
    let w = owner.borrow_mut().unwrap();
    w.push(2).unwrap();
    assert_eq!(w.count(), Ok(MAX_ELEMENTS));
    assert_eq!(w.push(3), Err(limit(MAX_ELEMENTS + 1)));
    assert_eq!(w.count(), Ok(MAX_ELEMENTS));
    assert_eq!(w.get(MAX_ELEMENTS as i64 - 1), Ok(2));
    // Room again after a pop.
    assert_eq!(w.pop(), Ok(2));
    w.push(4).unwrap();
}

#[test]
fn append_valid() {
    let owner = OwnedVec::from_slice(&[1]).unwrap();
    let w = owner.borrow_mut().unwrap();
    w.append(&[2, 3, 4]).unwrap();
    w.append(&[]).unwrap();
    assert_eq!(w.to_vec().unwrap(), vec![1, 2, 3, 4]);
}

#[test]
fn append_over_limit_leaves_payload_untouched() {
    let owner = OwnedVec::from_vec(vec![0; MAX_ELEMENTS - 2]).unwrap();
    let w = owner.borrow_mut().unwrap();
    assert_eq!(w.append(&[1, 2, 3]), Err(limit(MAX_ELEMENTS + 1)));
    assert_eq!(w.count(), Ok(MAX_ELEMENTS - 2));
    assert_eq!(w.get(MAX_ELEMENTS as i64 - 3), Ok(0));
    w.append(&[1, 2]).unwrap();
    assert_eq!(w.count(), Ok(MAX_ELEMENTS));

    let small = OwnedVec::from_slice(&[5]).unwrap();
    let w = small.borrow_mut().unwrap();
    assert_eq!(
        w.append(&vec![0; MAX_ELEMENTS]),
        Err(limit(MAX_ELEMENTS + 1))
    );
    assert_eq!(w.to_vec().unwrap(), vec![5]);
}

#[test]
fn failed_write_operations_do_not_change_payload() {
    let owner = OwnedVec::from_slice(&[1, 2, 3]).unwrap();
    let w = owner.borrow_mut().unwrap();
    let _ = w.set(10, 0);
    let _ = w.get(10);
    let _ = w.append(&vec![0; MAX_ELEMENTS]);
    assert_eq!(w.to_vec().unwrap(), vec![1, 2, 3]);
    w.release().unwrap();
    let r = owner.borrow().unwrap();
    assert_eq!(r.to_vec().unwrap(), vec![1, 2, 3]);
}

#[test]
fn writes_are_visible_to_later_readers_and_moved_owner() {
    let owner = OwnedVec::from_slice(&[1]).unwrap();
    {
        let w = owner.borrow_mut().unwrap();
        w.push(2).unwrap();
        w.set(0, 0).unwrap();
    }
    let moved = owner.move_out().unwrap();
    assert_eq!(contents(&moved), vec![0, 2]);
}

#[test]
fn capacity_errors_display() {
    assert!(limit(5).to_string().contains("limit"));
    assert!(
        OwnershipError::Capacity(CapacityError::ArithmeticOverflow)
            .to_string()
            .contains("overflow")
    );
}
