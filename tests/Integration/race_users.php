<?php

declare(strict_types=1);

// One of several parallel changes, each by a different user.

require __DIR__.'/bootstrap.php';

use App\Models\Egg;
use App\Models\Server;

[, $start, $number, $scenario] = $argv;

$user = as_user('racer'.$number);
$egg = (int) Egg::query()->where('name', 'Audit Allowed')->value('id');
config()->set('pelican-provisioner.allowed_eggs', (string) $egg);

if ($scenario === 'ports') {
    config()->set('pelican-provisioner.deployment_ports', '25565-25568');
}

$server = Server::query()->where('owner_id', $user->id)->first();
$action = match ($scenario) {
    'ports' => fn () => create_server('race', $egg),
    'room' => fn () => create_server('race', $egg, memory: 1024),
    'resize' => fn () => resize($server, 10, 1024, 64),
};

usleep(max(0, ((int) $start - (int) (microtime(true) * 1000)) * 1000));

// On a slow machine the short wait for the lock can run out. The plugin then asks the user to try again, so do that.
$tries = 0;

do {
    $outcome = outcome($action);
} while ($outcome === 'busy' && ++$tries < 8);

echo '  user '.$number.': '.$outcome."\n";
