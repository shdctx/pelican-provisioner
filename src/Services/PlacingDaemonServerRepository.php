<?php

declare(strict_types=1);

namespace PelicanProvisioner\Services;

use App\Repositories\Daemon\DaemonServerRepository;

/**
 * The panel saves a new server, commits, and then calls the node, all in one method. This call is the first point where the port and the size are visible to other requests, so the placement lock is given back here.
 *
 * $more accepts any parameter a later panel adds to create(). PHP refuses to load an override with fewer parameters than its parent, which is how panel rc.4 crashed this plugin.
 */
final class PlacingDaemonServerRepository extends DaemonServerRepository
{
    public function __construct(private readonly PlacementLock $placement) {}

    public function create(bool $startOnCompletion = true, mixed ...$more): void
    {
        $this->placement->savedServerId = $this->server?->id;
        $this->placement->release();

        parent::create($startOnCompletion, ...$more);
    }
}
