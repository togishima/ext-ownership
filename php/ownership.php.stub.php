<?php

/**
 * IDE / static-analysis stubs for the `ownership` PHP extension (P2).
 *
 * Hand-written. tests/php/01_load_api.php checks that every class, method,
 * parameter, return type, flag and parent declared here matches what the
 * built extension reports through Reflection, and the other way round.
 *
 * Never include this file at runtime: the classes are provided by the
 * extension. Method bodies are empty placeholders.
 *
 * Common to OwnedVec, VecReadLease and VecWriteLease:
 * - final; the constructor is private AND always throws \Error;
 * - `clone` throws \Error; serialize()/unserialize() throw \Exception;
 * - dynamic properties throw \Error; there are no declared properties, so
 *   var_dump/print_r/get_object_vars/(array)/json_encode show nothing;
 * - `==` between two distinct handles of the same class is TRUE regardless of
 *   payload or state. It is not an ownership/equality API; use `===`.
 * - Integer parameters never coerce: passing "1", 1.0, true or null throws
 *   \TypeError even without strict_types (ext-php-rs argument parsing).
 *
 * @phpcs:disable
 */

namespace Ownership;

/**
 * Unique owner of a native list<int> payload (max 1,000,000 elements).
 *
 * `$b = $a` is an ordinary PHP alias of the same owner object, not a move.
 * `move()` invalidates this object and every alias of it.
 */
final class OwnedVec
{
    /** @throws \Error always */
    private function __construct() {}

    /**
     * Copies a list of raw ints. Keys must be exactly 0..n-1 in order. Every
     * element must be an int: floats (even 1.0), numeric strings, bools, null,
     * arrays, objects and references are rejected. On failure no owner exists.
     *
     * @param list<int> $values
     * @throws LimitExceededException more than 1,000,000 elements
     * @throws \InvalidArgumentException not a list<int>
     */
    public static function fromArray(array $values): OwnedVec {}

    /**
     * Moves the payload (O(1), no copy) into a new owner. This owner and all
     * its aliases become moved.
     *
     * @throws MovedValueException
     * @throws BorrowConflictException while any lease is active
     */
    public function move(): OwnedVec {}

    /** The only method that works on a moved owner. */
    public function isMoved(): bool {}

    /**
     * @throws MovedValueException
     * @throws BorrowConflictException while a write lease is active
     * @throws \OverflowException borrow counter overflow
     */
    public function borrow(): VecReadLease {}

    /**
     * @throws MovedValueException
     * @throws BorrowConflictException while any lease is active
     */
    public function borrowMut(): VecWriteLease {}

    /**
     * Reads through a temporary shared borrow.
     * @throws MovedValueException
     * @throws BorrowConflictException while a write lease is active
     */
    public function count(): int {}

    /**
     * @throws MovedValueException
     * @throws BorrowConflictException while a write lease is active
     * @throws \OutOfBoundsException
     */
    public function get(int $index): int {}

    /**
     * Checked sum.
     * @throws MovedValueException
     * @throws BorrowConflictException while a write lease is active
     * @throws \OverflowException
     */
    public function sum(): int {}
}

/**
 * Shared read access. Any number may coexist; none while a write lease is
 * active. Operations throw ReleasedLeaseException after release(), and
 * OwnerDroppedException once the owner object has been destroyed.
 */
final class VecReadLease
{
    /** @throws \Error always */
    private function __construct() {}

    public function count(): int {}

    /** @throws \OutOfBoundsException */
    public function get(int $index): int {}

    /** @throws \OverflowException */
    public function sum(): int {}

    /**
     * New PHP array, O(n). Not a live view.
     * @return list<int>
     */
    public function toArray(): array {}

    /** Idempotent; never throws for released or owner-dropped leases. */
    public function release(): void {}
}

/**
 * Exclusive read-write access. At most one, and only while no read lease is
 * active. Same lifecycle errors as VecReadLease.
 */
final class VecWriteLease
{
    /** @throws \Error always */
    private function __construct() {}

    public function count(): int {}

    /** @throws \OutOfBoundsException */
    public function get(int $index): int {}

    /** @throws \OverflowException */
    public function sum(): int {}

    /** @return list<int> */
    public function toArray(): array {}

    /** @throws \OutOfBoundsException */
    public function set(int $index, int $value): void {}

    /** @throws LimitExceededException */
    public function push(int $value): void {}

    /**
     * Validates the whole input before changing anything; on any failure the
     * payload is unchanged.
     *
     * @param list<int> $values
     * @throws \InvalidArgumentException
     * @throws LimitExceededException
     */
    public function append(array $values): void {}

    /** @throws \OutOfBoundsException when empty */
    public function pop(): int {}

    /** Idempotent; never throws for released or owner-dropped leases. */
    public function release(): void {}
}

/** Base class of the Ownership-specific exceptions thrown by the extension. */
class OwnershipException extends \LogicException {}

/** Operation on a moved owner. */
class MovedValueException extends OwnershipException {}

/** Read/write conflict, or move while borrowed. */
class BorrowConflictException extends OwnershipException {}

/** Operation on a released lease. */
class ReleasedLeaseException extends OwnershipException {}

/** Operation on an unreleased lease whose owner was destroyed. */
class OwnerDroppedException extends OwnershipException {}

/** More than 1,000,000 elements, or the native allocation failed. */
class LimitExceededException extends OwnershipException {}

/** Internal inconsistency detected; the operation was refused (fail-closed). */
class InternalStateException extends OwnershipException {}
