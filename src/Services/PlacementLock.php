<?php

declare(strict_types=1);

namespace PelicanProvisioner\Services;

use App\Models\Server;
use Closure;

/**
 * One lock for all users around picking a node and a port. The user lock does not stop two users from picking the same free port or the same last room on a node, and the servers table has no unique port.
 *
 * It is always taken after the user lock. A create gives it back as soon as the server row is saved, before the node is called, so a slow node does not hold up everyone else. Webhooks for a new server are sent before that when the queue runs synchronously, so a slow one does.
 */
final class PlacementLock
{
    private const string NAME = 'pp_placement';

    /** @var (Closure(): void)|null */
    private ?Closure $release = null;

    /** The server that the running create has saved. Its cleanup needs the id, because the panel's creation service throws without naming the server. */
    public ?int $savedServerId = null;

    /** The new server, as long as the node may have it. */
    public ?Server $serverOnNode = null;

    public function __construct(private readonly NamedLock $lock) {}

    public function run(callable $callback): mixed
    {
        $this->savedServerId = null;
        $this->serverOnNode = null;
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
