<?php
// Baseline (B): a pure-PHP ownership implementation with the same runtime
// checks as the native extension (design §4, §5, §10.1 "B"). Benchmark-only;
// not part of the Composer package.
//
// Guarantees mirrored from ownership-core / ownership-php:
// - fromArray validates a list<int> (keys 0..n-1 in order, every element a real
//   int, no coercion) and copies element by element, which also drops PHP
//   references, so the payload is isolated from the input array.
// - 1,000,000 element capacity limit (fromArray / push / append).
// - move() invalidates the old owner and all of its PHP aliases.
// - Many read leases XOR one write lease; move while borrowed is refused.
// - Leases hold only a WeakReference to the state, so destroying the owner
//   makes outstanding leases fail with OwnerDropped (fail-closed).
// - release() is idempotent; a lease destroyed without release() releases.
// - Released-lease, owner-dropped and borrow-kind checks run on every op,
//   in the design §6.3 precedence order.
// - Bounds checks on get/set, empty pop, checked sum (int overflow refused).
// - No clone, no serialize/unserialize, no dynamic properties.
//
// Not mirrored (PHP cannot express it without native code):
// - the payload is a PHP array, so it is visible to memory_limit and uses
//   16 bytes/element in a packed array instead of 8;
// - lease constructors are public (PHP has no package-private visibility), so
//   code that can name State could forge a lease; Reflection can also reach
//   private state. The extension refuses both. Neither affects timing.
// - borrow() does not deep-copy the payload. The blog-post approach the design
//   cites copies recursively to cut PHP references; for a validated list<int>
//   there are no references to cut, so this baseline skips that copy and is
//   the *cheapest* honest pure-PHP variant, not a copy-heavy one.
declare(strict_types=1);

namespace Bench\Pure;

class OwnershipException extends \RuntimeException {}
final class MovedValueException extends OwnershipException {}
final class BorrowConflictException extends OwnershipException {}
final class ReleasedLeaseException extends OwnershipException {}
final class OwnerDroppedException extends OwnershipException {}
final class InvalidArrayException extends OwnershipException {}
final class OutOfBoundsException extends OwnershipException {}
final class OverflowException extends OwnershipException {}
final class LimitExceededException extends OwnershipException {}

const LIMIT = 1_000_000;

trait NoCopy
{
    public function __clone() { throw new \Error('cannot clone ' . static::class); }
    public function __serialize(): array { throw new \Exception('Serialization of ' . static::class . ' is not allowed'); }
    public function __unserialize(array $d): void { throw new \Exception('Unserialization of ' . static::class . ' is not allowed'); }
    public function __set(string $n, mixed $v): void { throw new \Error('cannot create dynamic property'); }
}

/** @internal shared payload + borrow state; owned (strongly) only by one owner. */
final class State
{
    /** @var list<int> */
    public array $data;
    public int $readers = 0;
    public bool $writer = false;

    public function __construct(array $data) { $this->data = $data; }
}

final class OwnedVec
{
    use NoCopy;

    private ?State $state;

    private function __construct(State $s) { $this->state = $s; }

    /** @param list<int> $values */
    public static function fromArray(array $values): self
    {
        $n = \count($values);
        if ($n > LIMIT) {
            throw new LimitExceededException("capacity limit exceeded: $n > " . LIMIT);
        }
        $copy = [];
        $i = 0;
        foreach ($values as $k => $v) {
            if ($k !== $i) {
                throw new InvalidArrayException("not a list: unexpected key at position $i");
            }
            if (!\is_int($v)) {
                throw new InvalidArrayException("element $i is not an int");
            }
            $copy[] = $v;
            ++$i;
        }
        return new self(new State($copy));
    }

    private function live(): State
    {
        return $this->state ?? throw new MovedValueException('value has been moved');
    }

    public function isMoved(): bool { return $this->state === null; }

    public function move(): self
    {
        $s = $this->live();
        if ($s->readers > 0 || $s->writer) {
            throw new BorrowConflictException('cannot move while borrowed');
        }
        $this->state = null;
        return new self($s);
    }

    public function borrow(): ReadLease
    {
        $s = $this->live();
        if ($s->writer) {
            throw new BorrowConflictException('already mutably borrowed');
        }
        ++$s->readers;
        return new ReadLease($s);
    }

    public function borrowMut(): WriteLease
    {
        $s = $this->live();
        if ($s->writer || $s->readers > 0) {
            throw new BorrowConflictException('already borrowed');
        }
        $s->writer = true;
        return new WriteLease($s);
    }
}

abstract class Lease
{
    use NoCopy;

    protected ?\WeakReference $ref;
    protected bool $released = false;

    public function __construct(State $s) { $this->ref = \WeakReference::create($s); }

    /** ReleasedLease, then OwnerDropped (design §6.3 precedence). */
    protected function state(): State
    {
        if ($this->released) {
            throw new ReleasedLeaseException('lease has been released');
        }
        return $this->ref->get() ?? throw new OwnerDroppedException('owner has been dropped');
    }

    abstract protected function unborrow(State $s): void;

    public function release(): void
    {
        if ($this->released) {
            return;
        }
        $this->released = true;
        $s = $this->ref->get();
        $this->ref = null;
        if ($s !== null) {
            $this->unborrow($s);
        }
    }

    public function __destruct() { $this->release(); }

    public function count(): int { return \count($this->state()->data); }

    public function get(int $index): int
    {
        $s = $this->state();
        if ($index < 0 || $index >= \count($s->data)) {
            throw new OutOfBoundsException("index $index out of bounds");
        }
        return $s->data[$index];
    }

    public function sum(): int
    {
        // int + int that overflows yields float, and float stays float, so the
        // result is an int iff no intermediate step overflowed (checked sum).
        $r = \array_sum($this->state()->data);
        if (!\is_int($r)) {
            throw new OverflowException('sum overflows int');
        }
        return $r;
    }

    /** @return list<int> O(1) copy-on-write snapshot; isolated by value semantics. */
    public function toArray(): array { return $this->state()->data; }
}

final class ReadLease extends Lease
{
    protected function unborrow(State $s): void { --$s->readers; }
}

final class WriteLease extends Lease
{
    protected function unborrow(State $s): void { $s->writer = false; }

    public function set(int $index, int $value): void
    {
        $s = $this->state();
        if ($index < 0 || $index >= \count($s->data)) {
            throw new OutOfBoundsException("index $index out of bounds");
        }
        $s->data[$index] = $value;
    }

    public function push(int $value): void
    {
        $s = $this->state();
        if (\count($s->data) >= LIMIT) {
            throw new LimitExceededException('capacity limit exceeded');
        }
        $s->data[] = $value;
    }

    public function pop(): int
    {
        $s = $this->state();
        if ($s->data === []) {
            throw new OutOfBoundsException('pop on empty vec');
        }
        return \array_pop($s->data);
    }
}
