//! P0 feasibility spike. Not the ownership core: this crate only exists to
//! observe how an ext-php-rs class wrapper behaves under the PHP object
//! lifecycle (see docs/adr/0001-ffi-feasibility.md).

use std::sync::Mutex;
use std::sync::atomic::{AtomicU64, Ordering};

use ext_php_rs::flags::ClassFlags;
use ext_php_rs::prelude::*;

static DROPS: AtomicU64 = AtomicU64::new(0);
static DROP_LOG: Mutex<Vec<i64>> = Mutex::new(Vec::new());

/// Wrapped Rust value. No public constructor, no `Clone`.
#[php_class]
#[php(name = "Spike\\Handle")]
// `|` on bitflags is not `const`; the macro emits the flags into a const item,
// so combine them with the const `union` instead.
#[php(flags = ClassFlags::Final
    .union(ClassFlags::NotSerializable)
    .union(ClassFlags::NoDynamicProperties))]
pub struct Handle {
    id: i64,
    touches: i64,
}

#[php_impl]
impl Handle {
    /// Private *and* always failing: a private constructor alone is still
    /// reachable from a closure bound to this class scope.
    #[php(vis = "private")]
    pub fn __construct() -> PhpResult<Self> {
        Err("Spike\\Handle cannot be constructed directly; use Handle::create()".into())
    }

    pub fn create(id: i64) -> Self {
        Self { id, touches: 0 }
    }

    pub fn id(&self) -> i64 {
        self.id
    }

    pub fn touch(&mut self) -> i64 {
        self.touches += 1;
        self.touches
    }

    /// Used to observe how a Rust panic inside a method surfaces in PHP.
    pub fn panic_now(&self) -> i64 {
        panic!("spike panic in Handle#{}", self.id)
    }
}

impl Drop for Handle {
    fn drop(&mut self) {
        DROPS.fetch_add(1, Ordering::SeqCst);
        if let Ok(mut log) = DROP_LOG.lock() {
            log.push(self.id);
        }
        // Visible even when the request bails out before PHP can read the counter.
        if std::env::var_os("SPIKE_TRACE").is_some() {
            eprintln!("[spike] drop Handle#{}", self.id);
        }
    }
}

#[php_function]
#[php(name = "Spike\\drop_count")]
pub fn drop_count() -> i64 {
    DROPS.load(Ordering::SeqCst) as i64
}

#[php_function]
#[php(name = "Spike\\drop_log")]
pub fn drop_log() -> Vec<i64> {
    DROP_LOG.lock().map(|l| l.clone()).unwrap_or_default()
}

#[php_module]
pub fn get_module(module: ModuleBuilder) -> ModuleBuilder {
    module
        .class::<Handle>()
        .function(wrap_function!(drop_count))
        .function(wrap_function!(drop_log))
}
