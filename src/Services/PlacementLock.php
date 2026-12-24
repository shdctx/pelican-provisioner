<?php

declare(strict_types=1);

namespace PelicanProvisioner\Services;

use Closure;

/**
 * One lock for all users around picking a node and a port. The user lock does not stop two users from picking the same free port or the same last room on a node, and the servers table has no unique port.
 *
 * It is always taken after the user lock. A create gives it back as soon as the server row is saved, before the node is called, so a slow node does not hold up everyone else.
 */
final class PlacementLock
{
    private const string NAME = 'pp_placement';

    /** @var (Closure(): void)|null */
    private ?Closure $release = null;

    public function __construct(private readonly NamedLock $lock) {}

    public function run(callable $callback): mixed
    {
        $this->release = $this->lock->acquire(self::NAME);

        try {
            return $callback();
        } finally {
            $this->release();
        }
    }

    /** Does nothing when the lock is not held. */
    public function release(): void
    {
        $release = $this->release;
        $this->release = null;

        if ($release !== null) {
            $release();
        }
    }
}
