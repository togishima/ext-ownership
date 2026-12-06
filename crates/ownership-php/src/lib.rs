//! PHP extension `ownership` (design §6.2, P2).
//!
//! Exposes `Ownership\OwnedVec`, `Ownership\VecReadLease`,
//! `Ownership\VecWriteLease` and the `Ownership\*Exception` hierarchy on top
//! of `ownership-core`. NTS only; nothing request-scoped (no `Rc`, no zval) is
//! kept in module globals (ADR 0001 §7).
//!
//! Module layout: `vec` (the three classes), `error` (exceptions and the
//! error mapping), `ffi` (the only raw-zval / Zend-globals code).

mod error;
mod ffi;
mod vec;

use ext_php_rs::prelude::*;

#[php_module]
pub fn get_module(module: ModuleBuilder) -> ModuleBuilder {
    module
        .name("ownership")
        // Exceptions are registered by hand before the classes (see error.rs).
        .startup_function(error::register_exceptions)
        .class::<vec::OwnedVec>()
        .class::<vec::VecReadLease>()
        .class::<vec::VecWriteLease>()
}
