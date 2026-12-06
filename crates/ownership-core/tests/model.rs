//! Property-based test (design §9.1): random sequences of
//! acquire / read / write / release / move / drop operations, run both against
//! the real core and a deliberately naive reference model, comparing every
//! observable outcome.
//!
//! Owner and lease handles have stable identifiers (their index in the
//! handle tables), so the model tracks *which* handle each operation hits.
//! After every step all live owners' states and all live leases' statuses
//! are compared as well, not only the operation's return value.

use std::num::NonZeroUsize;

use ownership_core::{
    ConflictKind, LeaseState, MAX_ELEMENTS, OutOfBoundsKind, OverflowKind, OwnedVec, OwnerState,
    OwnershipError, VecReadLease, VecWriteLease,
};
use proptest::prelude::*;
use proptest::sample::Index;

#[derive(Clone, Debug)]
enum Op {
    NewOwner(Vec<i64>),
    Borrow(Index),
    BorrowMut(Index),
    Move(Index),
    DropOwner(Index),
    State(Index),
    Release(Index),
    DropLease(Index),
    Count(Index),
    Get(Index, i64),
    Sum(Index),
    ToVec(Index),
    Set(Index, i64, i64),
    Push(Index, i64),
    Pop(Index),
    Append(Index, Vec<i64>),
}

#[derive(Clone, Debug, PartialEq)]
enum Val {
    Unit,
    Int(i64),
    Len(usize),
    Items(Vec<i64>),
    State(OwnerState),
    Bool(bool),
}

type Outcome = Result<Val, OwnershipError>;

// ---------------- reference model ----------------

struct MOwner {
    /// `None` = moved from.
    payload: Option<usize>,
}

struct MPayload {
    items: Vec<i64>,
    readers: usize,
    writer: bool,
    alive: bool,
}

struct MLease {
    payload: usize,
    write: bool,
    released: bool,
}

#[derive(Default)]
struct Model {
    owners: Vec<Option<MOwner>>,
    payloads: Vec<MPayload>,
    leases: Vec<Option<MLease>>,
}

impl Model {
    fn new_owner(&mut self, items: Vec<i64>) {
        self.payloads.push(MPayload {
            items,
            readers: 0,
            writer: false,
            alive: true,
        });
        self.owners.push(Some(MOwner {
            payload: Some(self.payloads.len() - 1),
        }));
    }

    fn owner_state(&self, o: usize) -> OwnerState {
        match self.owners[o].as_ref().unwrap().payload {
            None => OwnerState::Moved,
            Some(p) => {
                let p = &self.payloads[p];
                if p.writer {
                    OwnerState::Exclusive
                } else if let Some(n) = NonZeroUsize::new(p.readers) {
                    OwnerState::Shared(n)
                } else {
                    OwnerState::Available
                }
            }
        }
    }

    fn lease_status(&self, l: usize) -> LeaseState {
        let lease = self.leases[l].as_ref().unwrap();
        if lease.released {
            LeaseState::Released
        } else if !self.payloads[lease.payload].alive {
            LeaseState::OwnerDropped
        } else {
            LeaseState::Active
        }
    }

    fn borrow(&mut self, o: usize, write: bool) -> Outcome {
        let p = self.owners[o]
            .as_ref()
            .unwrap()
            .payload
            .ok_or(OwnershipError::MovedValue)?;
        let pl = &mut self.payloads[p];
        match (write, pl.readers > 0, pl.writer) {
            (false, _, true) => {
                return Err(OwnershipError::BorrowConflict(
                    ConflictKind::ReadWhileWriting,
                ));
            }
            (true, true, _) => {
                return Err(OwnershipError::BorrowConflict(
                    ConflictKind::WriteWhileReading,
                ));
            }
            (true, _, true) => {
                return Err(OwnershipError::BorrowConflict(
                    ConflictKind::WriteWhileWriting,
                ));
            }
            (false, _, false) => pl.readers += 1,
            (true, false, false) => pl.writer = true,
        }
        self.leases.push(Some(MLease {
            payload: p,
            write,
            released: false,
        }));
        Ok(Val::Unit)
    }

