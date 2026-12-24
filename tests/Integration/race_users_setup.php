<?php

declare(strict_types=1);

// Eight users with a quota each, for the parallel changes in race_users.php.

require __DIR__.'/bootstrap.php';

use App\Models\Egg;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use PelicanProvisioner\Models\ResourceQuota;

reset_state();

foreach (range(1, 8) as $number) {
    $username = 'racer'.$number;

    if (!User::query()->where('username', $username)->exists()) {
        Artisan::call('p:user:make', [
            '--email' => $username.'@integration.test',
            '--username' => $username,
            '--password' => Str::random(32),
            '--admin' => 0,
        ]);
    }

    $user = as_user($username);
    ResourceQuota::query()->updateOrCreate(['user_id' => $user->id], ['cpu' => 200, 'memory' => 2048, 'disk' => 10240, 'server_limit' => 3]);

    if ($argv[1] === 'resize') {
        $egg = (int) Egg::query()->where('name', 'Audit Allowed')->value('id');
        config()->set('pelican-provisioner.allowed_eggs', (string) $egg);
        mark_installed(create_server('mine', $egg, memory: 256));
    }
}

clear_rate_limits();

echo match ($argv[1]) {
    'ports' => 'Eight users create at once, with four free ports in the list...',
    'room' => 'Eight users create 1024 MB at once, on a node with 4096 MB...',
    'resize' => 'Eight users with 256 MB grow to 1024 MB at once, on a node with 4096 MB...',
}."\n";
