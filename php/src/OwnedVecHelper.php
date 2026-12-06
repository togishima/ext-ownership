<?php

declare(strict_types=1);

namespace Ownership;

/**
 * Scoped borrow helpers (design §4.4): acquire a lease, call $fn with it,
 * release in `finally`.
 *
 * - Exceptions thrown by $fn propagate unchanged; the lease is released first.
 * - Writes made through a write lease before an exception are kept (no rollback).
 * - A lease that escapes $fn (returned, captured, stored) is released when the
 *   helper returns, so any later use throws ReleasedLeaseException.
 * - Generators returned by $fn run after the scope ends; that deferred code
 *   sees a released lease. This is not a supported pattern.
 * - A Fiber suspended inside $fn keeps the lease until it is resumed and $fn
 *   returns (or the Fiber is destroyed).
 */
final class OwnedVecHelper
{
    private function __construct()
    {
    }

    /**
     * @template T
     * @param callable(VecReadLease): T $fn
     * @return T
     */
    public static function withRead(OwnedVec $vec, callable $fn): mixed
    {
        $lease = $vec->borrow();
        try {
            return $fn($lease);
        } finally {
            $lease->release();
        }
    }

    /**
     * @template T
     * @param callable(VecWriteLease): T $fn
     * @return T
     */
    public static function withWrite(OwnedVec $vec, callable $fn): mixed
    {
        $lease = $vec->borrowMut();
        try {
            return $fn($lease);
        } finally {
            $lease->release();
        }
    }
}