    fn move_out(&mut self, o: usize) -> Outcome {
        let p = self.owners[o]
            .as_ref()
            .unwrap()
            .payload
            .ok_or(OwnershipError::MovedValue)?;
        let pl = &self.payloads[p];
        if pl.readers > 0 || pl.writer {
            return Err(OwnershipError::BorrowConflict(
                ConflictKind::MoveWhileBorrowed,
            ));
        }
        self.owners[o].as_mut().unwrap().payload = None;
        self.owners.push(Some(MOwner { payload: Some(p) }));
        Ok(Val::Unit)
    }

    fn drop_owner(&mut self, o: usize) {
        if let Some(p) = self.owners[o].take().unwrap().payload {
            self.payloads[p].alive = false;
        }
    }

    fn release(&mut self, l: usize) -> Outcome {
        let lease = self.leases[l].as_mut().unwrap();
        if lease.released {
            return Ok(Val::Unit);
        }
        lease.released = true;
        let pl = &mut self.payloads[lease.payload];
        if pl.alive {
            if lease.write {
                pl.writer = false;
            } else {
                pl.readers -= 1;
            }
        }
        Ok(Val::Unit)
    }

    /// Lease precedence: released, then owner dropped, then the operation.
    fn with_items(&mut self, l: usize, f: impl FnOnce(&mut Vec<i64>) -> Outcome) -> Outcome {
        let lease = self.leases[l].as_ref().unwrap();
        if lease.released {
            return Err(OwnershipError::ReleasedLease);
        }
        let pl = &mut self.payloads[lease.payload];
        if !pl.alive {
            return Err(OwnershipError::OwnerDropped);
        }
        f(&mut pl.items)
    }
}

fn model_index(items: &[i64], index: i64) -> Result<usize, OwnershipError> {
    if index >= 0 && (index as u64) < items.len() as u64 {
        Ok(index as usize)
    } else {
        Err(OwnershipError::OutOfBounds(OutOfBoundsKind::Index {
            index,
            len: items.len(),
        }))
    }
}

fn model_sum(items: &[i64]) -> Outcome {
    // Design §4.5: checked addition, left to right. An intermediate overflow
    // is an error even if later elements would bring the total back in range.
    // Computed in i128 here so the model does not share code with the core.
    let mut acc: i128 = 0;
    for &v in items {
        acc += v as i128;
        if acc > i64::MAX as i128 || acc < i64::MIN as i128 {
            return Err(OwnershipError::Overflow(OverflowKind::Sum));
        }
    }
    Ok(Val::Int(acc as i64))
}

// ---------------- system under test ----------------

enum RealLease {
    Read(VecReadLease),
    Write(VecWriteLease),
}

#[derive(Default)]
struct Real {
    owners: Vec<Option<OwnedVec>>,
    leases: Vec<Option<RealLease>>,
}

fn unit<T>(r: Result<T, OwnershipError>) -> Outcome {
    r.map(|_| Val::Unit)
}

macro_rules! on_lease {
    ($lease:expr, $l:ident => $body:expr) => {
        match $lease {
            RealLease::Read($l) => $body,
            RealLease::Write($l) => $body,
        }
    };
}

// ---------------- harness ----------------

fn live(v: &[Option<impl Sized>]) -> Vec<usize> {
    v.iter()
        .enumerate()
        .filter_map(|(i, x)| x.as_ref().map(|_| i))
        .collect()
}

fn pick(ids: &[usize], idx: &Index) -> Option<usize> {
    (!ids.is_empty()).then(|| ids[idx.index(ids.len())])
}

