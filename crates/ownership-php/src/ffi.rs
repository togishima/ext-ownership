//! The only module that inspects raw zvals or touches Zend globals
//! (design §6.2: "keep direct Zend API access in a minimal adapter module").
//!
//! - [`find_class`]: class lookup in `CG(class_table)`, used at MINIT to find
//!   `LogicException` / SPL exception classes (absent from `ce::*`) and at
//!   request time to find the extension's own and SPL exception classes.
//! - [`list_of_ints`]: validates a PHP array as `list<int>` by inspecting the
//!   raw zval type of every element (design §4.5), without dereferencing or
//!   coercing anything.
//!
//! Neither function calls back into PHP userland or allocates Zend memory, so
//! no bailout can happen inside them and no core borrow is held while they run.

use ext_php_rs::ffi::{ext_php_rs_compiler_globals, zend_hash_str_find_ptr_lc};
use ext_php_rs::flags::DataType;
use ext_php_rs::types::{ArrayKey, ZendHashTable};
use ext_php_rs::zend::ClassEntry;
use ownership_core::MAX_ELEMENTS;

/// Looks a class up by name (case-insensitive) in `CG(class_table)`.
///
/// Usable both in MINIT, where `EG(class_table)` and therefore
/// `ClassEntry::try_find` are not available yet, and at request time, where
/// `CG(class_table)` is the same table as `EG(class_table)` (NTS). Never
/// triggers autoloading and never allocates. Callers must not cache the
/// result: class entries do not survive a module restart.
pub fn find_class(name: &str) -> Option<&'static ClassEntry> {
    // SAFETY: the compiler globals are a static in the engine and live for the
    // whole process; ext-php-rs reads `class_table` the same way during MINIT
    // (`ensure_class_name_free`).
    let table = unsafe { ext_php_rs_compiler_globals().as_ref() }
        .map(|cg| cg.class_table)
        .filter(|t| !t.is_null())?;
    // SAFETY: `table` is the engine's live class table and `name` is valid for
    // `name.len()` bytes; the lookup lowercases a copy.
    let ce = unsafe { zend_hash_str_find_ptr_lc(table, name.as_ptr().cast(), name.len()) };
    // SAFETY: class-table entries are `zend_class_entry *` that live until
    // MSHUTDOWN.
    unsafe { ce.cast::<ClassEntry>().as_ref() }
}

/// Why a PHP array was rejected by [`list_of_ints`]. Rendered into the
/// message of `\InvalidArgumentException`.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum InvalidArray {
    /// Key at `position` is not the integer `position`.
    NotAList { position: usize, key: String },
    /// Element at `index` has a disallowed raw zval type.
    Element { index: usize, kind: &'static str },
}

impl std::fmt::Display for InvalidArray {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        match self {
            Self::NotAList { position, key } => write!(
                f,
                "array is not a list: expected key {position} at position {position}, found {key}"
            ),
            Self::Element { index, kind } => write!(
                f,
                "element at index {index} is {kind}; only int elements are allowed"
            ),
        }
    }
}

/// Outcome of validating a PHP array.
pub enum ListError {
    /// More than [`MAX_ELEMENTS`] elements (checked first, in O(1)).
    TooLong(usize),
    Invalid(InvalidArray),
    /// The Rust allocation for the copy failed.
    Alloc(usize),
}

fn kind_name(t: DataType) -> &'static str {
    match t {
        DataType::Reference => "a reference",
        DataType::Double => "a float",
        DataType::String => "a string",
        DataType::True | DataType::False | DataType::Bool => "a bool",
        DataType::Null => "null",
        DataType::Undef => "undefined",
        DataType::Array => "an array",
        DataType::Object(_) => "an object",
        DataType::Resource => "a resource",
        DataType::Indirect => "an indirect slot",
        _ => "a non-int value",
    }
}

/// Copies `ht` into a `Vec<i64>` if and only if it is a `list<int>`:
/// keys are exactly `0..n-1` in iteration order and every element's raw zval
/// type is `IS_LONG`. References (even to ints), floats (even integral),
/// numeric strings, bools, null, arrays, objects and resources are rejected.
/// Nothing is coerced and no reference is followed.
///
/// The length limit is checked before anything is read. The returned `Vec`
/// is the only allocation; on error it is dropped before returning.
pub fn list_of_ints(ht: &ZendHashTable) -> Result<Vec<i64>, ListError> {
    let len = ht.len();
    if len > MAX_ELEMENTS {
        return Err(ListError::TooLong(len));
    }
    let mut out = Vec::new();
    out.try_reserve_exact(len)
        .map_err(|_| ListError::Alloc(len))?;
    for (position, (key, zv)) in ht.iter().enumerate() {
        let ok_key = matches!(key, ArrayKey::Long(k) if usize::try_from(k) == Ok(position));
        if !ok_key {
            let key = match key {
                ArrayKey::Long(k) => format!("int key {k}"),
                other => format!("string key {:?}", other.to_string()),
            };
            return Err(ListError::Invalid(InvalidArray::NotAList { position, key }));
        }
        // Raw type, before any dereference: `long()` alone would follow an
        // IS_REFERENCE, which v0 rejects (design §4.5).
        if !zv.is_long() {
            return Err(ListError::Invalid(InvalidArray::Element {
                index: position,
                kind: kind_name(zv.get_type()),
            }));
        }
        match zv.long() {
            Some(v) => out.push(v),
            None => {
                return Err(ListError::Invalid(InvalidArray::Element {
                    index: position,
                    kind: "unreadable",
                }));
            }
        }
    }
    // `iter()` stops early on a non-existent key; a short read is not a list.
    if out.len() != len {
        return Err(ListError::Invalid(InvalidArray::NotAList {
            position: out.len(),
            key: "end of array".into(),
        }));
    }
    Ok(out)
}
