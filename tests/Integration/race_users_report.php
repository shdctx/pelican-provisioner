<?php

declare(strict_types=1);

require __DIR__.'/bootstrap.php';

use App\Models\Server;

$servers = Server::query()->with('allocation')->get();
$owning = $servers->filter(fn (Server $server): bool => $server->allocation?->server_id === $server->id)->count();
$memory = (int) Server::query()->sum('memory');

// Resizing starts from eight servers of 256 MB, so 2048 MB are free and two of them can grow by 768 MB.
[$expectedServers, $expectedMemory] = match ($argv[1]) {
    'ports' => [4, 4 * 64],
    'room' => [4, 4 * 1024],
    'resize' => [8, 2 * 1024 + 6 * 256],
};

check('as many servers as fit exist', $servers->count(), $expectedServers);
check('every server owns its port', $owning, $expectedServers);
check('the node is not overfilled', $memory, $expectedMemory);

reset_state();

if ($GLOBALS['failed'] > 0) {
    finish();
}
