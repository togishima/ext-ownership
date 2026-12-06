//! PHP exception classes and the core-error mapping (design §6.3).
//!
//! Hierarchy:
//!
//! ```text
//! \LogicException
//! ├── Ownership\OwnershipException
//! │   ├── MovedValueException       core MovedValue
//! │   ├── BorrowConflictException   core BorrowConflict(*)
//! │   ├── ReleasedLeaseException    core ReleasedLease
//! │   ├── OwnerDroppedException     core OwnerDropped
//! │   ├── LimitExceededException    core Capacity(*)
//! │   └── InternalStateException    core InternalState
//! └── \InvalidArgumentException     binding: array is not list<int> (SPL)
//!
//! \RuntimeException (SPL)
//! ├── \OutOfBoundsException         core OutOfBounds(*)
//! └── \OverflowException            core Overflow(*)
//! ```
//!
//! Each core error maps to exactly one class ([`to_php`]). Argument type errors
//! (wrong scalar type for `int $index`, non-array for `array $values`) are
//! raised by the engine / ext-php-rs before any of this code runs and stay
//! `\TypeError`.
//!
//! The custom `Ownership\*` classes are registered by hand in MINIT
//! ([`register_exceptions`]), not with `#[php_class]`: `#[php_class]` installs
//! ext-php-rs's own `create_object`, which skips `zend_default_exception_new`,
//! so thrown exceptions had an empty file, line 0 and no trace. Without an
//! override the classes inherit `create_object` from `\LogicException` and
//! behave like any userland exception subclass (including being serializable,
//! as all exceptions are).

use ext_php_rs::args::ArgInfoTables;
use ext_php_rs::builders::ClassBuilder;
use ext_php_rs::prelude::*;
use ext_php_rs::zend::{ClassEntry, ce};
use ownership_core::OwnershipError;

use crate::ffi::{InvalidArray, ListError, find_class};

/// The exception classes thrown by the extension.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Exc {
    MovedValue,
    BorrowConflict,
    ReleasedLease,
    OwnerDropped,
    LimitExceeded,
    InternalState,
    InvalidArgument,
    OutOfBounds,
    Overflow,
}

const BASE: &str = "Ownership\\OwnershipException";

impl Exc {
    /// Custom `Ownership\*` subclasses registered during MINIT under `OwnershipException`.
    const REGISTERED: [Exc; 6] = [
        Exc::MovedValue,
        Exc::BorrowConflict,
        Exc::ReleasedLease,
        Exc::OwnerDropped,
        Exc::LimitExceeded,
        Exc::InternalState,
    ];

    pub const fn class_name(self) -> &'static str {
        match self {
            Exc::MovedValue => "Ownership\\MovedValueException",
            Exc::BorrowConflict => "Ownership\\BorrowConflictException",
            Exc::ReleasedLease => "Ownership\\ReleasedLeaseException",
            Exc::OwnerDropped => "Ownership\\OwnerDroppedException",
            Exc::LimitExceeded => "Ownership\\LimitExceededException",
            Exc::InternalState => "Ownership\\InternalStateException",
            Exc::InvalidArgument => "InvalidArgumentException",
            Exc::OutOfBounds => "OutOfBoundsException",
            Exc::Overflow => "OverflowException",
        }
    }

    /// Builds the exception. The class entry is looked up per throw rather
    /// than cached, because class entries do not survive a module restart.
    pub fn throw(self, msg: impl Into<String>) -> PhpException {
        let msg = msg.into();
        match find_class(self.class_name()) {
            Some(ce) => PhpException::new(msg, 0, ce),
            // Unreachable once MINIT succeeded. Loud, never a silent substitute.
            None => PhpException::new(
                format!(
                    "ownership: exception class {} is not registered: {msg}",
                    self.class_name()
                ),
                0,
                ce::error(),
            ),
        }
    }
}

#[allow(clippy::expect_used)]
fn logic_exception() -> &'static ClassEntry {
    // Checked in `register_exceptions` before any class is built.
    find_class("LogicException").expect("LogicException vanished during MINIT")
}

#[allow(clippy::expect_used)]
fn base_exception() -> &'static ClassEntry {
    // Registered just before the children in `register_exceptions`.
    find_class(BASE).expect("Ownership\\OwnershipException vanished during MINIT")
}

/// Keeps the (empty) arg-info tables alive: the engine may point into them
/// for the life of the process.
fn keep(_: &'static mut ClassEntry, args: ArgInfoTables) {
    std::mem::forget(args);
}

/// MINIT hook (runs before ext-php-rs registers the `#[php_class]` types).
/// Registers `Ownership\OwnershipException extends \LogicException` and its
/// six `Ownership\*` subclasses. Fails module startup, with a core warning,
/// if any required SPL exception class is missing or a registration fails.
pub extern "C" fn register_exceptions(_ty: i32, _module_number: i32) -> i32 {
    ext_php_rs::internal::startup_guard(|| {
        // `startup_guard` turns this panic into a core warning naming the
        // cause, and module startup fails (no silent fallback base class).
        for spl in [
            "LogicException",
            "InvalidArgumentException",
            "OutOfBoundsException",
            "OverflowException",
        ] {
            assert!(
                find_class(spl).is_some(),
                "{spl} (ext/spl) is not registered"
            );
        }
        ClassBuilder::new(BASE)
            .extends((logic_exception, "\\LogicException"))
            .registration(keep)
            .register()?;
        for exc in Exc::REGISTERED {
            ClassBuilder::new(exc.class_name())
                .extends((base_exception, BASE))
                .registration(keep)
                .register()?;
        }
        Ok(())
    })
}

/// The single core-error → PHP-exception mapping.
pub fn to_php(e: OwnershipError) -> PhpException {
    let exc = match e {
        OwnershipError::MovedValue => Exc::MovedValue,
        OwnershipError::BorrowConflict(_) => Exc::BorrowConflict,
        OwnershipError::ReleasedLease => Exc::ReleasedLease,
        OwnershipError::OwnerDropped => Exc::OwnerDropped,
        OwnershipError::OutOfBounds(_) => Exc::OutOfBounds,
        OwnershipError::Overflow(_) => Exc::Overflow,
        OwnershipError::Capacity(_) => Exc::LimitExceeded,
        OwnershipError::InternalState(_) => Exc::InternalState,
    };
    exc.throw(e.to_string())
}

/// Mapping for binding-level array validation. The length and allocation
/// cases reuse the core's capacity error so the message matches the core.
pub fn list_error(e: ListError) -> PhpException {
    use ownership_core::{CapacityError, MAX_ELEMENTS};
    match e {
        ListError::TooLong(requested) => {
            to_php(OwnershipError::Capacity(CapacityError::LimitExceeded {
                requested,
                limit: MAX_ELEMENTS,
            }))
        }
        ListError::Alloc(requested) => {
            to_php(OwnershipError::Capacity(CapacityError::AllocationFailed {
                requested,
            }))
        }
        ListError::Invalid(why) => invalid_array(&why),
    }
}

fn invalid_array(why: &InvalidArray) -> PhpException {
    Exc::InvalidArgument.throw(why.to_string())
}

/// For the always-failing constructors (ADR 0001 §5.1). An `\Error`, because
/// calling it is a programming error, not an ownership condition.
pub fn not_constructible(class: &str, factory: &str) -> PhpException {
    PhpException::new(
        format!("{class} cannot be constructed directly; use {factory}"),
        0,
        ce::error(),
    )
}