/// Runs one op on both sides. Returns `None` if the op had no applicable
/// target (e.g. no live lease) and was skipped.
fn step(model: &mut Model, real: &mut Real, op: &Op) -> Option<(Outcome, Outcome)> {
    let owners = live(&real.owners);
    let leases = live(&real.leases);
    let write_leases: Vec<usize> = leases
        .iter()
        .copied()
        .filter(|&l| matches!(real.leases[l], Some(RealLease::Write(_))))
        .collect();

    Some(match op {
        Op::NewOwner(items) => {
            model.new_owner(items.clone());
            let r = OwnedVec::from_slice(items).map(|o| real.owners.push(Some(o)));
            (Ok(Val::Unit), unit(r))
        }
        Op::Borrow(i) | Op::BorrowMut(i) => {
            let o = pick(&owners, i)?;
            let write = matches!(op, Op::BorrowMut(_));
            let m = model.borrow(o, write);
            let owner = real.owners[o].as_ref().unwrap();
            let r = if write {
                owner.borrow_mut().map(RealLease::Write)
            } else {
                owner.borrow().map(RealLease::Read)
            };
            let r = r.map(|l| real.leases.push(Some(l)));
            (m, unit(r))
        }
        Op::Move(i) => {
            let o = pick(&owners, i)?;
            let m = model.move_out(o);
            let r = real.owners[o]
                .as_ref()
                .unwrap()
                .move_out()
                .map(|n| real.owners.push(Some(n)));
            (m, unit(r))
        }
        Op::DropOwner(i) => {
            let o = pick(&owners, i)?;
            model.drop_owner(o);
            real.owners[o] = None;
            (Ok(Val::Unit), Ok(Val::Unit))
        }
        Op::State(i) => {
            let o = pick(&owners, i)?;
            let owner = real.owners[o].as_ref().unwrap();
            let m = model.owner_state(o);
            let moved = owner.is_moved().map(Val::Bool);
            assert_eq!(moved, Ok(Val::Bool(m == OwnerState::Moved)));
            (Ok(Val::State(m)), owner.state().map(Val::State))
        }
        Op::Release(i) => {
            let l = pick(&leases, i)?;
            let m = model.release(l);
            let r = on_lease!(real.leases[l].as_ref().unwrap(), x => x.release());
            (m, unit(r))
        }
        Op::DropLease(i) => {
            let l = pick(&leases, i)?;
            let m = model.release(l);
            model.leases[l] = None;
            real.leases[l] = None;
            (m, Ok(Val::Unit))
        }
        Op::Count(i) => {
            let l = pick(&leases, i)?;
            let m = model.with_items(l, |v| Ok(Val::Len(v.len())));
            let r = on_lease!(real.leases[l].as_ref().unwrap(), x => x.count().map(Val::Len));
            (m, r)
        }
        Op::Get(i, idx) => {
            let l = pick(&leases, i)?;
            let m = model.with_items(l, |v| model_index(v, *idx).map(|k| Val::Int(v[k])));
            let r = on_lease!(real.leases[l].as_ref().unwrap(), x => x.get(*idx).map(Val::Int));
            (m, r)
        }
        Op::Sum(i) => {
            let l = pick(&leases, i)?;
            let m = model.with_items(l, |v| model_sum(v));
            let r = on_lease!(real.leases[l].as_ref().unwrap(), x => x.sum().map(Val::Int));
            (m, r)
        }
        Op::ToVec(i) => {
            let l = pick(&leases, i)?;
            let m = model.with_items(l, |v| Ok(Val::Items(v.clone())));
            let r = on_lease!(real.leases[l].as_ref().unwrap(), x => x.to_vec().map(Val::Items));
            (m, r)
        }
        Op::Set(i, idx, val) => {
            let l = pick(&write_leases, i)?;
            let m = model.with_items(l, |v| {
                let k = model_index(v, *idx)?;
                v[k] = *val;
                Ok(Val::Unit)
            });
            let r = write_lease(real, l).set(*idx, *val);
            (m, unit(r))
        }
        Op::Push(i, val) => {
            let l = pick(&write_leases, i)?;
            let m = model.with_items(l, |v| {
                if v.len() + 1 > MAX_ELEMENTS {
                    return Err(limit_err(v.len() + 1));
                }
                v.push(*val);
                Ok(Val::Unit)
            });
            let r = write_lease(real, l).push(*val);
            (m, unit(r))
        }
        Op::Pop(i) => {
            let l = pick(&write_leases, i)?;
            let m = model.with_items(l, |v| {
                v.pop()
                    .map(Val::Int)
                    .ok_or(OwnershipError::OutOfBounds(OutOfBoundsKind::EmptyPop))
            });
            let r = write_lease(real, l).pop().map(Val::Int);
            (m, r)
        }
        Op::Append(i, vals) => {
            let l = pick(&write_leases, i)?;
            let m = model.with_items(l, |v| {
                if v.len() + vals.len() > MAX_ELEMENTS {
                    return Err(limit_err(v.len() + vals.len()));
                }
                v.extend_from_slice(vals);
                Ok(Val::Unit)
            });
            let r = write_lease(real, l).append(vals);
            (m, unit(r))
        }
    })
}

