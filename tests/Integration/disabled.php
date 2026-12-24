<?php

declare(strict_types=1);

// run.sh caches the panel's components, disables the plugin, and runs this with APP_RUNNING_IN_CONSOLE=false, so the cache is used as in a web request.

require __DIR__.'/bootstrap.php';

use App\Models\Allocation;
use App\Models\Egg;
use App\Models\Server;
use App\Services\Servers\ServerCreationService;
use Filament\Facades\Filament;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use PelicanProvisioner\Filament\Admin\Resources\QuotaBans\QuotaBanResource;
use PelicanProvisioner\Filament\Admin\Resources\ResourceQuotas\ResourceQuotaResource;
use PelicanProvisioner\Filament\App\Pages\CreateServerPage;
use PelicanProvisioner\Filament\App\Widgets\QuotaOverview;
use PelicanProvisioner\Filament\Server\Pages\ServerResourcePage;

$egg = (int) Egg::query()->where('name', 'Audit Allowed')->value('id');

section('Disabled while the panel has cached its components');

reset_state(['allowed_eggs' => (string) $egg, 'can_users_delete_servers' => 'true']);
check('the cache still registers the pages', in_array(CreateServerPage::class, Filament::getPanel('app')->getPages(), true), true);

$allocation = Allocation::query()->whereRelation('node', 'name', 'Public Tagged')->firstOrFail();
$server = mark_installed(app(ServerCreationService::class)->handle([
    'name' => 'disabled',
    'owner_id' => user()?->id,
    'egg_id' => $egg,
    'node_id' => $allocation->node_id,
    'allocation_id' => $allocation->id,
    'cpu' => 10,
    'memory' => 64,
    'disk' => 64,
    'swap' => 0,
    'io' => 500,
    'environment' => ['SERVER_JAR' => 'server.jar', 'BUILD_NUM' => '1', 'LOCKED_PATH' => '/defaults', 'HIDDEN_TOKEN' => 'hidden'],
    'skip_scripts' => false,
    'start_on_completion' => false,
    'oom_killer' => false,
    'database_limit' => 0,
    'allocation_limit' => 0,
    'backup_limit' => 0,
]));

$open = function (string $username, string $path): int {
    as_user($username);

    return app(Kernel::class)->handle(Request::create('http://panel'.$path))->getStatusCode();
};
// The list asks the node for the server's state. Panel rc.2 cannot read the empty answer of the stand-in, but it can read a refusal.
node_answers(404);
check('the server list opens', $open('alice', '/'), 200);
node_answers(204);
check('the create page is closed', $open('alice', '/create-server'), 403);

as_user('alice');
Filament::setCurrentPanel(Filament::getPanel('server'));
Filament::setTenant($server);
check('so is the resize page', ServerResourcePage::canAccess(), false);
check('and the quota widget', QuotaOverview::canView(), false);
check('creating is refused', outcome(fn () => create_server('disabled2', $egg)), 'forbidden');
check('resizing is refused', outcome(fn () => resize($server, 20, 64, 64)), 'http 403');
check('deleting is refused', outcome(fn () => provisioner()->delete(Server::query()->findOrFail($server->id))), 'http 403');
check('the server is unchanged', Server::query()->pluck('cpu', 'name')->all(), ['disabled' => 10]);

as_user('admin');
check('a root admin cannot open quotas and bans', [ResourceQuotaResource::canAccess(), QuotaBanResource::canAccess()], [false, false]);

reset_state();

finish();