fn limit_err(requested: usize) -> OwnershipError {
    OwnershipError::Capacity(ownership_core::CapacityError::LimitExceeded {
        requested,
        limit: MAX_ELEMENTS,
    })
}

fn write_lease(real: &Real, l: usize) -> &VecWriteLease {
    match real.leases[l].as_ref().unwrap() {
        RealLease::Write(w) => w,
        RealLease::Read(_) => unreachable!("picked from write leases"),
    }
}

/// Compares every live handle's observable state.
fn check_all(model: &Model, real: &Real) -> Result<(), TestCaseError> {
    for o in live(&real.owners) {
        prop_assert!(model.owners[o].is_some());
        prop_assert_eq!(
            real.owners[o].as_ref().unwrap().state().unwrap(),
            model.owner_state(o),
            "owner #{}",
            o
        );
    }
    for l in live(&real.leases) {
        let status = on_lease!(real.leases[l].as_ref().unwrap(), x => x.status());
        prop_assert_eq!(status, model.lease_status(l), "lease #{}", l);
    }
    // I2 on the model side too: readers and writer never coexist.
    for p in &model.payloads {
        prop_assert!(!(p.readers > 0 && p.writer));
    }
    Ok(())
}

// ---------------- strategies ----------------

fn value() -> impl Strategy<Value = i64> {
    prop_oneof![
        8 => -3i64..=3,
        1 => Just(i64::MAX),
        1 => Just(i64::MIN),
        1 => any::<i64>(),
    ]
}

fn index_arg() -> impl Strategy<Value = i64> {
    prop_oneof![
        8 => -2i64..8,
        1 => Just(i64::MIN),
        1 => Just(i64::MAX),
    ]
}

fn op() -> impl Strategy<Value = Op> {
    let idx = any::<Index>;
    prop_oneof![
        1 => prop::collection::vec(value(), 0..6).prop_map(Op::NewOwner),
        6 => idx().prop_map(Op::Borrow),
        4 => idx().prop_map(Op::BorrowMut),
        3 => idx().prop_map(Op::Move),
        1 => idx().prop_map(Op::DropOwner),
        2 => idx().prop_map(Op::State),
        5 => idx().prop_map(Op::Release),
        3 => idx().prop_map(Op::DropLease),
        2 => idx().prop_map(Op::Count),
        3 => (idx(), index_arg()).prop_map(|(i, k)| Op::Get(i, k)),
        2 => idx().prop_map(Op::Sum),
        2 => idx().prop_map(Op::ToVec),
        3 => (idx(), index_arg(), value()).prop_map(|(i, k, v)| Op::Set(i, k, v)),
        3 => (idx(), value()).prop_map(|(i, v)| Op::Push(i, v)),
        2 => idx().prop_map(Op::Pop),
        2 => (idx(), prop::collection::vec(value(), 0..5)).prop_map(|(i, v)| Op::Append(i, v)),
    ]
}

proptest! {
    #![proptest_config(ProptestConfig {
        // 2048 by default; `PROPTEST_CASES=N` overrides for longer soaks.
        cases: std::env::var("PROPTEST_CASES")
            .ok()
            .and_then(|v| v.parse().ok())
            .unwrap_or(2048),
        ..ProptestConfig::default()
    })]

    #[test]
    fn core_matches_reference_model(
        initial in prop::collection::vec(value(), 0..6),
        ops in prop::collection::vec(op(), 1..120),
    ) {
        let mut model = Model::default();
        let mut real = Real::default();
        let (m, r) = step(&mut model, &mut real, &Op::NewOwner(initial)).unwrap();
        prop_assert_eq!(m, r);
        for (i, op) in ops.iter().enumerate() {
            if let Some((m, r)) = step(&mut model, &mut real, op) {
                prop_assert_eq!(&m, &r, "step {}: {:?}", i, op);
            }
            check_all(&model, &real)?;
        }
        // Teardown in a random-ish order must not panic, and dropping all
        // leases first must leave every live owner Available.
        real.leases.clear();
        for o in live(&real.owners) {
            let s = real.owners[o].as_ref().unwrap().state().unwrap();
            prop_assert!(matches!(s, OwnerState::Available | OwnerState::Moved));
        }
    }
}
