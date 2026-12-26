<?php

declare(strict_types=1);

require __DIR__.'/bootstrap.php';

use App\Enums\ServerState;
use App\Filament\Admin\Resources\Plugins\Pages\ListPlugins;
use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Filament\Admin\Resources\Users\Pages\ViewUser;
use App\Filament\App\Resources\Servers\Pages\ListServers;
use App\Models\ActivityLog;
use App\Models\Allocation;
use App\Models\Database;
use App\Models\Egg;
use App\Models\EggVariable;
use App\Models\Node;
use App\Models\NodeRole;
use App\Models\Plugin;
use App\Models\Role;
use App\Models\Server;
use App\Models\ServerTransfer;
use App\Models\Subuser;
use App\Models\User;
use App\Services\Databases\DatabaseManagementService;
use App\Services\Users\UserCreationService;
use Dotenv\Dotenv;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Filament\Pages\Page;
use Filament\Panel;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PelicanProvisioner\Domain\ProvisioningException;
use PelicanProvisioner\Domain\QuotaResource;
use PelicanProvisioner\Domain\QuotaViolationException;
use PelicanProvisioner\Domain\ResourceAmounts;
use PelicanProvisioner\Domain\SettingsSanitizer;
use PelicanProvisioner\Filament\Admin\AdminAudience;
use PelicanProvisioner\Filament\Admin\Resources\QuotaBans\Pages\ManageQuotaBans;
use PelicanProvisioner\Filament\Admin\Resources\QuotaBans\QuotaBanResource;
use PelicanProvisioner\Filament\Admin\Resources\ResourceQuotas\Pages\ManageResourceQuotas;
use PelicanProvisioner\Filament\Admin\Resources\ResourceQuotas\ResourceQuotaResource;
use PelicanProvisioner\Filament\Admin\Resources\Users\RelationManagers\ResourceQuotaRelationManager;
use PelicanProvisioner\Filament\App\Pages\CreateServerPage;
use PelicanProvisioner\Filament\App\Widgets\QuotaOverview;
use PelicanProvisioner\Filament\Components\Actions\CreateServerAction;
use PelicanProvisioner\Filament\Server\Pages\ServerResourcePage;
use PelicanProvisioner\Models\QuotaBan;
use PelicanProvisioner\Models\ResourceQuota;
use PelicanProvisioner\PelicanProvisionerPlugin;
use PelicanProvisioner\Services\NamedLock;
use PelicanProvisioner\Services\QuotaAccess;
use PelicanProvisioner\Services\UsageQuery;
use PelicanProvisioner\Services\UserLock;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Process\Process;

$eggs = Egg::query()->pluck('id', 'name');
$allowedEgg = (int) $eggs['Audit Allowed'];
$optionalEgg = (int) $eggs['Audit Optional'];
$bigNumberEgg = (int) $eggs['Audit Big Number'];
$forbiddenEgg = (int) $eggs['Audit Forbidden'];
$unusualEgg = (int) $eggs['Audit Unusual Names'];
$toggleEgg = (int) $eggs['Audit Toggles'];
$usableEggs = implode(',', [$allowedEgg, $optionalEgg, $bigNumberEgg]);

$alice = User::query()->where('username', 'alice')->firstOrFail();
$bob = User::query()->where('username', 'bob')->firstOrFail();
$admin = User::query()->where('username', 'admin')->firstOrFail();

section('Creating: settings');

reset_state();
check('no egg is available until one is allowed', outcome(fn () => create_server('a', $allowedEgg)), 'egg_not_allowed');

reset_state(['allowed_eggs' => (string) $allowedEgg]);
$server = Server::query()->findOrFail(create_server('b', $allowedEgg)->id);
check('an empty port list still gives the server an allocation', $server->allocation_id !== null, true);
check('the allocation is on the chosen node', $server->allocation?->node_id, $server->node_id);
check('the allocation is assigned to the server', $server->allocation?->server_id, $server->id);
check('only a public node with the tag is used', $server->node->name, 'Public Tagged');
check('feature limits default to none', [$server->database_limit, $server->allocation_limit, $server->backup_limit], [0, 0, 0]);
check('locked and hidden variables keep their defaults', stored_environment($server), [
    'BUILD_NUM' => '1',
    'HIDDEN_TOKEN' => 'hidden-default-secret',
    'LOCKED_PATH' => '/defaults',
    'SERVER_JAR' => 'server.jar',
]);
check('an egg outside the list is refused', outcome(fn () => create_server('c', $forbiddenEgg)), 'egg_not_allowed');

reset_state(['allowed_eggs' => (string) $allowedEgg, 'allocation_limit' => '1']);
$server = Server::query()->findOrFail(create_server('b2', $allowedEgg)->id);
// The panel's own condition for offering another port.
$canAddPort = fn (): bool => $server->allocations()->count() < $server->allocation_limit;
check('one extra allocation leaves room for one more port', $canAddPort(), true);
Allocation::query()->where('node_id', $server->node_id)->whereNull('server_id')->firstOrFail()->update(['server_id' => $server->id]);
check('and for no second one', $canAddPort(), false);

reset_state(['allowed_eggs' => (string) $allowedEgg, 'allocation_limit' => '4294967295']);
check('the largest value still fits the column', Server::query()->findOrFail(create_server('b3', $allowedEgg)->id)->allocation_limit, ResourceAmounts::ABSOLUTE_MAX);

reset_state(['allowed_eggs' => (string) $allowedEgg, 'database_limit' => '2', 'backup_limit' => '3']);
$server = Server::query()->findOrFail(create_server('b4', $allowedEgg)->id);
check('the database and backup limits reach the server', [$server->database_limit, $server->backup_limit], [2, 3]);
check('and it gets no swap, which no quota counts', [$server->swap, (bool) $server->oom_killer], [0, false]);

// The column and the plugin that the panel's subdomains plugin would bring.
Schema::table('servers', fn (Blueprint $table) => $table->unsignedInteger('subdomain_limit')->default(0));
Plugin::query()->insert(['id' => 'subdomains', 'name' => 'Subdomains', 'status' => 'enabled']);
reset_state(['allowed_eggs' => (string) $allowedEgg, 'subdomain_limit' => '4']);
create_server('b5', $allowedEgg);
check('the subdomain limit reaches the server', (int) Server::query()->where('name', 'b5')->value('subdomain_limit'), 4);
Plugin::query()->whereKey('subdomains')->delete();
Schema::table('servers', fn (Blueprint $table) => $table->dropColumn('subdomain_limit'));

reset_state(['allow_all_eggs' => 'true']);
check('allowing every egg is an explicit switch', outcome(fn () => create_server('d', $forbiddenEgg)), 'allowed');

reset_state(['allowed_eggs' => (string) $allowedEgg, 'deployment_ports' => '25570']);
check('the port list limits the allocation', Server::query()->findOrFail(create_server('e', $allowedEgg)->id)->allocation?->port, 25570);

reset_state(['allowed_eggs' => (string) $allowedEgg, 'deployment_ports' => '30000-30010']);
check('no free port in the list refuses the server', outcome(fn () => create_server('f', $allowedEgg)), 'no_viable_allocation_found');
check('and leaves nothing behind', Server::query()->count(), 0);

foreach (['abc', null, ',,'] as $corrupt) {
    reset_state(['allowed_eggs' => $corrupt]);
    check('a corrupt egg list turns creation off: '.var_export($corrupt, true), outcome(fn () => create_server('g', $allowedEgg)), 'invalid_settings');
}

section('Creating: values the form submits');

reset_state(['allowed_eggs' => $usableEggs]);
$server = create_server('h', $allowedEgg, rows: [['env_variable' => 'BUILD_NUM', 'variable_value' => 5.0]]);
check('a float from a number field is stored as written', stored_environment($server)['BUILD_NUM'], '5');

reset_state(['allowed_eggs' => $usableEggs]);
$server = create_server('i', $optionalEgg, rows: [['env_variable' => 'OPTIONAL_FLAG', 'variable_value' => null]]);
check('a blank optional field is stored empty', stored_environment($server)['OPTIONAL_FLAG'], '');
$hidden = EggVariable::query()->where('egg_id', $allowedEgg)->where('env_variable', 'HIDDEN_TOKEN');
$hidden->clone()->update(['user_editable' => true]);
$server = create_server('i2', $allowedEgg, rows: [
    ['env_variable' => 'LOCKED_PATH', 'variable_value' => '/mine'],
    ['env_variable' => 'HIDDEN_TOKEN', 'variable_value' => 'mine'],
]);
check('a value for a locked or a hidden variable is ignored', Arr::only(stored_environment($server), ['HIDDEN_TOKEN', 'LOCKED_PATH']), ['HIDDEN_TOKEN' => 'hidden-default-secret', 'LOCKED_PATH' => '/defaults']);
$hidden->clone()->update(['user_editable' => false]);
$hidden->clone()->update(['default_value' => '']);
Filament::setCurrentPanel(Filament::getPanel('app'));
$createThroughForm = fn () => Livewire::actingAs($alice)->test(CreateServerPage::class)
    ->set('data.name', 'hidden')
    ->set('data.egg_id', $allowedEgg)
    ->set('data.cpu', 10)
    ->set('data.memory', 64)
    ->set('data.disk', 64)
    ->call('save');
check('a hidden required variable without a default is not blamed on the user', notified($createThroughForm), ['This egg needs a startup value that you cannot set. Ask an administrator.']);
$hidden->clone()->update(['default_value' => 'hidden-default-secret', 'rules' => json_encode(['required', 'integer'])]);
check('nor one with an invalid default', outcome(fn () => create_server('j2', $allowedEgg)), 'invalid_fixed_variables');
$hidden->clone()->update(['rules' => json_encode(['required', 'string'])]);
$panelLog = fn (): string => implode('', array_map(fn (string $file): string => (string) file_get_contents($file), glob('/var/www/html/storage/logs/*.log') ?: []));
$logs = $panelLog();
check('the panel log names the variable', substr_count($logs, 'variables the user cannot change: HIDDEN_TOKEN.'), 2);
check('and not its value', str_contains($logs, 'hidden-default-secret'), false);
check('a blank required field is refused', outcome(fn () => create_server('j', $allowedEgg, rows: [['env_variable' => 'SERVER_JAR', 'variable_value' => null]])), 'invalid_variables');

reset_state(['allowed_eggs' => (string) $unusualEgg]);
$server = create_server('j2', $unusualEgg, rows: [
    ['env_variable' => 'MOD-ID', 'variable_value' => '42'],
    ['env_variable' => '2FA_CODE', 'variable_value' => 'abc'],
]);
check('names with a dash or a leading digit keep what was typed', stored_environment($server), ['2FA_CODE' => 'abc', 'MOD-ID' => '42']);

section('Creating: egg and node access per quota');

$nodeIds = Node::query()->pluck('id', 'name');
$publicNode = (int) $nodeIds['Public Tagged'];
$privateNode = (int) $nodeIds['Private Tagged'];
$untaggedNode = (int) $nodeIds['Public Untagged'];
$access = function (array $columns) use ($alice): void {
    ResourceQuota::query()->where('user_id', $alice->id)->update($columns);
    as_user('alice');
};
$createOn = fn (string $name, int $eggId, ?int $node): string => outcome(fn () => provisioner()->create($name, $eggId, 10, 64, 64, [], $node));
$placedOn = fn (string $name): ?string => Server::query()->where('name', $name)->first()?->node?->name;

reset_state(['allowed_eggs' => (string) $allowedEgg]);
$access(['egg_mode' => 'additive', 'allowed_egg_ids' => json_encode([$forbiddenEgg])]);
check('add mode allows an egg the global list leaves out', $createOn('ea1', $forbiddenEgg, null), 'allowed');
check('and keeps the globally allowed eggs', $createOn('ea2', $allowedEgg, null), 'allowed');

reset_state(['allowed_eggs' => $usableEggs]);
$access(['egg_mode' => 'negative', 'allowed_egg_ids' => json_encode([$allowedEgg])]);
check('remove mode takes a globally allowed egg away', $createOn('en1', $allowedEgg, null), 'egg_not_allowed');
check('and leaves the other allowed eggs', $createOn('en2', $optionalEgg, null), 'allowed');

reset_state(['allowed_eggs' => (string) $allowedEgg]);
$access(['egg_mode' => 'overwrite', 'allow_all_eggs' => true, 'allowed_egg_ids' => null]);
check('replace mode can allow every egg', $createOn('eo1', $forbiddenEgg, null), 'allowed');
$access(['allow_all_eggs' => false, 'allowed_egg_ids' => json_encode([$forbiddenEgg])]);
check('replace mode with a list allows only that list', $createOn('eo2', $allowedEgg, null), 'egg_not_allowed');

reset_state(['allowed_eggs' => (string) $allowedEgg]);
check('without a node mode a submitted node is refused', $createOn('nn1', $allowedEgg, $publicNode), 'node_not_allowed');
check('and the panel picks a tagged public node', [$createOn('nn2', $allowedEgg, null), $placedOn('nn2')], ['allowed', 'Public Tagged']);
Node::query()->whereKey($publicNode)->update(['maintenance_mode' => true]);
check('but not while it is in maintenance', [$createOn('nn3', $allowedEgg, null), $placedOn('nn3')], ['no_viable_node_found', null]);
Node::query()->whereKey($publicNode)->update(['maintenance_mode' => false]);

reset_state(['allowed_eggs' => (string) $allowedEgg]);
$access(['node_mode' => 'additive', 'allowed_node_ids' => json_encode([$privateNode])]);
check('add mode allows a private node', [$createOn('na1', $allowedEgg, $privateNode), $placedOn('na1')], ['allowed', 'Private Tagged']);
check('a node mode requires a node to be chosen', $createOn('na2', $allowedEgg, null), 'node_not_allowed');
check('a node outside the resolved list is refused', $createOn('na3', $allowedEgg, $untaggedNode), 'node_not_allowed');

reset_state(['allowed_eggs' => (string) $allowedEgg]);
$access(['node_mode' => 'negative', 'allowed_node_ids' => json_encode([$publicNode])]);
check('remove mode takes a tagged node away', $createOn('nr1', $allowedEgg, $publicNode), 'node_not_allowed');

reset_state(['allowed_eggs' => (string) $allowedEgg]);
$access(['node_mode' => 'overwrite', 'allowed_node_ids' => json_encode([$untaggedNode])]);
check('replace mode uses only its own nodes, tagged or not', [$createOn('no1', $allowedEgg, $untaggedNode), $placedOn('no1')], ['allowed', 'Public Untagged']);
check('replace mode refuses the tagged node it left out', $createOn('no2', $allowedEgg, $publicNode), 'node_not_allowed');

as_user('alice');
Filament::setCurrentPanel(Filament::getPanel('app'));
$offered = function () use ($alice, $allowedEgg): array {
    $page = Livewire::actingAs($alice)->test(CreateServerPage::class)->set('data.egg_id', $allowedEgg)->set('data.cpu', 10)->set('data.memory', 64)->set('data.disk', 64);

    return array_keys((new ReflectionMethod($page->instance(), 'nodeOptions'))->invoke($page->instance(), 10, 64, 64));
};
Node::query()->whereKey($untaggedNode)->update(['maintenance_mode' => true]);
check('a chosen node in maintenance is refused and not offered', [$createOn('nm1', $allowedEgg, $untaggedNode), $offered()], ['node_not_allowed', []]);
Node::query()->whereKey($untaggedNode)->update(['maintenance_mode' => false]);
check('and offered again afterwards', $offered(), [$untaggedNode]);
$page = Livewire::actingAs($alice)->test(CreateServerPage::class);
$asksForSizes = fn (): bool => str_contains($page->html(), 'Enter CPU, memory, and disk first.');
$asked = [$asksForSizes()];
foreach (['cpu' => 10, 'memory' => 64, 'disk' => 64] as $field => $size) {
    $page->set("data.$field", $size);
    $asked[] = $asksForSizes();
}
check('the node field asks for the sizes until all three are filled in', $asked, [true, true, true, false]);
$page = Livewire::actingAs($alice)->test(CreateServerPage::class)
    ->set('data.name', 'form-node')
    ->set('data.egg_id', $allowedEgg)
    ->set('data.cpu', 10)
    ->set('data.memory', 64)
    ->set('data.disk', 64)
    ->set('data.node_id', $untaggedNode)
    ->call('save');
check('the create form places the server on the chosen node', $placedOn('form-node'), 'Public Untagged');
$access(['node_mode' => 'overwrite', 'allowed_node_ids' => json_encode([$publicNode]), 'cpu' => 1000, 'memory' => 100000, 'disk' => 100000]);
$nodeError = fn (?int $memory): ?string => Livewire::actingAs($alice)->test(CreateServerPage::class)
    ->set('data.name', 'form-full')
    ->set('data.egg_id', $allowedEgg)
    ->set('data.cpu', 10)
    ->set('data.memory', $memory)
    ->set('data.disk', 64)
    ->call('save')
    ->errors()->toArray()['data.node_id'][0] ?? null;
check('the form says when no node has room', $nodeError(50000), 'No node with free space is available. Ask an administrator.');
check('and asks for a node when one has room or a size is missing', [$nodeError(64), $nodeError(null)], ['The node field is required.', 'The node field is required.']);
/** Chooses a node while the size fits, then changes the memory and saves. */
$chosenNodeError = fn (int $node, ?int $memory, bool $maintenance = false): ?string => tap(Livewire::actingAs($alice)->test(CreateServerPage::class)
    ->set('data.name', 'form-chosen')
    ->set('data.egg_id', $allowedEgg)
    ->set('data.cpu', 10)
    ->set('data.memory', 64)
    ->set('data.disk', 64)
    ->set('data.node_id', $node), fn () => Node::query()->whereKey($node)->update(['maintenance_mode' => $maintenance]))
    ->set('data.memory', $memory)
    ->call('save')
    ->errors()->toArray()['data.node_id'][0] ?? null;
check('the form says when the chosen node has no room for a larger size', $chosenNodeError($publicNode, 50000), 'This node has no room for that size. Choose a smaller value or another node, or ask an administrator.');
check('and asks for the sizes when one is missing', $chosenNodeError($publicNode, null), 'Enter CPU, memory, and disk first.');
check('but does not blame the room when the node went into maintenance or was never offered', [
    $chosenNodeError($publicNode, 64, maintenance: true),
    $chosenNodeError($untaggedNode, 64),
], array_fill(0, 2, 'The selected node is invalid.'));
Node::query()->whereKey($publicNode)->update(['maintenance_mode' => false]);
// More cpu, memory, or disk than the public node has, one at a time.
$tooLarge = [[401, 64, 64], [10, 5000, 64], [10, 64, 20481]];
check('a chosen node without room for one resource is refused by the service too', array_map(fn (array $size): string => outcome(fn () => provisioner()->create('nf1', $allowedEgg, ...[...$size, [], $publicNode])), $tooLarge), array_fill(0, 3, 'node_not_allowed'));
$access(['node_mode' => null, 'allowed_node_ids' => null, 'egg_mode' => null, 'allowed_egg_ids' => null, 'allow_all_eggs' => false]);

reset_state(['allowed_eggs' => (string) $allowedEgg]);
$access(['node_mode' => 'additive', 'allowed_node_ids' => json_encode([$privateNode])]);
provisioner()->create('port-holder', $allowedEgg, 10, 64, 64, [], $privateNode);
$publicPorts = Allocation::query()->where('node_id', $publicNode);
$publicPorts->clone()->update(['server_id' => Server::query()->where('name', 'port-holder')->value('id')]);
$saveOn = fn (string $name, ?int $node): array => notified(fn () => Livewire::actingAs($alice)->test(CreateServerPage::class)
    ->set('data.name', $name)
    ->set('data.egg_id', $allowedEgg)
    ->set('data.cpu', 10)
    ->set('data.memory', 64)
    ->set('data.disk', 64)
    ->set('data.node_id', $node)
    ->call('save'));
check('a chosen node without a free port is named as the problem', $saveOn('port-public', $publicNode), ['This node has no free port. Choose another node or ask an administrator.']);
check('and another node in the list still works', [$saveOn('port-private', $privateNode), $placedOn('port-private')], [[], 'Private Tagged']);
$access(['node_mode' => null, 'allowed_node_ids' => null]);
check('without a node choice the text stays general', $saveOn('port-none', null), ['No free port is available. Ask an administrator.']);
$publicPorts->clone()->update(['server_id' => null]);

section('Creating: only the submitted node is checked');

$nodeDefaults = Node::query()->findOrFail($publicNode)->only(['memory', 'disk', 'cpu', 'public', 'maintenance_mode']) + ['tags' => json_encode(['user_creatable_servers'])];
$privatePorts = Allocation::query()->where('node_id', $privateNode)->orderBy('port')->pluck('port');
$nodeStates = [
    'ready' => [],
    'private' => ['public' => false],
    'another tag' => ['tags' => json_encode(['other'])],
    'no tags' => ['tags' => null],
    'maintenance' => ['maintenance_mode' => true],
    'memory full' => ['memory' => 63],
    'disk full' => ['disk' => 63],
    'cpu full' => ['cpu' => 9],
    'no free port' => [],
];
/** For each state of the public node: what creating on it gives, and whether the form offers it. */
$submitInEachState = function (array $columns) use ($access, $allowedEgg, $createOn, $nodeDefaults, $nodeStates, $offered, $privatePorts, $publicNode): array {
    $results = [];

    foreach ($nodeStates as $state => $changes) {
        reset_state(['allowed_eggs' => (string) $allowedEgg, ...($state === 'no free port' ? ['deployment_ports' => $privatePorts->first().'-'.$privatePorts->last()] : [])]);
        $access($columns);
        Node::query()->whereKey($publicNode)->update([...$nodeDefaults, ...$changes]);
        $results[$state] = [in_array($publicNode, $offered(), true), $createOn('ns', $allowedEgg, $publicNode)];
    }

    Node::query()->whereKey($publicNode)->update($nodeDefaults);

    return $results;
};
$refused = [false, 'node_not_allowed'];
$rulesForEveryNode = ['maintenance' => $refused, 'memory full' => $refused, 'disk full' => $refused, 'cpu full' => $refused, 'no free port' => [true, 'no_viable_allocation_found']];
$taggedOnly = ['ready' => [true, 'allowed'], 'private' => $refused, 'another tag' => $refused, 'no tags' => $refused, ...$rulesForEveryNode];
$namedInQuota = [...$taggedOnly, 'private' => [true, 'allowed'], 'another tag' => [true, 'allowed'], 'no tags' => [true, 'allowed']];
$nobody = array_fill_keys(array_keys($nodeStates), $refused);
check('add mode holds a node it does not name to every rule', $submitInEachState(['node_mode' => 'additive', 'allowed_node_ids' => json_encode([$privateNode])]), $taggedOnly);
check('so does remove mode', $submitInEachState(['node_mode' => 'negative', 'allowed_node_ids' => json_encode([$privateNode])]), $taggedOnly);
check('a node named in add mode needs no tag', $submitInEachState(['node_mode' => 'additive', 'allowed_node_ids' => json_encode([$publicNode])]), $namedInQuota);
check('nor does one named in replace mode', $submitInEachState(['node_mode' => 'overwrite', 'allowed_node_ids' => json_encode([$publicNode])]), $namedInQuota);
check('a node named in remove mode is always refused', $submitInEachState(['node_mode' => 'negative', 'allowed_node_ids' => json_encode([$publicNode])]), $nobody);
check('so is a tagged node that replace mode does not name', $submitInEachState(['node_mode' => 'overwrite', 'allowed_node_ids' => json_encode([$privateNode])]), $nobody);

reset_state(['allowed_eggs' => (string) $allowedEgg, 'deployment_tags' => '']);
$access(['node_mode' => 'negative', 'allowed_node_ids' => null]);
$results = [];
foreach ([$publicNode, $untaggedNode, $privateNode, 999999] as $node) {
    $results[] = $createOn('nt', $allowedEgg, $node);
}
check('an empty tag list allows every public node and no other', [$results, $offered()], [['allowed', 'allowed', 'node_not_allowed', 'node_not_allowed'], [$publicNode, $untaggedNode]]);

$loadedNodes = 0;
Node::retrieved(function () use (&$loadedNodes): void {
    $loadedNodes++;
});
/** @return array{int, int} The queries $action sends and the nodes it loads. */
$cost = function (callable $action) use (&$loadedNodes): array {
    $loadedNodes = 0;
    DB::flushQueryLog();
    DB::enableQueryLog();
    $action();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();
    DB::flushQueryLog();

    return [$queries, $loadedNodes];
};
$extraNodes = [];
/** Half of the extra nodes are tagged and public, the other half are only named in the quota. */
$costs = function (string $mode) use ($access, $alice, $allowedEgg, $cost, $createOn, $placedOn, $publicNode, &$extraNodes): array {
    reset_state(['allowed_eggs' => (string) $allowedEgg]);
    $access(['node_mode' => $mode, 'allowed_node_ids' => json_encode($mode === 'negative' ? [] : [$publicNode, ...$extraNodes])]);
    // Fills whatever the panel caches on the first create.
    $createOn('nc0', $allowedEgg, $publicNode);
    $create = $cost(fn () => check('a create on a submitted node works: '.$mode, $createOn('nc1', $allowedEgg, $publicNode), 'allowed'));
    $page = Livewire::actingAs($alice)->test(CreateServerPage::class)
        ->set('data.name', 'nc2')
        ->set('data.egg_id', $allowedEgg)
        ->set('data.cpu', 10)
        ->set('data.memory', 64)
        ->set('data.disk', 64)
        ->set('data.node_id', $publicNode);
    $options = fn (): array => (new ReflectionMethod($page->instance(), 'nodeOptions'))->invoke($page->instance(), 10, 64, 64);
    (new ReflectionProperty($page->instance(), 'nodeCache'))->setValue($page->instance(), null);
    $form = [$cost($options)[0], $cost($options)[0], $cost(fn () => $page->call('save'))[0]];
    check('and through the form: '.$mode, $placedOn('nc2'), 'Public Tagged');

    return [$create, $form];
};
$fewNodes = array_map($costs, ['additive', 'negative', 'overwrite']);
foreach (range(1, 10) as $number) {
    $extra = Node::query()->findOrFail($publicNode)->replicate(['uuid', 'daemon_token_id', 'daemon_token'])->forceFill(['name' => 'Extra '.$number, 'public' => $number % 2 === 0]);
    $extra->save();
    $extraNodes[] = (int) $extra->id;
}
check('ten more nodes cost a create and the form no more queries', array_map($costs, ['additive', 'negative', 'overwrite']), $fewNodes);
check('the form reads the nodes once per request', array_map(fn (array $costs): bool => $costs[1][1] < $costs[1][0], $fewNodes), [true, true, true]);
Node::query()->whereKey($extraNodes)->delete();
reset_state();

section('Creating: invalid stored settings');

$invalidSettings = 'Server creation is turned off because the plugin settings are invalid. Ask an administrator to save them again.';
$noEggs = 'No eggs are available. Ask an administrator to allow at least one.';
$eggPlaceholder = fn (): ?string => Livewire::actingAs($alice)->test(CreateServerPage::class)->instance()->form->getComponentByStatePath('egg_id')?->getPlaceholder();
reset_state(['deployment_ports' => 'abc']);
check('the button blames invalid settings and not the eggs', CreateServerAction::make()->getTooltip(), $invalidSettings);
check('so does the egg field', $eggPlaceholder(), $invalidSettings);
$page = Livewire::actingAs($alice)->test(CreateServerPage::class);
check('and submitting', [notified(fn () => $page->call('save')), $page->errors()->toArray()], [[$invalidSettings], []]);
reset_state();
check('valid settings without an egg still say so', [CreateServerAction::make()->getTooltip(), $eggPlaceholder()], [$noEggs, $noEggs]);

section('Creating: quota and rate limit');

reset_state(['allowed_eggs' => $usableEggs]);
check('above the quota', outcome(fn () => create_server('k', $allowedEgg, cpu: 201)), 'quota_exceeded');
check('unlimited cpu under a finite quota', outcome(fn () => create_server('l', $allowedEgg, cpu: 0)), 'quota_exceeded');
check('unlimited memory under a finite quota', outcome(fn () => create_server('m', $allowedEgg, memory: 0)), 'quota_exceeded');
check('unlimited disk under a finite quota', outcome(fn () => create_server('n', $allowedEgg, disk: 0)), 'quota_exceeded');
clear_rate_limits();
foreach ([1, 2, 3] as $number) {
    create_server('o'.$number, $allowedEgg);
}
$rowsWritten = [];
Server::created(function (Server $server) use (&$rowsWritten): void {
    $rowsWritten[] = $server->name;
});
check('over the server limit', outcome(fn () => create_server('p', $allowedEgg)), 'quota_exceeded');
check('and the server is refused before it is written', $rowsWritten, []);

reset_state(['allowed_eggs' => $usableEggs]);
ResourceQuota::query()->where('user_id', $alice->id)->update(['server_limit' => 4]);
$counted = array_map(fn (int $number): Server => create_server('us'.$number, $allowedEgg), [1, 2, 3, 4]);
foreach ([[20, 500, 300], [0, 600, 45], [0, 0, 20], [0, 0, 0]] as $index => [$cpu, $memory, $disk]) {
    Server::query()->whereKey($counted[$index]->id)->update(['cpu' => $cpu, 'memory' => $memory, 'disk' => $disk]);
}
check('the usage counts every resource on its own', (array) app(UsageQuery::class)->fresh($alice->id), [
    'cpu' => 20, 'memory' => 1100, 'disk' => 365, 'servers' => 4, 'unlimitedCpuServers' => 3, 'unlimitedMemoryServers' => 2, 'unlimitedDiskServers' => 1,
]);

reset_state(['allowed_eggs' => $usableEggs]);
$last = '';
for ($attempt = 0; $attempt < 11; $attempt++) {
    $last = outcome(fn () => create_server('q', $allowedEgg, cpu: 999));
}
check('the eleventh attempt is rate limited', $last, 'rate_limited');

section('Who can change a server');

reset_state(['allowed_eggs' => $usableEggs, 'can_users_delete_servers' => 'true']);
$server = mark_installed(create_server('r', $allowedEgg));
Subuser::query()->create(['user_id' => $bob->id, 'server_id' => $server->id, 'permissions' => ['control.console']]);
Filament::setCurrentPanel(Filament::getPanel('server'));
Filament::setTenant($server);

foreach (['bob' => 'a subuser', 'admin' => 'a root admin who is not the owner', 'qadmin' => 'an unrelated user'] as $username => $who) {
    as_user($username);
    check("$who cannot open the resize page", ServerResourcePage::canAccess(), false);
    check("$who cannot resize", outcome(fn () => resize($server, 20, 64, 64)), 'http 403');
    check("$who cannot delete", outcome(fn () => provisioner()->delete(Server::query()->findOrFail($server->id))), 'http 403');
}

ResourceQuota::query()->insert(['user_id' => $bob->id, 'cpu' => 0, 'memory' => 0, 'disk' => 0, 'server_limit' => 0]);
as_user('bob');
check('a quota of their own does not let a subuser resize or delete it', [
    outcome(fn () => resize($server, 20, 64, 64)),
    outcome(fn () => provisioner()->delete(Server::query()->findOrFail($server->id))),
], ['http 403', 'http 403']);
ResourceQuota::query()->where('user_id', $bob->id)->delete();

as_user('alice');
check('the owner can open the resize page', ServerResourcePage::canAccess(), true);
check('the owner can resize', outcome(fn () => resize($server, 20, 64, 64)), 'allowed');
use_up_changes($alice);
check('resizing is rate limited', outcome(fn () => resize($server, 30, 64, 64)), 'rate_limited');
clear_rate_limits();
QuotaBan::query()->insert(['user_id' => $alice->id]);
check('a banned owner cannot resize or delete', [
    outcome(fn () => resize($server, 30, 64, 64)),
    outcome(fn () => provisioner()->delete(Server::query()->findOrFail($server->id))),
], ['http 403', 'http 403']);
QuotaBan::query()->where('user_id', $alice->id)->delete();
as_user('alice');
check('a user with a quota can open the create page', CreateServerPage::canAccess(), true);

as_user('bob');
check('a user without a quota cannot open the create page', CreateServerPage::canAccess(), false);
check('a user without a quota cannot create', outcome(fn () => create_server('s', $allowedEgg)), 'forbidden');

ResourceQuota::query()->where('user_id', $alice->id)->delete();
as_user('alice');
check('a revoked quota closes the resize page', ServerResourcePage::canAccess(), false);
check('a revoked quota stops resizing', outcome(fn () => resize($server, 30, 64, 64)), 'http 403');
check('a revoked quota stops deleting', outcome(fn () => provisioner()->delete(Server::query()->findOrFail($server->id))), 'http 403');
check('a revoked quota stops creating', outcome(fn () => create_server('t', $allowedEgg)), 'forbidden');
ResourceQuota::query()->create(['user_id' => $alice->id, 'cpu' => 200, 'memory' => 2048, 'disk' => 10240, 'server_limit' => 3]);
clear_rate_limits();

as_user('alice');
config()->set('pelican-provisioner.can_users_update_servers', 'false');
config()->set('pelican-provisioner.can_users_delete_servers', 'false');
check('switching resizing and deleting off closes the page', ServerResourcePage::canAccess(), false);
config()->set('pelican-provisioner.can_users_delete_servers', 'true');
Filament::setCurrentPanel(Filament::getPanel('server'));
$page = Livewire::actingAs($alice)->test(ServerResourcePage::class);
check('with only resizing off it keeps the delete button', [
    ServerResourcePage::canAccess(),
    $page->instance()->getAction('delete_server')?->isVisible(),
    $page->instance()->getAction('save')?->isVisible(),
    str_contains($page->html(), 'data.memory'),
], [true, true, false, false]);
Filament::setCurrentPanel(Filament::getPanel('app'));
check('switching resizing off stops the service', outcome(fn () => resize($server, 30, 64, 64)), 'http 403');
config()->set('pelican-provisioner.can_users_update_servers', 'true');
config()->set('pelican-provisioner.can_users_delete_servers', 'false');
check('deleting is off by default', outcome(fn () => provisioner()->delete(Server::query()->findOrFail($server->id))), 'http 403');
Filament::setCurrentPanel(Filament::getPanel('server'));
check('and the page has no delete button then', Livewire::actingAs($alice)->test(ServerResourcePage::class)->instance()->getAction('delete_server')?->isVisible(), false);
Filament::setCurrentPanel(Filament::getPanel('app'));
$settings = config('pelican-provisioner');
config()->set('pelican-provisioner', null);
check('without any settings nothing is allowed', [
    outcome(fn () => create_server('ns', $allowedEgg)),
    outcome(fn () => resize($server, 30, 64, 64)),
    outcome(fn () => provisioner()->delete(Server::query()->findOrFail($server->id))),
], ['invalid_settings', 'http 403', 'http 403']);
config()->set('pelican-provisioner', $settings);
config()->set('pelican-provisioner.can_users_delete_servers', 'true');

Server::query()->whereKey($server->id)->update(['owner_id' => $bob->id]);
as_user('alice');
check('a former owner cannot resize', outcome(fn () => resize($server, 30, 64, 64)), 'http 403');
check('nor resize or delete it from a page opened before the change', [
    outcome(fn () => provisioner()->updateResources(clone $server, 30, 64, 64)),
    outcome(fn () => provisioner()->delete(clone $server)),
], ['http 403', 'http 403']);
Server::query()->whereKey($server->id)->update(['owner_id' => $alice->id]);
Subuser::query()->where('server_id', $server->id)->delete();

section('Demo mode');

reset_state(['allowed_eggs' => $usableEggs, 'can_users_delete_servers' => 'true']);
$server = mark_installed(create_server('demo', $allowedEgg));
Filament::setCurrentPanel(Filament::getPanel('server'));
Filament::setTenant($server);
$adminQuota = ResourceQuota::query()->create(['user_id' => $admin->id, 'cpu' => 0, 'memory' => 0, 'disk' => 0, 'server_limit' => 0]);
$demo = config('panel.demo');
config()->set('panel.demo', true);

foreach (['alice' => 'the owner', 'admin' => 'a root admin who owns the server'] as $username => $who) {
    $actor = as_user($username);
    $server->forceFill(['owner_id' => $actor->id])->save();
    check("$who cannot open the create and resize pages", [CreateServerPage::canAccess(), ServerResourcePage::canAccess()], [false, false]);
    check("$who still sees the quota", QuotaOverview::canView(), true);
    check("$who cannot create", outcome(fn () => create_server('demo2', $allowedEgg)), 'http 403');
    check("$who cannot resize", outcome(fn () => resize($server, 20, 64, 64)), 'http 403');
    check("$who cannot delete", outcome(fn () => provisioner()->delete(Server::query()->findOrFail($server->id))), 'http 403');
}

check('nothing changed', Server::query()->get(['name', 'cpu'])->map->only(['name', 'cpu'])->all(), [['name' => 'demo', 'cpu' => 10]]);
config()->set('panel.demo', $demo);
$adminQuota->delete();
as_user('alice');

section('Resizing');

reset_state(['allowed_eggs' => $usableEggs]);
ResourceQuota::query()->where('user_id', $alice->id)->update(['cpu' => 1000, 'memory' => 100000, 'disk' => 100000]);
as_user('alice');
check('creating above node capacity is refused for every resource', array_map(fn (array $size): string => outcome(fn () => create_server('u', $allowedEgg, ...$size)), $tooLarge), array_fill(0, 3, 'no_viable_node_found'));
$server = mark_installed(create_server('v', $allowedEgg, memory: 100));
check('so is growing past the node', array_map(fn (array $size): string => outcome(fn () => resize($server, ...$size)), [[401, 100, 64], [10, 5000, 64], [10, 100, 20481]]), array_fill(0, 3, 'node_full'));
check('and changes nothing', Server::query()->findOrFail($server->id)->only(['cpu', 'memory', 'disk']), ['cpu' => 10, 'memory' => 100, 'disk' => 64]);
check('growing within the node works', outcome(fn () => resize($server, 10, 200, 64)), 'allowed');
check('and is saved', Server::query()->findOrFail($server->id)->memory, 200);
Server::query()->whereKey($server->id)->update(['memory' => 5000]);
check('shrinking on an overfull node stays possible', outcome(fn () => resize($server, 10, 4000, 64)), 'allowed');
Server::query()->whereKey($server->id)->update(['memory' => 5000]);
check('so does growing the cpu while the memory shrinks', outcome(fn () => resize($server, 20, 4500, 64)), 'allowed');
check('and while the memory stays the same', outcome(fn () => resize($server, 30, 4500, 64)), 'allowed');
check('the overfull memory itself cannot grow', outcome(fn () => resize($server, 30, 4501, 64)), 'node_full');
check('nor can the cpu grow past the node while the memory shrinks', outcome(fn () => resize($server, 401, 4400, 64)), 'node_full');
check('the node keeps its own limits', Node::query()->findOrFail($server->node_id)->only(['memory', 'disk', 'cpu']), ['memory' => 4096, 'disk' => 20480, 'cpu' => 400]);

reset_state(['allowed_eggs' => $usableEggs]);
ResourceQuota::query()->where('user_id', $alice->id)->update(['cpu' => 400]);
as_user('alice');
$first = mark_installed(create_server('w1', $allowedEgg, cpu: 90));
$second = mark_installed(create_server('w2', $allowedEgg, cpu: 90));
mark_installed(create_server('w3', $allowedEgg, cpu: 90));
ResourceQuota::query()->where('user_id', $alice->id)->update(['cpu' => 100]);
as_user('alice');
check('an owner over quota can shrink', outcome(fn () => resize($first, 10, 64, 64)), 'allowed');
check('an owner over quota cannot grow', outcome(fn () => resize($second, 91, 64, 64)), 'quota_exceeded');

reset_state(['allowed_eggs' => $usableEggs]);
$server = mark_installed(create_server('sqlite', $allowedEgg));
$mainConnection = DB::getDefaultConnection();
$sqliteFile = (string) tempnam(sys_get_temp_dir(), 'resize');
config()->set('database.connections.resize_check', ['driver' => 'sqlite', 'database' => $sqliteFile, 'prefix' => '']);
$sqlite = DB::connection('resize_check');
foreach (Schema::getTableListing(DB::connection()->getDatabaseName(), schemaQualified: false) as $table) {
    // Without a type SQLite keeps the numbers as numbers.
    $columns = array_map(fn (string $column): string => "`$column`".($column === 'id' ? ' INTEGER PRIMARY KEY' : ''), Schema::getColumnListing($table));
    $sqlite->statement("CREATE TABLE `$table` (".implode(', ', $columns).')');
}
foreach (['servers' => $server->id, 'nodes' => $server->node_id] as $table => $id) {
    $sqlite->table($table)->insert((array) DB::table($table)->find($id));
}
$sqlite->table('provisioner_quotas')->insert((array) DB::table('provisioner_quotas')->where('user_id', $alice->id)->first());
// Another process takes the write lock right before the first query of the resize's transaction and keeps it for a while.
$writer = null;
$sqlite->beforeExecuting(function () use (&$writer, $sqlite, $sqliteFile): void {
    if ($writer === null && $sqlite->transactionLevel() > 0) {
        $code = '$database = new PDO("sqlite:".$argv[1]); $database->exec("BEGIN IMMEDIATE"); echo "locked"; usleep(300000); $database->exec("COMMIT");';
        $writer = new Process([PHP_BINARY, '-r', $code, '--', $sqliteFile]);
        $writer->start();
        $writer->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'locked'));
    }
});
DB::setDefaultConnection('resize_check');
check('a resize on SQLite waits for a write of another process', [outcome(fn () => resize($server, 20, 128, 64)), $writer?->wait(), Server::query()->findOrFail($server->id)->memory], ['allowed', 0, 128]);
DB::setDefaultConnection($mainConnection);
DB::purge('resize_check');
unlink($sqliteFile);

section('A suspended server');

reset_state(['allowed_eggs' => $usableEggs, 'can_users_delete_servers' => 'true']);
$server = mark_installed(create_server('x', $allowedEgg));
Server::query()->whereKey($server->id)->update(['status' => ServerState::Suspended->value]);
Filament::setTenant(Server::query()->findOrFail($server->id));
check('the page is closed', ServerResourcePage::canAccess(), false);
check('the service refuses a resize', outcome(fn () => resize($server, 20, 64, 64)), 'http 403');
check('the service refuses a delete', outcome(fn () => provisioner()->delete(Server::query()->findOrFail($server->id))), 'http 403');
check('the server is still there', Server::query()->whereKey($server->id)->exists(), true);

section('A failed install');

foreach ([ServerState::InstallFailed, ServerState::ReinstallFailed] as $state) {
    reset_state(['allowed_eggs' => $usableEggs, 'can_users_delete_servers' => 'true']);
    $server = create_server('fi', $allowedEgg);
    $openAs = function (string $username) use ($server): bool {
        as_user($username);
        Filament::setTenant(Server::query()->findOrFail($server->id));

        return ServerResourcePage::canAccess();
    };
    $removeAs = function (string $username) use ($server): string {
        as_user($username);

        return outcome(fn () => provisioner()->delete(Server::query()->findOrFail($server->id)));
    };
    Filament::setCurrentPanel(Filament::getPanel('server'));

    check("$state->value: a server that is still installing stays closed", [$openAs('alice'), $removeAs('alice')], [false, 'http 403']);

    Server::query()->whereKey($server->id)->update(['status' => $state->value]);
    check('someone else cannot open or delete it', [$openAs('bob'), $removeAs('bob')], [false, 'http 403']);

    config()->set('pelican-provisioner.can_users_delete_servers', 'false');
    check('it stays closed while deleting is switched off', [$openAs('alice'), $removeAs('alice')], [false, 'http 403']);
    config()->set('pelican-provisioner.can_users_delete_servers', 'true');

    config()->set('pelican-provisioner.can_users_update_servers', 'false');
    check('the owner reaches the delete button even with resizing switched off', $openAs('alice'), true);
    config()->set('pelican-provisioner.can_users_update_servers', 'true');

    Node::query()->whereKey($server->node_id)->update(['maintenance_mode' => true]);
    check('a node under maintenance still blocks it', [$openAs('alice'), $removeAs('alice')], [false, 'http 403']);
    Node::query()->whereKey($server->node_id)->update(['maintenance_mode' => false]);

    $transfer = ServerTransfer::query()->create(['server_id' => $server->id, 'old_node' => $server->node_id, 'new_node' => $privateNode, 'old_allocation' => $server->allocation_id, 'new_allocation' => $server->allocation_id]);
    check('and so does a running transfer', [$openAs('alice'), $removeAs('alice')], [false, 'http 403']);
    $transfer->delete();

    check('the owner cannot resize it', [$openAs('alice'), outcome(fn () => resize($server, 20, 64, 64))], [true, 'http 403']);

    $page = Livewire::actingAs(as_user('alice'))->test(ServerResourcePage::class);
    check('the page offers the delete button and no resize form', [
        $page->instance()->getAction('delete_server')?->isVisible(),
        $page->instance()->getAction('save')?->isVisible(),
        str_contains($page->html(), 'data.memory'),
    ], [true, false, false]);
    check('and says what to do, and only a failed reinstall warns about files that may still exist', [
        str_contains($page->html(), 'Delete it to get its quota back.'),
        str_contains($page->html(), 'Its files may still exist'),
    ], [$state === ServerState::InstallFailed, $state === ServerState::ReinstallFailed]);
    $page->call('mountAction', 'delete_server')->call('callMountedAction');
    check('the owner deletes it from the page', Server::query()->whereKey($server->id)->exists(), false);
    check('and gets the quota and the port back', [app(UsageQuery::class)->fresh($alice->id)->servers, Allocation::query()->whereNotNull('server_id')->count()], [0, 0]);
}

section('When the node answers with an error');

reset_state(['allowed_eggs' => $usableEggs, 'can_users_delete_servers' => 'true']);
node_answers(500);
check('a refused create reports a failure', outcome(fn () => create_server('y', $allowedEgg)), 'unknown_server_creation_error');
check('and leaves no row behind', Server::query()->count(), 0);
check('and does not spend quota', app(UsageQuery::class)->fresh($alice->id)->servers, 0);
check('and releases the allocation', Allocation::query()->whereNotNull('server_id')->count(), 0);
$wingsTokenId = (string) file_get_contents('/tmp/wings-token-id');
file_put_contents('/tmp/wings-token-id', 'another');
check('an error answered with the wrong node token is not called a silent node', outcome(fn () => create_server('y', $allowedEgg)), 'unknown_server_creation_error');
file_put_contents('/tmp/wings-token-id', $wingsTokenId);
node_answers(204);
Node::query()->whereKey($publicNode)->update(['daemon_connect' => 1]);
check('a node that cannot be reached is named as the reason', outcome(fn () => create_server('y', $allowedEgg)), 'node_did_not_answer');
check('and leaves no row behind either', Server::query()->count(), 0);
Node::query()->whereKey($publicNode)->update(['daemon_connect' => 8080]);
$server = mark_installed(create_server('z', $allowedEgg));
node_answers(500);
check('a refused delete reports a failure', outcome(fn () => provisioner()->delete(Server::query()->findOrFail($server->id))), 'unknown_server_creation_error');
check('and keeps the server', Server::query()->whereKey($server->id)->exists(), true);
check('a refused sync still saves the new size', str_starts_with(outcome(fn () => resize($server, 20, 64, 64)), 'error RequestException'), true);
check('and that size is stored', Server::query()->findOrFail($server->id)->cpu, 20);
$syncFailures = function (): array {
    $logs = implode('', array_map(fn (string $file): string => (string) file_get_contents($file), glob('/var/www/html/storage/logs/*.log') ?: []));
    preg_match_all('/Could not sync resource limits.*/', $logs, $matches);

    return $matches[0];
};
$lines = $syncFailures();
check('the panel log names the status the node answered with', count($lines) === 1 && str_contains($lines[0], 'The node did not accept the change (HTTP 500).') && str_contains($lines[0], '"reason":"HTTP 500"'), true);
$node = Node::query()->findOrFail($server->node_id);
Node::query()->whereKey($node->id)->update(['daemon_connect' => 1]);
check('an unreachable node still saves the new size', str_starts_with(outcome(fn () => resize($server, 30, 64, 64)), 'error ConnectionException'), true);
Node::query()->whereKey($node->id)->update(['daemon_connect' => $node->daemon_connect]);
$line = $syncFailures()[1] ?? '';
check('and the log names the connection error without the address', [str_contains($line, '(ConnectionException).'), str_contains($line, '://')], [true, false]);
node_answers(404);
check('a 404 on delete means the node has nothing left', outcome(fn () => provisioner()->delete(Server::query()->findOrFail($server->id))), 'allowed');
check('and removes the panel row', Server::query()->whereKey($server->id)->exists(), false);

reset_state(['allowed_eggs' => $usableEggs, 'can_users_delete_servers' => 'true']);
$server = mark_installed(create_server('resized', $allowedEgg));
$deleted = mark_installed(create_server('deleted', $allowedEgg));
$token = DB::table('nodes')->where('id', $server->node_id)->value('daemon_token');
DB::table('nodes')->where('id', $server->node_id)->update(['daemon_token' => 'from another APP_KEY']);
check('a node token that cannot be decrypted fails a create', outcome(fn () => create_server('created', $allowedEgg)), 'unknown_server_creation_error');
check('and a delete', outcome(fn () => provisioner()->delete($deleted)), 'unknown_server_creation_error');
check('and leaves only the servers that are on the node', Server::query()->orderBy('id')->pluck('name')->all(), ['resized', 'deleted']);
Filament::setCurrentPanel(Filament::getPanel('server'));
Filament::setTenant(Server::query()->findOrFail($server->id));
$texts = [];
$saved = outcome(function () use ($alice, &$texts): void {
    $texts = notified(fn () => Livewire::actingAs($alice)->test(ServerResourcePage::class)->set('data.cpu', 20)->call('save'));
});
check('and a resize tells the owner that the node does not know the new size', [$saved, $texts], ['allowed', [trans('pelican-provisioner::strings.notifications.manual_restart_needed')]]);
check('which is stored', Server::query()->findOrFail($server->id)->cpu, 20);
DB::table('nodes')->where('id', $server->node_id)->update(['daemon_token' => $token]);
check('with the right token the delete works', [outcome(fn () => provisioner()->delete($deleted)), Server::query()->pluck('name')->all()], ['allowed', ['resized']]);

section('When the node may keep a server the panel gave up');

$late = fn (HttpRequest $request) => throw new NetworkTimeoutException('Operation timed out', $request->toPsrRequest());
$offline = fn (HttpRequest $request) => throw new ConnectException('Could not connect to server', $request->toPsrRequest());
$unbuildable = fn () => throw new RuntimeException('The node token cannot be decrypted.');
$answer = fn (int $status, ?string $tokenId = null) => fn () => Http::response('', $status, ['User-Agent' => 'Pelican Wings/v1.0.0 (id:'.($tokenId ?? file_get_contents('/tmp/wings-token-id')).')']);
$proxy = fn (int $status) => fn () => Http::response('', $status);
$leftWarnings = function (): array {
    $logs = implode('', array_map(fn (string $file): string => (string) file_get_contents($file), glob(storage_path('logs/*.log')) ?: []));
    preg_match_all('/WARNING: (Server \S+ was removed from the panel, but .*? Remove it on the node\.)/', $logs, $matches);

    return $matches[1];
};
$lowerQuota = null;
Server::created(function () use (&$lowerQuota): void {
    $lowerQuota === null || $lowerQuota();
});

foreach ([
    'the node answers too late and the delete does not arrive' => [$late, $offline, null, true],
    'the delete is not answered in time either' => [$late, $late, null, true],
    'a proxy gives up on the node both times' => [$proxy(504), $proxy(504), null, true],
    'the create is taken back and the delete does not arrive' => [$answer(204), $offline, fn () => ResourceQuota::query()->where('user_id', $alice->id)->update(['cpu' => 5]), true],
    'the delete works' => [$late, $answer(204), null, false],
    'the node does not have the server' => [$late, $answer(404), null, false],
    'the node was never reached' => [$offline, $offline, null, false],
    'the request cannot be built' => [$unbuildable, $unbuildable, null, false],
    'the node refuses the panel' => [$answer(403), $answer(403), null, false],
    'the node still has an old token' => [$answer(403, 'old'), $answer(403, 'old'), null, false],
    'a proxy refuses the request' => [$proxy(403), $proxy(403), null, false],
    'the node is down behind a proxy' => [$proxy(502), $proxy(502), null, false],
    'the node fails to take the server' => [$answer(500), $answer(500), null, false],
] as $case => [$onCreate, $onDelete, $lowerQuota, $warned]) {
    reset_state(['allowed_eggs' => $usableEggs, 'deployment_ports' => '25571']);
    $before = count($leftWarnings());
    $sent = null;
    Http::fake(function (HttpRequest $request) use ($onCreate, $onDelete, &$sent) {
        $sent ??= $request['uuid'] ?? null;

        return ($request->method() === 'POST' ? $onCreate : $onDelete)($request);
    });
    $failure = outcome(fn () => create_server('lost', $allowedEgg));
    Http::swap(new HttpFactory(app('events')));
    $expected = $warned ? ['Server '.$sent.' was removed from the panel, but node "'.Node::query()->findOrFail($node->id)->name.'" did not confirm that it deleted it. It may still exist there and use port 25571. Remove it on the node.'] : [];
    $reason = match (true) {
        $lowerQuota !== null => 'quota_exceeded',
        in_array($onCreate, [$late, $offline], true) => 'node_did_not_answer',
        default => 'unknown_server_creation_error',
    };
    check(($warned ? 'the log names the server, node, and port when ' : 'the log says nothing when ').$case, [$failure, Server::query()->count(), array_slice($leftWarnings(), $before)], [$reason, 0, $expected]);
}
$lowerQuota = null;

section('When the panel log cannot be written');

reset_state(['allowed_eggs' => $usableEggs, 'can_users_delete_servers' => 'true']);
with_unwritable_log(function () use ($allowedEgg, $bigNumberEgg, $forbiddenEgg): void {
    check('a create still succeeds', outcome(fn () => create_server('unlogged', $allowedEgg)), 'allowed');
    $server = mark_installed(Server::query()->sole());
    check('a refused egg is still named as the reason', outcome(fn () => create_server('refused', $forbiddenEgg)), 'egg_not_allowed');
    EggVariable::query()->where('egg_id', $bigNumberEgg)->update(['user_editable' => false, 'default_value' => 'none']);
    check('and so is a default the user cannot change', outcome(fn () => create_server('refused', $bigNumberEgg)), 'invalid_fixed_variables');
    EggVariable::query()->where('egg_id', $bigNumberEgg)->update(['user_editable' => true, 'default_value' => '1']);
    node_answers(500);
    check('a resize the node refuses is still reported as saved', str_starts_with(outcome(fn () => resize($server, 20, 64, 64)), 'error RequestException'), true);
    check('and is', Server::query()->sole()->cpu, 20);
    check('a delete the node refuses still ends in its message', [outcome(fn () => provisioner()->delete($server)), Server::query()->count()], ['unknown_server_creation_error', 1]);
    node_answers(204);
    check('a delete still succeeds', [outcome(fn () => provisioner()->delete($server)), Server::query()->count()], ['allowed', 0]);
});

section('Placing servers of different users');

reset_state(['allowed_eggs' => $usableEggs]);
$freeDuringCall = null;
$startsAfterInstall = null;
Http::fake(function ($request) use (&$freeDuringCall, &$startsAfterInstall) {
    $startsAfterInstall ??= $request['start_on_completion'] ?? null;
    $freeDuringCall ??= (int) DB::selectOne('SELECT IS_FREE_LOCK(?) AS free', [NamedLock::databaseName('pp_placement')])->free;

    return Http::response('', 204);
});
check('a create works while the node is watched', outcome(fn () => create_server('pl1', $allowedEgg)), 'allowed');
Http::swap(new HttpFactory(app('events')));
check('the placement lock is free again when the node is called', $freeDuringCall, 1);
check('and the node is told to start the server after the install', $startsAfterInstall, true);
config()->set('pelican-provisioner.deployment_ports', '30000-30010');
check('and after a create that found no port', [
    outcome(fn () => create_server('pl2', $allowedEgg)),
    (int) DB::selectOne('SELECT IS_FREE_LOCK(?) AS free', [NamedLock::databaseName('pp_placement')])->free,
], ['no_viable_allocation_found', 1]);

reset_state(['allowed_eggs' => $usableEggs]);
config()->set('database.connections.neighbor', config('database.connections.'.config('database.default')));
$neighbor = DB::connection('neighbor');
foreach (['pp_placement', 'pp_quota_'.$alice->id] as $name) {
    $neighbor->selectOne('SELECT GET_LOCK(?, 0) AS held', [$name]);
}
check('locks of others on the same database server do not get in the way', outcome(fn () => create_server('pl7', $allowedEgg)), 'allowed');
DB::purge('neighbor');

reset_state(['allowed_eggs' => $usableEggs]);
$existing = create_server('pl3', $allowedEgg);
$steal = true;
Server::created(function (Server $server) use (&$steal, $existing): void {
    if ($steal) {
        $steal = false;
        Allocation::query()->whereKey($server->allocation_id)->update(['server_id' => $existing->id]);
    }
});
check('a port the admin area takes in between refuses the server', outcome(fn () => create_server('pl4', $allowedEgg)), 'busy');
check('and leaves only the first server', Server::query()->pluck('name')->all(), ['pl3']);

$duringCreate = null;
Server::created(function () use (&$duringCreate): void {
    if ($duringCreate !== null) {
        [$change, $duringCreate] = [$duringCreate, null];
        $change();
    }
});
foreach ([
    'a ban' => [fn () => QuotaBan::query()->insert(['user_id' => $alice->id]), 'forbidden'],
    'a lowered quota' => [fn () => ResourceQuota::query()->where('user_id', $alice->id)->update(['cpu' => 5]), 'quota_exceeded'],
] as $name => [$change, $failure]) {
    reset_state(['allowed_eggs' => $usableEggs]);
    $duringCreate = $change;
    check("$name saved during a create refuses the server and removes it", [outcome(fn () => create_server('pl8', $allowedEgg)), Server::query()->count()], [$failure, 0]);
}

reset_state(['allowed_eggs' => $usableEggs, 'deployment_ports' => '25571']);
$old = create_server('pl5', $allowedEgg);
Allocation::query()->where('server_id', $old->id)->update(['server_id' => null]);
node_answers(500);
check('a refused create fails', outcome(fn () => create_server('pl6', $allowedEgg)), 'unknown_server_creation_error');
check('and does not delete an older server that lost the same port', Server::query()->pluck('name')->all(), ['pl5']);

section('Removing a server while the database is locked');

// SQLite refuses a write at once while another process writes. This suite runs on MariaDB, so the error is thrown here instead, for the next $left queries that match, before or after they ran.
$refuse = ['query' => '', 'after' => false, 'left' => 0];
$refuseQuery = function (string $sql, bool $after) use (&$refuse): void {
    if ($refuse['left'] > 0 && $refuse['after'] === $after && Str::is($refuse['query'], $sql)) {
        $refuse['left']--;
        ($refuse['meanwhile'] ?? fn () => null)();

        throw new QueryException('sqlite', $sql, [], new PDOException('SQLSTATE[HY000]: General error: 5 database is locked'));
    }
};
DB::connection()->beforeExecuting(fn (string $sql) => $refuseQuery($sql, false));
DB::listen(fn (QueryExecuted $query) => $refuseQuery($query->sql, true));
$releasePorts = ['query' => 'update `allocations` set*`notes`*', 'after' => false, 'left' => 2];
/** @return array{int, list<string>, int} The errors that were not thrown, the servers, and the ports they hold. */
$leftBehind = function () use (&$refuse): array {
    $notThrown = $refuse['left'];
    $refuse['left'] = 0;

    return [$notThrown, Server::query()->orderBy('id')->pluck('name')->all(), Allocation::query()->whereNotNull('server_id')->count()];
};

foreach ([
    'the node refuses it' => [fn () => node_answers(500), 'unknown_server_creation_error', 1],
    'its owner is banned' => [fn () => QuotaBan::query()->insert(['user_id' => $alice->id]), 'forbidden', 1],
    'the quota is lowered' => [fn () => ResourceQuota::query()->where('user_id', $alice->id)->update(['cpu' => 5]), 'quota_exceeded', 1],
    'its port is taken' => [fn () => Allocation::query()->whereKey(Server::query()->where('name', 'new')->value('allocation_id'))->update(['server_id' => Server::query()->where('name', 'other')->value('id')]), 'busy', 2],
] as $case => [$change, $failure, $ports]) {
    reset_state(['allowed_eggs' => $usableEggs]);
    create_server('other', $allowedEgg);
    $duringCreate = $change;
    $refuse = $releasePorts;
    check("a create leaves nothing behind when $case", [outcome(fn () => create_server('new', $allowedEgg)), $leftBehind()], [$failure, [0, ['other'], $ports]]);
}

reset_state(['allowed_eggs' => $usableEggs]);
Http::fake(fn (HttpRequest $request) => Http::response('', $request->method() === 'POST' ? 500 : 204, ['User-Agent' => 'Pelican Wings/v1.0.0 (id:'.file_get_contents('/tmp/wings-token-id').')']));
$refuse = $releasePorts;
check('nor does it when the log cannot be written either', [with_unwritable_log(fn (): string => outcome(fn () => create_server('new', $allowedEgg))), $leftBehind()], ['unknown_server_creation_error', [0, [], 0]]);
Http::swap(new HttpFactory(app('events')));

// SQLite can also refuse the commit, when another process reads for too long. Laravel then leaves the transaction open.
$refusedCommits = 0;
Event::listen(TransactionCommitting::class, function () use (&$refusedCommits): void {
    if ($refusedCommits > 0) {
        $refusedCommits--;

        throw new PDOException('SQLSTATE[HY000]: General error: 5 database is locked');
    }
});
$savedServers = fn (): array => [$refusedCommits, DB::connection()->getPdo()->inTransaction(), $leftBehind()];
reset_state(['allowed_eggs' => $usableEggs, 'can_users_delete_servers' => 'true']);
$server = mark_installed(create_server('commit', $allowedEgg));
$refusedCommits = 1;
check('a delete whose commit is refused is saved with the next attempt', [outcome(fn () => provisioner()->delete($server)), $savedServers()], ['allowed', [0, false, [0, [], 0]]]);
Http::fake(function (HttpRequest $request) use (&$refusedCommits) {
    $refusedCommits = $request->method() === 'POST' ? 1 : $refusedCommits;

    return Http::response('', $request->method() === 'POST' ? 500 : 204, ['User-Agent' => 'Pelican Wings/v1.0.0 (id:'.file_get_contents('/tmp/wings-token-id').')']);
});
check('and so is the cleanup of a create that the node refused', [outcome(fn () => create_server('commit', $allowedEgg)), $savedServers()], ['unknown_server_creation_error', [0, false, [0, [], 0]]]);
// Every panel version cleans up itself when the node cannot be reached. A database server drops the open transaction of a lost connection.
$lostConnections = 0;
Event::listen(TransactionCommitting::class, function () use (&$lostConnections): void {
    if ($lostConnections > 0) {
        $lostConnections--;
        DB::getPdo()->rollBack();

        throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
    }
});
Http::swap(new HttpFactory(app('events')));
Http::fake(function (HttpRequest $request) use (&$lostConnections) {
    if ($request->method() === 'POST') {
        $lostConnections = 1;

        throw new ConnectionException('Connection refused');
    }

    return Http::response('', 204, ['User-Agent' => 'Pelican Wings/v1.0.0 (id:'.file_get_contents('/tmp/wings-token-id').')']);
});
check('a cleanup that loses the database connection is finished on a new one', [outcome(fn () => create_server('commit', $allowedEgg)), $lostConnections, $savedServers()], ['unknown_server_creation_error', 0, [0, false, [0, [], 0]]]);
Http::swap(new HttpFactory(app('events')));

// The database host does not exist, so only the panel's own row is removed.
app()->bind(DatabaseManagementService::class, fn () => new class extends DatabaseManagementService
{
    public function __construct() {}

    public function delete(Database $database): ?bool
    {
        return $database->delete();
    }
});
$databaseHost = DB::table('database_hosts')->insertGetId(['name' => 'host', 'host' => '127.0.0.1', 'port' => 1, 'username' => 'host', 'password' => encrypt('host'), 'created_at' => now(), 'updated_at' => now()]);
foreach ([
    'before the server row is gone' => $releasePorts,
    'after it' => ['query' => 'delete from `servers`*', 'after' => true, 'left' => 1],
] as $moment => $errors) {
    reset_state(['allowed_eggs' => $usableEggs, 'can_users_delete_servers' => 'true']);
    $server = mark_installed(create_server('own', $allowedEgg));
    DB::table('databases')->insert(['server_id' => $server->id, 'database_host_id' => $databaseHost, 'database' => 'data', 'username' => 'data', 'remote' => '%', 'password' => encrypt('data'), 'created_at' => now(), 'updated_at' => now()]);
    $refuse = $errors;
    check("an owner's delete survives errors $moment", [outcome(fn () => provisioner()->delete($server)), $leftBehind(), Database::query()->count()], ['allowed', [0, [], 0], 0]);
}
// A server that a failed check left behind would keep the host in use.
remove_all_servers();
DB::table('database_hosts')->where('id', $databaseHost)->delete();
app()->offsetUnset(DatabaseManagementService::class);

reset_state(['allowed_eggs' => $usableEggs, 'deployment_ports' => '25571']);
$foreignServer = Arr::except((array) DB::table('servers')->find(create_server('foreign', $allowedEgg)->id), 'id');
remove_all_servers();
// Saved through another connection, because the failed create would roll it back on its own.
config()->set('database.connections.neighbor', config('database.connections.'.config('database.default')));
$refuse = ['query' => 'insert into `servers`*', 'after' => false, 'left' => 5, 'meanwhile' => fn () => DB::connection('neighbor')->table('servers')->insertOrIgnore($foreignServer)];
check('a create that could not save its server keeps the one an administrator just put on the same port', [outcome(fn () => create_server('new', $allowedEgg)), $leftBehind()], ['unknown_server_creation_error', [0, ['foreign'], 0]]);
DB::purge('neighbor');

reset_state(['allowed_eggs' => $usableEggs, 'can_users_delete_servers' => 'true']);
$server = mark_installed(create_server('own', $allowedEgg));
$sameProvisioner = provisioner();
$duringCreate = fn () => ResourceQuota::query()->where('user_id', $alice->id)->update(['cpu' => 5]);
check('a create is taken back', outcome(fn () => $sameProvisioner->create('new', $allowedEgg, 10, 64, 64, [])), 'quota_exceeded');
node_answers(500);
check('and the next delete of the same request still stops when the node refuses it', [outcome(fn () => $sameProvisioner->delete($server)), $leftBehind()], ['unknown_server_creation_error', [0, ['own'], 1]]);

section('With a replica that is behind');

$mainConnection = DB::getDefaultConnection();
$databaseServer = config("database.connections.$mainConnection");
$splitServer = Arr::only($databaseServer, ['host']);
foreach (['off' => false, 'on' => true] as $setting => $sticky) {
    reset_state(['allowed_eggs' => $usableEggs, 'can_users_delete_servers' => 'true']);
    $server = mark_installed(create_server('old', $allowedEgg));
    config()->set('database.connections.split', ['read' => $splitServer, 'write' => $splitServer, 'sticky' => $sticky] + $databaseServer);
    // Every read on this connection keeps seeing the servers and ports of this moment.
    DB::connection('split')->getReadPdo()->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
    DB::setDefaultConnection('split');
    $giveTo = fn (User $owner): int => DB::connection($mainConnection)->table('servers')->where('id', $server->id)->update(['owner_id' => $owner->id]);
    $outcomes = [
        outcome(fn () => create_server('new1', $allowedEgg)),
        outcome(fn () => create_server('new2', $allowedEgg)),
        outcome(fn () => resize($server, 20, 64, 64)),
    ];
    $giveTo($bob);
    $outcomes[] = outcome(fn () => resize($server, 30, 64, 64));
    $outcomes[] = outcome(fn () => provisioner()->delete($server));
    $giveTo($alice);
    $outcomes[] = outcome(fn () => provisioner()->delete($server));
    DB::setDefaultConnection($mainConnection);
    check("creating, resizing, and deleting work and a former owner is refused, with sticky $setting", $outcomes, ['allowed', 'allowed', 'allowed', 'http 403', 'http 403', 'allowed']);
    check('and leave the right servers', Server::query()->orderBy('id')->pluck('name')->all(), ['new1', 'new2']);
    check('and both locks are free afterwards', array_map(fn (string $name): int => (int) DB::selectOne('SELECT IS_FREE_LOCK(?) AS free', [NamedLock::databaseName($name)])->free, ['pp_placement', 'pp_quota_'.$alice->id]), [1, 1]);
    DB::purge('split');
}

section('Create button');

reset_state(['allowed_eggs' => $usableEggs]);
check('a quota with an allowed egg can open the form', app(QuotaAccess::class)->canChooseAnEgg($alice->id), true);
Filament::setCurrentPanel(Filament::getPanel('app'));
$button = fn (): array => [CreateServerAction::make()->isDisabled(), CreateServerAction::make()->getTooltip()];
check('and the button works', $button(), [false, null]);
create_server('full', $allowedEgg, cpu: 200);
as_user('alice');
check('but not once the quota is used up', $button(), [true, trans('pelican-provisioner::strings.quota_full')]);
remove_all_servers();
ResourceQuota::query()->where('user_id', $alice->id)->update(['egg_mode' => 'overwrite', 'allowed_egg_ids' => json_encode([])]);
as_user('alice');
check('a quota that allows no egg is not offered the form', app(QuotaAccess::class)->canChooseAnEgg($alice->id), false);
check('and its button is off', $button(), [true, $noEggs]);
ResourceQuota::query()->where('user_id', $alice->id)->update(['allowed_egg_ids' => json_encode([$forbiddenEgg])]);
as_user('alice');
check('a quota that adds its own egg is offered the form', app(QuotaAccess::class)->canChooseAnEgg($alice->id), true);
ResourceQuota::query()->where('user_id', $alice->id)->update(['egg_mode' => null, 'allowed_egg_ids' => null]);

section('Enabling the plugin while the panel has cached its components');

reset_state(['allowed_eggs' => $usableEggs]);
$componentCache = config('filament.cache_path');
config()->set('filament.cache_path', '/tmp/provisioner-components');
$startedWithout = fn (string $id): Panel => tap(Panel::make()->id($id))->cacheComponents();
$enable = fn (Panel $panel): Panel => $panel->plugin(new PelicanProvisionerPlugin());
check('the user pages are registered', in_array(CreateServerPage::class, $enable($startedWithout('app'))->getPages(), true), true);
check('and the server pages', in_array(ServerResourcePage::class, $enable($startedWithout('server'))->getPages(), true), true);
check('and the admin pages', in_array(ResourceQuotaResource::class, $enable($startedWithout('admin'))->getResources(), true), true);
check('and the old cache is gone, so the next request finds them too', glob('/tmp/provisioner-components/panels/*.php'), []);
$complete = $enable(Panel::make()->id('app'));
$complete->cacheComponents();
check('a cache that lists the plugin is kept', [$enable($complete)->hasCachedComponents(), is_file($complete->getComponentCachePath())], [true, true]);
$complete->clearCachedComponents();
config()->set('filament.cache_path', $componentCache);

$openServerList = function () use ($alice): string {
    as_user('alice');
    Filament::setCurrentPanel(Filament::getPanel('app'));

    return outcome(fn () => Livewire::actingAs($alice)->test(ListServers::class));
};
$router = app('router');
$routes = $router->getRoutes();
$withoutCreatePage = new ($routes::class)();
foreach ($routes->getRoutes() as $route) {
    if ($route->getName() !== CreateServerPage::getRouteName(Filament::getPanel('app'))) {
        $withoutCreatePage->add($route);
    }
}
$router->setRoutes($withoutCreatePage);
check('the server list opens without the create page', $openServerList(), 'allowed');
$router->setRoutes($routes);

$menuEntries = [
    'admin' => [QuotaBanResource::class => '.index', ResourceQuotaResource::class => '.index'],
    'server' => [ServerResourcePage::class => ''],
];
$ownRoutes = [];
foreach ($menuEntries as $id => $classes) {
    foreach ($classes as $class => $suffix) {
        $ownRoutes[] = (is_subclass_of($class, Page::class) ? $class::getRouteName(Filament::getPanel($id)) : $class::getRouteBaseName(Filament::getPanel($id))).$suffix;
    }
}
$withoutPlugin = new ($routes::class)();
foreach ($routes->getRoutes() as $route) {
    if (!in_array($route->getName(), $ownRoutes, true)) {
        $withoutPlugin->add($route);
    }
}
$inMenu = function () use ($menuEntries): array {
    $shown = [];
    foreach ($menuEntries as $id => $classes) {
        Filament::setCurrentPanel(Filament::getPanel($id));
        foreach (array_keys($classes) as $class) {
            $shown[] = $class::shouldRegisterNavigation();
        }
    }

    return $shown;
};
check('the plugin is in the menus of the admin area and the server', $inMenu(), [true, true, true]);
$router->setRoutes($withoutPlugin);
check('but not while its routes are missing, which would take those pages down', $inMenu(), [false, false, false]);
$router->setRoutes($routes);
Filament::setCurrentPanel(Filament::getPanel('app'));

section('Admin permissions');

reset_state();
$aliceQuota = ResourceQuota::query()->where('user_id', $alice->id)->firstOrFail();
$rootQuota = ResourceQuota::query()->create(['user_id' => $admin->id, 'cpu' => 1, 'memory' => 1, 'disk' => 1, 'server_limit' => 1]);
$abilities = fn (User $user): array => [
    'viewAny' => $user->can('viewAny', ResourceQuota::class),
    'create' => $user->can('create', ResourceQuota::class),
    'update' => $user->can('update', $aliceQuota),
    'delete' => $user->can('delete', $aliceQuota),
];
$qadmin = User::query()->where('username', 'qadmin')->firstOrFail();
check('a view-only role can only list', $abilities($qadmin), ['viewAny' => true, 'create' => false, 'update' => false, 'delete' => false]);
check('no role can do nothing', $abilities($bob), ['viewAny' => false, 'create' => false, 'update' => false, 'delete' => false]);
check('a root admin can do everything', $abilities($admin), ['viewAny' => true, 'create' => true, 'update' => true, 'delete' => true]);

$editor = Role::query()->create(['name' => 'QuotaEditor', 'guard_name' => 'web']);
$editor->givePermissionTo(
    Permission::findOrCreate('create provisionerQuota', 'web'),
    Permission::findOrCreate('update provisionerQuota', 'web'),
    Permission::findOrCreate('delete provisionerQuota', 'web'),
);
$qadmin->syncRoles([$editor]);
app(PermissionRegistrar::class)->forgetCachedPermissions();
$qadmin = User::query()->findOrFail($qadmin->id);
check('an editor can change a normal quota', $qadmin->can('update', $aliceQuota), true);
check('an editor cannot change a root admin quota', $qadmin->can('update', $rootQuota), false);
check('an editor cannot delete a root admin quota', $qadmin->can('delete', $rootQuota), false);
as_user('qadmin');
$editor->givePermissionTo(
    Permission::findOrCreate('create provisionerQuotaBan', 'web'),
    Permission::findOrCreate('delete provisionerQuotaBan', 'web'),
);
app(PermissionRegistrar::class)->forgetCachedPermissions();
$qadmin = User::query()->findOrFail($qadmin->id);
$aliceBan = QuotaBan::query()->create(['user_id' => $alice->id]);
$rootBan = QuotaBan::query()->create(['user_id' => $admin->id]);
check('an editor can lift a normal ban', $qadmin->can('delete', $aliceBan), true);
check('an editor cannot lift a root admin ban', $qadmin->can('delete', $rootBan), false);
check('a root admin can ban anyone', $admin->can('create', QuotaBan::class), true);
as_user('qadmin');
$aliceBan->delete();
$rootBan->delete();
as_user('qadmin');
check('an editor cannot pick a root admin', [AdminAudience::selectableUsers(User::query())->pluck('username')->contains('admin'), AdminAudience::accepts($admin->id)], [false, false]);
check('an editor can pick other users', AdminAudience::selectableUsers(User::query())->pluck('username')->contains('alice'), true);
$helper = Role::query()->create(['name' => 'Helper', 'guard_name' => 'web']);
$helper->givePermissionTo(Permission::findOrCreate('create provisionerQuota', 'web'));
$stronger = Role::query()->create(['name' => 'Stronger', 'guard_name' => 'web']);
$stronger->givePermissionTo(Permission::findOrCreate('delete user', 'web'));
$bob->syncRoles([$helper]);
$alice->syncRoles([$helper, $stronger]);
app(PermissionRegistrar::class)->forgetCachedPermissions();
as_user('qadmin');
// Panels before 1.0.1 only protect root administrators.
$protects = method_exists(User::class, 'holdsPermissionsOf');
$offered = AdminAudience::selectableUsers(User::query())->pluck('username');
check('an editor is not offered a user with a stronger role', [$offered->contains('alice'), AdminAudience::accepts($alice->id)], [!$protects, !$protects]);
check('but still one with a weaker role', [$offered->contains('bob'), AdminAudience::accepts($bob->id)], [true, true]);
$bob->syncRoles([]);
$alice->syncRoles([]);
$helper->delete();
$stronger->delete();
app(PermissionRegistrar::class)->forgetCachedPermissions();
as_user('qadmin');
check('an editor who cannot list users sees no emails', AdminAudience::canSeeEmails(), false);
as_user('admin');
check('a root admin can pick anyone', AdminAudience::selectableUsers(User::query())->pluck('username')->contains('admin'), true);
check('a root admin sees emails', AdminAudience::canSeeEmails(), true);
$rootQuota->delete();
$editor->givePermissionTo(Permission::findOrCreate('viewList provisionerQuota', 'web'), Permission::findOrCreate('viewList provisionerQuotaBan', 'web'));
app(PermissionRegistrar::class)->forgetCachedPermissions();
$offeredOnUserPage = function (User $owner): array {
    $actor = as_user('qadmin');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $opens = fn (string $action): bool => (array) Livewire::actingAs($actor)->test(ResourceQuotaRelationManager::class, ['ownerRecord' => $owner, 'pageClass' => EditUser::class])
        ->call('mountAction', $action, [], ['table' => true])
        ->get('mountedActions') !== [];

    return [$opens('create'), $opens('ban')];
};
check('an editor can add a quota or a ban on the page of a normal user', $offeredOnUserPage($bob), [true, true]);
check('but not on the page of a root admin', $offeredOnUserPage($admin), [false, false]);
$lastEntry = (int) ActivityLog::query()->max('id');
/** Whether the page offers to lift the ban, and whether the user is still banned after trying. */
$liftOnUserPage = function (User $owner, string $pageClass): array {
    QuotaBan::query()->firstOrCreate(['user_id' => $owner->id]);
    $page = Livewire::actingAs(as_user('qadmin'))->test(ResourceQuotaRelationManager::class, ['ownerRecord' => $owner, 'pageClass' => $pageClass])
        ->call('mountAction', 'lift', [], ['table' => true]);
    $offered = (array) $page->get('mountedActions') !== [];
    $page->call('callMountedAction');
    $banned = QuotaBan::query()->where('user_id', $owner->id)->exists();
    QuotaBan::query()->where('user_id', $owner->id)->delete();

    return [$offered, $banned];
};
check('an editor can lift the ban of a normal user there', [$liftOnUserPage($bob, EditUser::class), $liftOnUserPage($bob, ViewUser::class)], [[true, false], [true, false]]);
check('but not the ban of a root admin', [$liftOnUserPage($admin, EditUser::class), $liftOnUserPage($admin, ViewUser::class)], [[false, true], [false, true]]);
ActivityLog::query()->where('id', '>', $lastEntry)->delete();
/** What the user field of the create form finds for a name and for an email address. */
$usersFound = function (string $username, string $list): array {
    $actor = as_user($username);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $field = Livewire::actingAs($actor)->test($list)
        ->call('mountAction', 'create', [], ['table' => true])
        ->instance()->getSchema('mountedActionSchema0')->getComponentByStatePath('user_id');

    return [array_values($field->getSearchResults('bob')), array_values($field->getSearchResults('bob@integration'))];
};
foreach (['quota' => ManageResourceQuotas::class, 'ban' => ManageQuotaBans::class] as $form => $list) {
    check("the $form form shows no emails to an editor who cannot list users and does not search them", $usersFound('qadmin', $list), [['bob'], []]);
    check("but the $form form does for a root admin", $usersFound('admin', $list), array_fill(0, 2, ['bob (bob@integration.test)']));
}
$qadmin->syncRoles([Role::query()->where('name', 'QuotaViewer')->firstOrFail()]);
$editor->delete();
app(PermissionRegistrar::class)->forgetCachedPermissions();
as_user('qadmin');
check('a view-only role sees the quota there and can add nothing', [ResourceQuotaRelationManager::canViewForRecord($bob, EditUser::class), $offeredOnUserPage($bob)], [true, [false, false]]);
as_user('bob');
check('and without a role the quota is not shown', ResourceQuotaRelationManager::canViewForRecord($bob, EditUser::class), false);
Filament::setCurrentPanel(Filament::getPanel('app'));

section('Administrators limited to some nodes');

reset_state();
$lastEntry = (int) ActivityLog::query()->max('id');
$limited = Role::query()->create(['name' => 'LimitedEditor', 'guard_name' => 'web']);
foreach (['viewList', 'view', 'create', 'update', 'delete'] as $ability) {
    $limited->givePermissionTo(Permission::findOrCreate("$ability provisionerQuota", 'web'));
}
NodeRole::query()->insert(['role_id' => $limited->id, 'node_id' => $publicNode]);
User::query()->where('username', 'qadmin')->firstOrFail()->syncRoles([$limited]);
app(PermissionRegistrar::class)->forgetCachedPermissions();

$submit = function (string $username, string $action, array $values, ?ResourceQuota $record = null, string $list = ManageResourceQuotas::class): array {
    $actor = as_user($username);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $page = Livewire::actingAs($actor)->test($list)
        ->call('mountAction', $action, [], ['table' => true, ...($record === null ? [] : ['recordKey' => (string) $record->id])]);

    foreach ($values as $field => $value) {
        $page->set('mountedActions.0.data.'.$field, $value);
    }

    $page->call('callMountedAction');

    return $page->errors()->all();
};
$nodesOf = fn (User $user): array => ResourceQuota::query()->where('user_id', $user->id)->get(['node_mode', 'allowed_node_ids', 'cpu'])
    ->map(fn (ResourceQuota $quota): array => [$quota->node_mode, $quota->allowed_node_ids, $quota->cpu])->all();
$limits = ['user_id' => $bob->id, 'cpu' => 10, 'memory' => 64, 'disk' => 64, 'server_limit' => 1, 'node_mode' => 'overwrite'];

$refused = $submit('qadmin', 'create', [...$limits, 'allowed_node_ids' => [$untaggedNode]]);
check('a node outside the role is refused', [$refused !== [], $nodesOf($bob)], [true, []]);
$submit('qadmin', 'create', [...$limits, 'allowed_node_ids' => [$publicNode]]);
check('a node inside the role is saved', $nodesOf($bob), [['overwrite', [$publicNode], 10]]);
$quota = ResourceQuota::query()->where('user_id', $bob->id)->firstOrFail();
$submit('qadmin', 'edit', ['allowed_node_ids' => [$publicNode, $untaggedNode]], $quota);
check('and an edit cannot add one outside it', $nodesOf($bob), [['overwrite', [$publicNode], 10]]);

$submit('admin', 'edit', ['node_mode' => 'negative', 'allowed_node_ids' => [$publicNode, $untaggedNode]], $quota->refresh());
check('a root admin can name every node', $nodesOf($bob), [['negative', [$publicNode, $untaggedNode], 10]]);
$submit('qadmin', 'edit', ['node_mode' => 'additive', 'allowed_node_ids' => [$publicNode], 'cpu' => 20], $quota->refresh());
check('a limited editor can change its limits but not its nodes', $nodesOf($bob), [['negative', [$publicNode, $untaggedNode], 20]]);
$submit('qadmin', 'edit', ['cpu' => 30], $quota->refresh());
check('also when they do not touch the node list', $nodesOf($bob), [['negative', [$publicNode, $untaggedNode], 30]]);
$submit('admin', 'edit', ['node_mode' => 'additive', 'allowed_node_ids' => [$untaggedNode]], $quota->refresh());
check('a root admin can still change them', $nodesOf($bob), [['additive', [$untaggedNode], 30]]);

$mayDelete = fn (string $username): bool => as_user($username)->can('delete', ResourceQuota::query()->where('user_id', $bob->id)->firstOrFail());
check('only a root admin can delete an override that names a hidden node', [$mayDelete('qadmin'), $mayDelete('admin')], [false, true]);
$submit('admin', 'edit', ['node_mode' => null], $quota->refresh());
check('removing the node mode also removes its nodes', $nodesOf($bob), [[null, null, 30]]);
check('and then the limited editor can delete it', $mayDelete('qadmin'), true);
// Rows from older versions can still carry such a list.
ResourceQuota::query()->whereKey($quota->id)->update(['allowed_node_ids' => json_encode([$untaggedNode])]);
$submit('qadmin', 'edit', ['node_mode' => 'overwrite', 'allowed_node_ids' => [$publicNode]], $quota->refresh());
check('or choose their own nodes, even over an old list without a mode', $nodesOf($bob), [['overwrite', [$publicNode], 30]]);

$quota->delete();
$limited->givePermissionTo(Permission::findOrCreate('viewList provisionerQuotaBan', 'web'), Permission::findOrCreate('create provisionerQuotaBan', 'web'));
$elsewhere = Role::query()->create(['name' => 'Elsewhere', 'guard_name' => 'web']);
$elsewhere->givePermissionTo(Permission::findOrCreate('viewList provisionerQuota', 'web'));
NodeRole::query()->insert(['role_id' => $elsewhere->id, 'node_id' => $untaggedNode]);
$bob->syncRoles([$elsewhere]);
app(PermissionRegistrar::class)->forgetCachedPermissions();
// The user list still offers this user, so only the rule of the form refuses. Panels before 1.0.1 do not protect them.
$cannotTarget = [trans('pelican-provisioner::strings.admin.cannot_target')];
check('a limited editor cannot give a quota or a ban to a user whose role covers another node', [
    $submit('qadmin', 'create', Arr::except($limits, 'node_mode')),
    $submit('qadmin', 'create', ['user_id' => $bob->id], list: ManageQuotaBans::class),
    ResourceQuota::query()->where('user_id', $bob->id)->count(),
    QuotaBan::query()->where('user_id', $bob->id)->count(),
], $protects ? [$cannotTarget, $cannotTarget, 0, 0] : [[], [], 1, 1]);
ResourceQuota::query()->where('user_id', $bob->id)->delete();
QuotaBan::query()->where('user_id', $bob->id)->delete();
$bob->syncRoles([]);
$elsewhere->delete();
User::query()->where('username', 'qadmin')->firstOrFail()->syncRoles([Role::query()->where('name', 'QuotaViewer')->firstOrFail()]);
$limited->delete();
ActivityLog::query()->where('id', '>', $lastEntry)->delete();
app(PermissionRegistrar::class)->forgetCachedPermissions();
Filament::setCurrentPanel(Filament::getPanel('app'));

section('Saving settings');

reset_state();
$environmentFile = app()->environmentFilePath();
$plugin = new PelicanProvisionerPlugin();
$form = [
    'database_limit' => '0',
    'allocation_limit' => '0',
    'backup_limit' => '0',
    'can_users_update_servers' => true,
    'can_users_delete_servers' => false,
    'allow_all_eggs' => false,
    'deployment_tags' => ['user_creatable_servers'],
    'deployment_ports' => [],
    'allowed_eggs' => [$allowedEgg],
];
$before = file_get_contents($environmentFile);
check('a tag with $ does not throw', outcome(fn () => $plugin->saveSettings(['deployment_tags' => ['${APP_KEY}']] + $form)), 'allowed');
check('and writes nothing', file_get_contents($environmentFile), $before);
check('valid settings save', outcome(fn () => $plugin->saveSettings($form)), 'allowed');
$written = Dotenv::parse((string) file_get_contents($environmentFile));
check('and reach the environment file', [$written['PROVISIONER_ALLOWED_EGGS'] ?? null, $written['PROVISIONER_ALLOW_ALL_EGGS'] ?? null], [(string) $allowedEgg, 'false']);

// Every process saves and prints the title and text of each notification. The variables of this process are left out, because it has loaded the environment file.
$saveInProcess = function (array $values, array $environment = []) use ($form): array {
    $code = 'require $argv[1]; $plugin = new PelicanProvisioner\PelicanProvisionerPlugin();'
        .'foreach (json_decode($argv[2], true) as $form) { $plugin->saveSettings($form); }'
        .'$mailbox = app(Filament\Notifications\NotificationMailbox::class); $mailbox->flush();'
        .'echo json_encode(array_map(fn (array $shown): array => [$shown["title"], $shown["body"]], array_values($mailbox->pull())));';
    $process = new Process(
        [PHP_BINARY, '-r', $code, '--', __DIR__.'/bootstrap.php', json_encode(array_map(fn (array $change): array => $change + $form, $values))],
        env: $environment + array_fill_keys(array_filter(array_keys(getenv()), fn (string $name): bool => str_starts_with($name, 'PROVISIONER_')), false),
    );

    return (array) json_decode($process->mustRun()->getOutput(), true);
};
$saved = [trans('pelican-provisioner::strings.notifications.settings_saved'), null];
$overridden = fn (string $variables): array => [
    trans('pelican-provisioner::strings.notifications.settings_overridden'),
    trans('pelican-provisioner::strings.notifications.settings_overridden_help', ['variables' => $variables]),
];
check('a changed value from the environment file saves without a warning', $saveInProcess([['database_limit' => '4']]), [$saved]);
check('and again in another process, twice', $saveInProcess([['database_limit' => '5'], ['database_limit' => '6']]), [$saved, $saved]);
check('a variable of the server environment is named', $saveInProcess([['database_limit' => '7']], ['PROVISIONER_CAN_USERS_DELETE_SERVERS' => 'true', 'PROVISIONER_BACKUP_LIMIT' => '2']), [$overridden('PROVISIONER_BACKUP_LIMIT, PROVISIONER_CAN_USERS_DELETE_SERVERS')]);
check('and does not matter while it equals the saved value', $saveInProcess([['database_limit' => '7']], ['PROVISIONER_CAN_USERS_DELETE_SERVERS' => 'false']), [$saved]);

$before = file_get_contents($environmentFile);
$submitSettings = function (array $values, array $stored = []) use ($admin, $environmentFile, $before): array {
    reset_state($stored);
    as_user('admin');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $page = Livewire::actingAs($admin)->test(ListPlugins::class);
    // rc.2 calls the action exclude_settings.
    $page->call('mountAction', $page->instance()->getTable()->getAction('settings') === null ? 'exclude_settings' : 'settings', [], ['table' => true, 'recordKey' => 'pelican-provisioner']);

    foreach ($values as $field => $value) {
        $page->set('mountedActions.0.data.'.$field, $value);
    }

    $page->call('callMountedAction');
    $errors = $page->errors()->toArray();

    return [
        Str::afterLast((string) array_key_first($errors), '.'),
        array_values($errors)[0][0] ?? '',
        count((array) $page->get('mountedActions')) === 1 && $page->get('mountedActions.0.data.database_limit') === 7,
        file_get_contents($environmentFile) === $before,
    ];
};
$refusal = fn (string $field, string $message): array => [$field, trans("pelican-provisioner::strings.settings.$message"), true, true];
check('an invalid port marks its field and keeps the form open', $submitSettings(['database_limit' => 7, 'deployment_ports' => ['80-90']]), $refusal('deployment_ports', 'deployment_ports_invalid'));
check('and so does an invalid tag', $submitSettings(['database_limit' => 7, 'deployment_tags' => ['a$b']]), $refusal('deployment_tags', 'deployment_tags_invalid'));
check('and a tag the environment would read as no tag', $submitSettings(['database_limit' => 7, 'deployment_tags' => ['empty']]), $refusal('deployment_tags', 'deployment_tags_invalid'));
check('and emptying a list that cannot be read', $submitSettings(['database_limit' => 7], ['deployment_tags' => null]), $refusal('deployment_tags', 'list_unreadable'));
check('valid tags and ports still save from the form', $submitSettings(['database_limit' => 7, 'deployment_tags' => ['empty', 'eu'], 'deployment_ports' => ['25565', '25570-25575']]), ['', '', false, false]);
$written = Dotenv::parse((string) file_get_contents($environmentFile));
check('and reach the environment file as entered', [$written['PROVISIONER_DEPLOYMENT_TAGS'] ?? null, $written['PROVISIONER_DEPLOYMENT_PORTS'] ?? null], ['empty,eu', '25565,25570-25575']);
file_put_contents($environmentFile, $before);
$quotaErrors = function (array $values) use ($admin): array {
    reset_state();
    as_user('admin');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $page = Livewire::actingAs($admin)->test(ListPlugins::class);
    $page->call('mountAction', $page->instance()->getTable()->getAction('settings') === null ? 'exclude_settings' : 'settings', [], ['table' => true, 'recordKey' => 'pelican-provisioner']);

    foreach (['default_cpu', 'default_memory', 'default_disk', 'default_server_limit'] as $index => $field) {
        $page->set('mountedActions.0.data.'.$field, $values[$index]);
    }

    return collect($page->call('callMountedAction')->errors()->toArray())
        ->mapWithKeys(fn (array $messages, string $key): array => [Str::afterLast($key, '.') => $messages])->all();
};
$incomplete = [trans('pelican-provisioner::strings.settings.default_quota_incomplete')];
$amount = fn (int $min): array => [trans('pelican-provisioner::strings.settings.default_quota_amount', ['min' => $min, 'max' => ResourceAmounts::ABSOLUTE_MAX])];
$tooMuch = (string) (ResourceAmounts::ABSOLUTE_MAX + 1);
check('an empty default limit marks only itself', $quotaErrors(['', '1024', '4096', '2']), ['default_cpu' => $incomplete]);
check('a fraction marks only its own field', $quotaErrors(['100', '1.5', '4096', '2']), ['default_memory' => $amount(1)]);
check('zero is refused for a resource and allowed for servers', $quotaErrors(['100', '1024', '0', '0']), ['default_disk' => $amount(1)]);
check('an amount above the maximum marks its field', $quotaErrors(['100', $tooMuch, '4096', $tooMuch]), ['default_memory' => $amount(1), 'default_server_limit' => $amount(0)]);
check('four empty limits still save', $quotaErrors(['', '', '', '']), []);
check('and so do four valid ones', $quotaErrors(['100', '1024', (string) ResourceAmounts::ABSOLUTE_MAX, '0']), []);
file_put_contents($environmentFile, $before);
$savedDefault = function (array $stored) use ($environmentFile, $before, $submitSettings): array {
    $keys = ['default_cpu', 'default_memory', 'default_disk', 'default_server_limit'];
    $result = $submitSettings(['database_limit' => 7], array_combine($keys, $stored));
    $written = Dotenv::parse((string) file_get_contents($environmentFile));
    file_put_contents($environmentFile, $before);

    return [$result[1], $written['PROVISIONER_DATABASE_LIMIT'] ?? null, array_map(fn (string $key): ?string => $written[strtoupper(str_replace('default', 'PROVISIONER_GRANT', $key))] ?? null, $keys)];
};
$largest = (string) ResourceAmounts::ABSOLUTE_MAX;
check('a default from before the maximum was lowered does not block other settings', $savedDefault(['400', '4294967295', '4294967295', '0']), ['', '7', ['400', $largest, $largest, '0']]);
check('and a smaller one stays as it is', $savedDefault(['400', '4096', '10240', '2']), ['', '7', ['400', '4096', '10240', '2']]);
check('and so does an empty one', $savedDefault(['', '', '', '']), ['', '7', ['', '', '', '']]);
$manyEggs = [];
foreach (range(1, 150) as $number) {
    $egg = Egg::query()->findOrFail($allowedEgg)->replicate()->forceFill(['uuid' => (string) Str::uuid(), 'name' => "Many $number"]);
    $egg->save();
    $manyEggs[] = (int) $egg->id;
}
check('more than 100 eggs save from the form', $submitSettings(['database_limit' => 7, 'allowed_eggs' => $manyEggs]), ['', '', false, false]);
$written = Dotenv::parse((string) file_get_contents($environmentFile));
check('and read back complete', (new SettingsSanitizer())->eggs($written['PROVISIONER_ALLOWED_EGGS'] ?? null), $manyEggs);
file_put_contents($environmentFile, $before);
[$field, , $open, $unchanged] = $submitSettings(['database_limit' => 7, 'allowed_eggs' => array_fill(0, SettingsSanitizer::EGG_LIMIT + 1, $allowedEgg)]);
check('too many eggs mark the field and keep the form open', [$field, $open, $unchanged], ['allowed_eggs', true, true]);
Egg::query()->whereKey($manyEggs)->delete();
$longest = range(2_147_483_647 - SettingsSanitizer::EGG_LIMIT + 1, 2_147_483_647);
$plugin->saveSettings(['allowed_eggs' => $longest] + $form);
$written = Dotenv::parse((string) file_get_contents($environmentFile));
check('the longest possible egg list reads back complete', (new SettingsSanitizer())->eggs($written['PROVISIONER_ALLOWED_EGGS'] ?? null) === $longest, true);
file_put_contents($environmentFile, $before);
reset_state();
Filament::setCurrentPanel(Filament::getPanel('app'));

$original = app()->environmentFile();
app()->loadEnvironmentFrom('.env.does-not-exist');
check('a failed write is reported instead of thrown', outcome(fn () => $plugin->saveSettings($form)), 'allowed');
app()->loadEnvironmentFrom($original);

section('Forms that name a deleted egg or node');

$lastEntry = (int) ActivityLog::query()->max('id');
$deletedEgg = Egg::query()->findOrFail($optionalEgg)->replicate()->forceFill(['uuid' => (string) Str::uuid(), 'name' => 'Deleted egg']);
$deletedEgg->save();
$deletedNode = Node::query()->findOrFail($publicNode)->replicate(['uuid', 'daemon_token_id', 'daemon_token'])->forceFill(['name' => 'Deleted node']);
$deletedNode->save();
[$deletedEgg, $deletedNode] = [(int) $deletedEgg->id, (int) $deletedNode->id];
Egg::query()->whereKey($deletedEgg)->delete();
Node::query()->whereKey($deletedNode)->delete();

$storedSettings = [
    'allowed_eggs' => "$allowedEgg,$deletedEgg", 'allow_all_eggs' => 'true', 'database_limit' => '6', 'allocation_limit' => '4', 'backup_limit' => '3', 'subdomain_limit' => '5',
    'can_users_update_servers' => 'false', 'can_users_delete_servers' => 'true', 'deployment_tags' => 'eu', 'deployment_ports' => '25565,25570-25575',
    'default_cpu' => '150', 'default_memory' => '1024', 'default_disk' => '4096', 'default_server_limit' => '2',
];
$saveSettings = function (array $stored, string $edited) use ($admin, $environmentFile): array {
    $environment = (string) file_get_contents($environmentFile);
    reset_state($stored);
    as_user('admin');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $page = Livewire::actingAs($admin)->test(ListPlugins::class);
    // rc.2 calls the action exclude_settings.
    $page->call('mountAction', $page->instance()->getTable()->getAction('settings') === null ? 'exclude_settings' : 'settings', [], ['table' => true, 'recordKey' => 'pelican-provisioner'])
        ->set("mountedActions.0.data.$edited", 7)
        ->call('callMountedAction');
    $written = Dotenv::parse((string) file_get_contents($environmentFile));
    file_put_contents($environmentFile, $environment);
    unset($stored['allowed_eggs'], $stored[$edited]);
    $lost = array_filter($stored, fn (string $value, string $name): bool => ($written['PROVISIONER_'.strtoupper(str_replace('default_', 'grant_', $name))] ?? null) !== $value, ARRAY_FILTER_USE_BOTH);

    return [[$page->errors()->keys(), $written['PROVISIONER_'.strtoupper($edited)] ?? null, $written['PROVISIONER_ALLOWED_EGGS'] ?? null], $lost];
};
[$saved, $lost] = $saveSettings($storedSettings, 'database_limit');
// A switch that the form does not get is saved as off, so each one is also saved the other way round. The subdomain limit has a field only next to its plugin.
Plugin::query()->insert(['id' => 'subdomains', 'name' => 'Subdomains', 'category' => 'plugin', 'status' => 'enabled']);
[$savedAgain, $lostAgain] = $saveSettings(['allow_all_eggs' => 'false', 'can_users_update_servers' => 'true', 'can_users_delete_servers' => 'false'] + $storedSettings, 'backup_limit');
Plugin::query()->whereKey('subdomains')->delete();
check('the settings still save, without the deleted egg', [$saved, $savedAgain], [[[], '7', (string) $allowedEgg], [[], '7', (string) $allowedEgg]]);
check('and keep every value that was not touched', [$lost, $lostAgain], [[], []]);

$saveOverride = function (array $columns, string $page, array $parameters = []) use ($admin, $alice): array {
    reset_state();
    $quota = ResourceQuota::query()->where('user_id', $alice->id)->firstOrFail();
    ResourceQuota::query()->whereKey($quota->id)->update($columns);
    as_user('admin');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $form = Livewire::actingAs($admin)->test($page, $parameters)
        ->call('mountAction', 'edit', [], ['table' => true, 'recordKey' => (string) $quota->id])
        ->set('mountedActions.0.data.cpu', 150)
        ->call('callMountedAction');
    $quota->refresh();

    return [$form->errors()->keys(), $quota->cpu, $quota->egg_mode, $quota->allowed_egg_ids, $quota->node_mode, $quota->allowed_node_ids];
};
$stale = [
    'egg_mode' => 'negative', 'allowed_egg_ids' => json_encode([$forbiddenEgg, $deletedEgg, $allowedEgg]),
    'node_mode' => 'additive', 'allowed_node_ids' => json_encode([$privateNode, $deletedNode]),
];
$cleaned = [[], 150, 'negative', [$forbiddenEgg, $allowedEgg], 'additive', [$privateNode]];
check('an override still saves, without the deleted egg and node', $saveOverride($stale, ManageResourceQuotas::class), $cleaned);
check('and so does the one on the user page', $saveOverride($stale, ResourceQuotaRelationManager::class, ['ownerRecord' => $alice, 'pageClass' => EditUser::class]), $cleaned);
$listed = $saveOverride(['server_limit' => null], ManageResourceQuotas::class);
$limitListed = ResourceQuota::query()->where('user_id', $alice->id)->value('server_limit');
$onUserPage = $saveOverride(['server_limit' => null], ResourceQuotaRelationManager::class, ['ownerRecord' => $alice, 'pageClass' => EditUser::class]);
$limitOnUserPage = ResourceQuota::query()->where('user_id', $alice->id)->value('server_limit');
check('an override without a server limit can be edited and stays unlimited', [array_slice($listed, 0, 2), $limitListed, array_slice($onUserPage, 0, 2), $limitOnUserPage], [[[], 150], 0, [[], 150], 0]);
$createOverride = fn (string $page, array $parameters = []): array => Livewire::actingAs(as_user('admin'))->test($page, $parameters)
    ->call('mountAction', 'create', [], ['table' => true])
    ->call('callMountedAction')
    ->errors()->keys();
check('a new override still needs a server limit', [
    in_array('mountedActions.0.data.server_limit', $createOverride(ManageResourceQuotas::class), true),
    in_array('mountedActions.0.data.server_limit', $createOverride(ResourceQuotaRelationManager::class, ['ownerRecord' => $bob, 'pageClass' => EditUser::class]), true),
], [true, true]);
check('a replace list that named only deleted entries is saved empty', $saveOverride([
    'egg_mode' => 'overwrite', 'allowed_egg_ids' => json_encode([$deletedEgg]),
    'node_mode' => 'overwrite', 'allowed_node_ids' => json_encode([$deletedNode]),
], ManageResourceQuotas::class), [[], 150, 'overwrite', [], 'overwrite', []]);
config()->set('pelican-provisioner.allow_all_eggs', 'true');
as_user('alice');
check('and still allows no egg', $createOn('de1', $allowedEgg, $publicNode), 'egg_not_allowed');
ResourceQuota::query()->where('user_id', $alice->id)->update(['egg_mode' => null, 'allowed_egg_ids' => null]);
as_user('alice');
check('and no node', $createOn('de2', $allowedEgg, $publicNode), 'node_not_allowed');
$raced = false;
QuotaBan::creating(function (QuotaBan $ban) use (&$raced, $bob): void {
    if (!$raced && $ban->user_id === $bob->id) {
        $raced = true;
        DB::table('provisioner_quota_bans')->insert(['user_id' => $bob->id, 'created_at' => now(), 'updated_at' => now()]);
    }
});
check('two administrators can ban the same user at the same moment', [
    outcome(fn () => Livewire::actingAs(as_user('admin'))->test(ResourceQuotaRelationManager::class, ['ownerRecord' => $bob, 'pageClass' => EditUser::class])->call('mountAction', 'ban', [], ['table' => true])->call('callMountedAction')),
    $raced,
    QuotaBan::query()->where('user_id', $bob->id)->count(),
], ['allowed', true, 1]);
$userErrors = fn (string $page, User $user): array => Livewire::actingAs(as_user('admin'))->test($page)
    ->call('mountAction', 'create', [], ['table' => true])
    ->set('mountedActions.0.data.user_id', $user->id)
    ->call('callMountedAction')
    ->errors()->get('mountedActions.0.data.user_id');
check('a second override for a user is refused in plain words', $userErrors(ManageResourceQuotas::class, $alice), ['This user already has an override.']);
check('and so is a second ban', $userErrors(ManageQuotaBans::class, $bob), ['This user is already banned.']);
ActivityLog::query()->where('id', '>', $lastEntry)->delete();
reset_state();
Filament::setCurrentPanel(Filament::getPanel('app'));

section('Default quota');

$default = ['default_cpu' => '150', 'default_memory' => '1024', 'default_disk' => '4096', 'default_server_limit' => '2'];

reset_state(['allowed_eggs' => $usableEggs] + $default);
$newcomer = app(UserCreationService::class)->handle(['email' => 'newcomer@integration.test', 'username' => 'newcomer', 'password' => Str::random(32)]);
check('a new account stores no override', ResourceQuota::query()->where('user_id', $newcomer->id)->exists(), false);
as_user('newcomer');
check('and can create a server from the default', outcome(fn () => create_server('newcomer-server', $allowedEgg)), 'allowed');
Artisan::call('p:user:make', ['--email' => 'cli@integration.test', '--username' => 'cliuser', '--password' => Str::random(32), '--admin' => 0]);
$cliUser = User::query()->where('username', 'cliuser')->firstOrFail();
check('an account made on the command line stores no override', ResourceQuota::query()->where('user_id', $cliUser->id)->exists(), false);
as_user('cliuser');
check('and can create from the default too', outcome(fn () => create_server('cli-server', $allowedEgg)), 'allowed');
check('an account that already existed stores no override', ResourceQuota::query()->where('user_id', $bob->id)->exists(), false);
as_user('bob');
check('and can create from the default', outcome(fn () => create_server('bob-default', $allowedEgg)), 'allowed');

reset_state(['allowed_eggs' => $usableEggs]);
$plain = app(UserCreationService::class)->handle(['email' => 'plain@integration.test', 'username' => 'plainuser', 'password' => Str::random(32)]);
check('with no saved default a new account stores no override', ResourceQuota::query()->where('user_id', $plain->id)->exists(), false);
as_user('plainuser');
check('and cannot create', outcome(fn () => create_server('plain-server', $allowedEgg)), 'forbidden');

reset_state(['allowed_eggs' => $usableEggs] + $default);
QuotaBan::query()->create(['user_id' => $bob->id]);
as_user('bob');
check('a ban blocks the default', outcome(fn () => create_server('bob-banned', $allowedEgg)), 'forbidden');
QuotaBan::query()->create(['user_id' => $alice->id]);
as_user('alice');
check('a ban blocks an override', outcome(fn () => create_server('alice-banned', $allowedEgg)), 'forbidden');
QuotaBan::query()->where('user_id', $alice->id)->delete();
as_user('alice');
check('lifting the ban restores the override', outcome(fn () => create_server('alice-restored', $allowedEgg)), 'allowed');
ResourceQuota::query()->where('user_id', $alice->id)->delete();
as_user('alice');
check('deleting an override falls back to the default', outcome(fn () => create_server('alice-fallback', $allowedEgg)), 'allowed');

reset_state();
foreach (['newcomer', 'cliuser', 'plainuser'] as $username) {
    User::query()->where('username', $username)->first()?->delete();
}

section('Largest limits an admin can enter');

reset_state();
as_user('admin');
Filament::setCurrentPanel(Filament::getPanel('admin'));
$enterQuota = fn (int $amount) => Livewire::actingAs($admin)->test(ManageResourceQuotas::class)
    ->call('loadTable')
    ->mountAction(TestAction::make('create')->table())
    ->set('mountedActions.0.data.user_id', $qadmin->id)
    ->set('mountedActions.0.data.cpu', $amount)
    ->set('mountedActions.0.data.memory', $amount)
    ->set('mountedActions.0.data.disk', $amount)
    ->set('mountedActions.0.data.server_limit', $amount)
    ->call('callMountedAction');
$refused = [];
check('a limit PostgreSQL cannot store does not throw', outcome(function () use ($enterQuota, &$refused): void {
    $refused = array_keys($enterQuota(2_147_483_648)->errors()->toArray());
}), 'allowed');
check('and is refused on every field', array_map(fn (string $field): string => Str::afterLast($field, '.'), $refused), ['cpu', 'memory', 'disk', 'server_limit']);
check('and the text names the largest limit', in_array('Enter a whole number from 0 to 2147483647.', Arr::flatten($enterQuota(4_294_967_296)->errors()->toArray()), true), true);
check('and stores nothing', ResourceQuota::query()->where('user_id', $qadmin->id)->exists(), false);
check('the largest limit is stored', [outcome(fn () => $enterQuota(2_147_483_647)), ResourceQuota::query()->where('user_id', $qadmin->id)->value('memory')], ['allowed', 2_147_483_647]);
ResourceQuota::query()->where('user_id', $qadmin->id)->delete();

$amounts = ['cpu', 'memory', 'disk', 'server_limit'];
$oldQuota = ResourceQuota::query()->where('user_id', $alice->id)->firstOrFail();
$editOldQuota = function (array $page, array $changes) use ($admin, $amounts, $oldQuota): array {
    $oldQuota->update(array_fill_keys($amounts, 4_294_967_295) + ['allow_all_eggs' => false]);
    $form = Livewire::actingAs($admin)->test(...$page)
        ->call('loadTable')
        ->mountAction(TestAction::make('edit')->table($oldQuota));

    foreach ($changes as $field => $value) {
        $form->set("mountedActions.0.data.$field", $value);
    }

    $form->call('callMountedAction');

    return [
        array_map(fn (string $field): string => Str::afterLast($field, '.'), array_keys($form->errors()->toArray())),
        array_values($oldQuota->refresh()->only($amounts)),
    ];
};
foreach ([
    'quota list' => [ManageResourceQuotas::class],
    'user page' => [ResourceQuotaRelationManager::class, ['ownerRecord' => $alice, 'pageClass' => EditUser::class]],
] as $place => $page) {
    check("amounts from an older version may stay when edited on the $place", $editOldQuota($page, ['cpu' => 100]), [[], [100, 4_294_967_295, 4_294_967_295, 4_294_967_295]]);
    check("but cannot be raised on the $place", $editOldQuota($page, array_fill_keys($amounts, 4_294_967_296)), [$amounts, array_fill(0, 4, 4_294_967_295)]);
}
$oldQuota->update(['memory' => 100]);
check('a smaller amount cannot be raised above the maximum', (function () use ($admin, $oldQuota): array {
    $form = Livewire::actingAs($admin)->test(ManageResourceQuotas::class)
        ->call('loadTable')
        ->mountAction(TestAction::make('edit')->table($oldQuota))
        ->set('mountedActions.0.data.memory', 2_147_483_648)
        ->call('callMountedAction');

    return [count($form->errors()), $oldQuota->refresh()->memory];
})(), [1, 100]);

section('Create form, used normally');

$openCreateForm = function (int $eggId, string $name) use ($alice) {
    as_user('alice');
    Filament::setCurrentPanel(Filament::getPanel('app'));

    return Livewire::actingAs($alice)->test(CreateServerPage::class)
        ->set('data.name', $name)
        ->set('data.egg_id', $eggId)
        ->set('data.cpu', 10)
        ->set('data.memory', 64)
        ->set('data.disk', 64);
};
$rowKey = function ($page, string $environmentName): int|string {
    foreach ((array) $page->get('data.variables') as $key => $row) {
        if (($row['env_variable'] ?? null) === $environmentName) {
            return $key;
        }
    }

    return 'missing';
};

reset_state(['allowed_eggs' => $usableEggs]);
$page = $openCreateForm($allowedEgg, 'form-defaults');
$buttonClasses = fn (string $html, string $attribute): ?string => preg_match('/<button\b(?=[^>]*'.$attribute.')[^>]*\sclass="([^"]*)"/', $html, $match) === 1 ? $match[1] : null;
check('the create button has the classes of the primary button', $buttonClasses($page->html(), 'wire:click="save"'), $buttonClasses(Blade::render('<x-filament::button>Create</x-filament::button>'), 'type="button"'));
$rows = array_values((array) $page->get('data.variables'));
$rowFields = array_keys($rows[0] ?? []);
sort($rowFields);
check('a row holds only its name and value', $rowFields, ['env_variable', 'variable_value']);
check('the hidden variable is not sent', array_column($rows, 'env_variable'), ['SERVER_JAR', 'BUILD_NUM', 'LOCKED_PATH']);
$page->call('save');
$server = Server::query()->where('name', 'form-defaults')->first();
check('an egg with a number field can be created with its defaults', $server?->name, 'form-defaults');
check('with the number stored as written', $server ? stored_environment($server)['BUILD_NUM'] : null, '1');
check('and the locked field on its default', $server ? stored_environment($server)['LOCKED_PATH'] : null, '/defaults');

reset_state(['allowed_eggs' => $usableEggs]);
$page = $openCreateForm($allowedEgg, 'form-invalid');
$key = $rowKey($page, 'BUILD_NUM');
$page->set("data.variables.$key.variable_value", 'abc')->call('save');
check('the rules from the database refuse a bad value', array_key_exists("data.variables.$key.variable_value", $page->errors()->toArray()), true);
check('and nothing is created', Server::query()->where('name', 'form-invalid')->exists(), false);
$page = $openCreateForm($allowedEgg, 'form-required');
$key = $rowKey($page, 'SERVER_JAR');
$page->set("data.variables.$key.variable_value", '')->call('save');
check('a blank required field is refused in the form', array_keys($page->errors()->toArray()), ["data.variables.$key.variable_value"]);

reset_state(['allowed_eggs' => $usableEggs]);
$locked = EggVariable::query()->where('egg_id', $allowedEgg)->where('env_variable', 'LOCKED_PATH');
$locked->clone()->update(['default_value' => '']);
$page = $openCreateForm($allowedEgg, 'form-locked');
check('a locked required field without a default is not blamed on the user', [notified(fn () => $page->call('save')), $page->errors()->toArray()], [['This egg needs a startup value that you cannot set. Ask an administrator.'], []]);
check('and the panel log names it', substr_count($panelLog(), 'variables the user cannot change: LOCKED_PATH.'), 1);
$locked->clone()->update(['default_value' => '/defaults']);
$page->call('save');
check('and the open form works once the egg has a default', Server::query()->where('name', 'form-locked')->exists(), true);
$page = $openCreateForm($allowedEgg, 'form-new-field');
$hidden->clone()->update(['user_viewable' => true, 'user_editable' => true, 'default_value' => '']);
check('a field the egg got while the form was open is named when it is refused', notified(fn () => $page->call('save')), ['One or more startup variables are invalid. The HIDDEN_TOKEN variable field is required.']);
$hidden->clone()->update(['user_viewable' => false, 'user_editable' => false, 'default_value' => 'hidden-default-secret']);

reset_state(['allowed_eggs' => $usableEggs]);
Node::query()->whereKey($publicNode)->update(['daemon_connect' => 1]);
$page = $openCreateForm($allowedEgg, 'form-silent');
check('the form says that the node did not answer', notified(fn () => $page->call('save')), ['The panel got no answer from the node, so no server was added. Trying again later may help. If it does not, ask an administrator.']);
check('and the message stays until it is closed', notified(fn () => $page->call('save'), 'duration'), ['persistent']);
Node::query()->whereKey($publicNode)->update(['daemon_connect' => 8080]);
$page->call('save');
check('and the open form works once it answers again', Server::query()->where('name', 'form-silent')->exists(), true);

reset_state(['allowed_eggs' => $usableEggs]);
$page = $openCreateForm($optionalEgg, 'form-blank');
$page->call('save');
$server = Server::query()->where('name', 'form-blank')->first();
check('an optional field can stay blank', $server ? stored_environment($server)['OPTIONAL_FLAG'] : null, '');

reset_state(['allowed_eggs' => $usableEggs]);
$page = $openCreateForm($bigNumberEgg, 'form-big');
$key = $rowKey($page, 'STEAM_ID');
$page->set("data.variables.$key.variable_value", '76561198000000001')->call('save');
$server = Server::query()->where('name', 'form-big')->first();
check('a long number keeps every digit', $server ? stored_environment($server)['STEAM_ID'] : null, '76561198000000001');

reset_state(['allowed_eggs' => $usableEggs]);
$page = $openCreateForm($forbiddenEgg, 'form-forbidden');
check('an egg outside the list shows no variables', array_values((array) $page->get('data.variables')), []);

reset_state(['allowed_eggs' => (string) $toggleEgg]);
$page = $openCreateForm($toggleEgg, 'form-toggles');
check('a toggle starts as its default, and a blank default or a select stays as it is', array_column((array) $page->get('data.variables'), 'variable_value', 'env_variable'), [
    'TOGGLE_OFF' => 0, 'TOGGLE_ON' => 1, 'TOGGLE_WORD' => 0, 'TOGGLE_BLANK' => '', 'TOGGLE_LOCKED' => 0, 'CHOICE' => '0', 'TOGGLE_STRING' => 1,
]);
$page->call('save');
$server = Server::query()->where('name', 'form-toggles')->first();
check('and what it shows is stored', $server ? stored_environment($server) : $page->errors()->toArray(), [
    'CHOICE' => '0', 'TOGGLE_BLANK' => '', 'TOGGLE_LOCKED' => '0', 'TOGGLE_OFF' => '0', 'TOGGLE_ON' => '1', 'TOGGLE_STRING' => '1', 'TOGGLE_WORD' => '0',
]);
reset_state(['allowed_eggs' => (string) $toggleEgg]);
$page = $openCreateForm($toggleEgg, 'form-toggled');
$page->set('data.variables.'.$rowKey($page, 'TOGGLE_OFF').'.variable_value', true)->call('save');
$server = Server::query()->where('name', 'form-toggled')->first();
check('a toggle switched on is stored as 1', $server ? stored_environment($server)['TOGGLE_OFF'] : null, '1');
$storedToggle = function (string $name, bool $on) use ($openCreateForm, $rowKey, $toggleEgg): ?string {
    $page = $openCreateForm($toggleEgg, $name);
    $page->set('data.variables.'.$rowKey($page, 'TOGGLE_STRING').'.variable_value', $on)->call('save');
    $server = Server::query()->where('name', $name)->first();

    return $server ? stored_environment($server)['TOGGLE_STRING'] : null;
};
check('a toggle that also has the rule string can be switched on and off', [$storedToggle('form-string-on', true), $storedToggle('form-string-off', false)], ['1', '0']);

reset_state(['allowed_eggs' => $usableEggs]);
ResourceQuota::query()->where('user_id', $alice->id)->update(['cpu' => 0]);
$page = $openCreateForm($allowedEgg, 'form-unlimited')->set('data.cpu', 0);
$unlimitedHelp = 'Your quota sets no limit here. 0 means unlimited.';
check('only a field without a limit says that 0 means unlimited', [substr_count($page->html(), $unlimitedHelp), substr_count($page->html(), 'You can use at most what you have left.')], [1, 2]);
$page->call('save');
check('and 0 is accepted there', [$page->errors()->toArray(), Server::query()->where('name', 'form-unlimited')->first()?->cpu], [[], 0]);

section('Resize form, used normally');

reset_state(['allowed_eggs' => $usableEggs]);
$server = mark_installed(create_server('rz', $allowedEgg));
$openResizeForm = function () use (&$server, $alice) {
    as_user('alice');
    Filament::setCurrentPanel(Filament::getPanel('server'));
    Filament::setTenant(Server::query()->findOrFail($server->id));

    return Livewire::actingAs($alice)->test(ServerResourcePage::class);
};
$page = $openResizeForm();
$fields = array_keys((array) $page->get('data'));
sort($fields);
check('the browser receives only the three fields', $fields, ['cpu', 'disk', 'memory']);
$page->set('data.memory', 128)->call('save');
check('a size inside the quota saves', [$page->errors()->toArray(), Server::query()->findOrFail($server->id)->memory], [[], 128]);
check('and says that a restart is rarely needed', notified(fn () => $openResizeForm()->call('save')), ['The new limits usually apply right away. Restart the server if its programs still use the old ones.']);
node_answers(500);
check('a size the node refuses is not blamed on a silent node', notified(fn () => $openResizeForm()->set('data.memory', 130)->call('save')), ['The panel saved the new limits, but the node did not accept the change. Restart the server later to apply them. If that does not help, ask an administrator.']);
node_answers(204);
config()->set('pelican-provisioner.can_users_delete_servers', 'true');
$deleteThroughPage = fn (string $field = 'body'): array => notified(fn () => $openResizeForm()->call('mountAction', 'delete_server')->call('callMountedAction'), $field);
node_answers(500);
check('a delete the node refuses warns that data may be gone and says what to do', $deleteThroughPage(), ['The server could not be deleted. Some or all of its data may already be gone. Try again. If it still fails, ask an administrator to check the panel log.']);
check('and stays until it is closed', $deleteThroughPage('duration'), ['persistent']);
node_answers(204);
config()->set('database.connections.second', config('database.connections.'.config('database.default')));
// The name comes from the query the plugin sends, so this check does not have to know how it is built.
DB::enableQueryLog();
app(UserLock::class)->run($alice->id, fn () => null);
$lockName = collect(DB::getQueryLog())->first(fn (array $query): bool => str_contains($query['query'], 'GET_LOCK'))['bindings'][0];
DB::disableQueryLog();
DB::flushQueryLog();
DB::connection('second')->select('SELECT GET_LOCK(?, 0)', [$lockName]);
check('a delete during another change asks to wait a moment', $deleteThroughPage(), ['Another change is already running. Wait a moment and try again.']);
DB::purge('second');
use_up_changes($alice);
check('a delete over the rate limit asks to wait a few minutes', $deleteThroughPage(), ['Too many changes in a short time. Wait a few minutes and try again.']);
check('and none of them removed the server', Server::query()->whereKey($server->id)->exists(), true);
clear_rate_limits();
$html = $openResizeForm()->set('data.cpu', 50)->set('data.memory', 48)->html();
check('the hint has a space before the unit but not before the percent sign', [preg_match('/\b2000 Mi?B left/', $html), preg_match('/\b150% left/', $html)], [1, 1]);
$page = $openResizeForm()->set('data.memory', 999999)->call('save');
check('a size over the quota is refused with the right limit', $page->errors()->toArray()['data.memory'][0] ?? null, 'The memory may not be greater than 2048.');
ResourceQuota::query()->where('user_id', $alice->id)->update(['memory' => 64]);
$hasHint = fn (int $typed, string $amount): bool => preg_match('/(?<!\d)'.preg_quote($amount, '/').'\s*Mi?B left/', $openResizeForm()->set('data.memory', $typed)->html()) === 1;
check('the hint for an owner over quota counts from the quota', $hasHint(40, '24'), true);
check('and does not go below zero', $hasHint(100, '0'), true);
$page = $openResizeForm()->set('data.memory', 100)->call('save');
check('an owner over quota can shrink through the form', [$page->errors()->toArray(), Server::query()->findOrFail($server->id)->memory], [[], 100]);
ResourceQuota::query()->where('user_id', $alice->id)->update(['memory' => 0, 'disk' => 0]);
Server::query()->whereKey($server->id)->update(['memory' => 3_000_000_000]);
$page = $openResizeForm();
check('an old size above the maximum still shows as unlimited', str_contains($page->html(), trans('pelican-provisioner::strings.unlimited')) && !str_contains($page->html(), 'B left'), true);
$page->set('data.cpu', 5)->call('save');
check('and may stay when something else is resized', [$page->errors()->toArray(), Server::query()->findOrFail($server->id)->only(['cpu', 'memory'])], [[], ['cpu' => 5, 'memory' => 3_000_000_000]]);
$page = $openResizeForm()->set('data.memory', 3_000_000_001)->call('save');
check('but cannot grow', [array_keys($page->errors()->toArray()), Server::query()->findOrFail($server->id)->memory], [['data.memory'], 3_000_000_000]);

reset_state(['allowed_eggs' => $usableEggs]);
$server = mark_installed(create_server('un1', $allowedEgg));
$other = mark_installed(create_server('un2', $allowedEgg));
$finite = mark_installed(create_server('un3', $allowedEgg, cpu: 50));
Server::query()->whereKey([$server->id, $other->id])->update(['cpu' => 0]);
$quotaWidget = function () use ($alice) {
    as_user('alice');
    Filament::setCurrentPanel(Filament::getPanel('app'));

    return Livewire::actingAs($alice)->test(QuotaOverview::class);
};
$warning = trans('pelican-provisioner::strings.widget.unlimited_server');
check('the widget names an unlimited server as the reason', substr_count($quotaWidget()->html(), $warning), 1);
$page = $openResizeForm()->set('data.cpu', 151)->call('save');
check('one of two unlimited servers cannot go over the quota', str_contains($page->errors()->toArray()['data.cpu'][0] ?? '', 'may not be greater than 150.'), true);
$page = $openResizeForm()->set('data.cpu', 100)->call('save');
check('but can be limited through the form', [$page->errors()->toArray(), Server::query()->findOrFail($server->id)->cpu], [[], 100]);
check('a finite server cannot grow while another is unlimited', outcome(fn () => resize($finite, 51, 64, 64)), 'quota_exceeded');
check('and nothing new can be created', outcome(fn () => create_server('un4', $allowedEgg)), 'quota_exceeded');
check('the last unlimited server can be limited too', outcome(fn () => resize($other, 50, 64, 64)), 'allowed');
check('and the widget shows the usual text again', substr_count($quotaWidget()->html(), $warning), 0);

section('Pages render for their intended users');

reset_state(['allowed_eggs' => $usableEggs]);
Filament::setCurrentPanel(Filament::getPanel('app'));
check('server list with the quota widget and create button', outcome(fn () => Livewire::actingAs($alice)->test(ListServers::class)), 'allowed');
as_user('admin');
Filament::setCurrentPanel(Filament::getPanel('admin'));
check('admin quota list', outcome(fn () => Livewire::actingAs($admin)->test(ManageResourceQuotas::class)->call('loadTable')), 'allowed');
check('admin ban list', outcome(fn () => Livewire::actingAs($admin)->test(ManageQuotaBans::class)->call('loadTable')), 'allowed');
$oldBan = QuotaBan::query()->create(['user_id' => $alice->id]);
$oldBan->forceFill(['created_at' => '2026-01-15 20:00:00'])->save();
$admin->forceFill(['timezone' => 'Asia/Tokyo'])->save();
as_user('admin');
check('the ban date is shown in the time zone of the admin', str_contains(Livewire::actingAs($admin)->test(ManageQuotaBans::class)->call('loadTable')->html(), 'Jan 16, 2026 05:00:00'), true);
$admin->forceFill(['timezone' => 'UTC'])->save();
$emptyText = fn (string $page, string $text, ?string $search): bool => str_contains(Livewire::actingAs($admin)->test($page)->call('loadTable')->set('tableSearch', $search)->html(), $text);
check('a ban search without a match does not claim that nobody is banned', $emptyText(ManageQuotaBans::class, 'Nobody is banned', 'no-such-user'), false);
check('a quota search without a match does not claim that there are no overrides', $emptyText(ManageResourceQuotas::class, 'No overrides yet', 'no-such-user'), false);
$oldBan->delete();
as_user('admin');
check('an empty ban list still says that nobody is banned', $emptyText(ManageQuotaBans::class, 'Nobody is banned', null), true);
check('quota section on the admin user page', outcome(fn () => Livewire::actingAs($admin)->test(ResourceQuotaRelationManager::class, ['ownerRecord' => $alice, 'pageClass' => EditUser::class])), 'allowed');
$banNotices = fn (User $viewer, User $owner, string $pageClass): int => substr_count(Livewire::actingAs(as_user($viewer->username))->test(ResourceQuotaRelationManager::class, ['ownerRecord' => $owner, 'pageClass' => $pageClass])->html(), 'This user is banned');
$notBanned = $banNotices($admin, $alice, EditUser::class);
$bans = array_map(fn (User $owner): QuotaBan => QuotaBan::query()->create(['user_id' => $owner->id]), [$alice, $bob]);
check('the user page says once that a user is banned, with and without an override, also to a role that may only view', [
    $notBanned, $banNotices($admin, $alice, EditUser::class), $banNotices($admin, $bob, EditUser::class), $banNotices($qadmin, $alice, ViewUser::class),
], [0, 1, 1, 1]);
array_map(fn (QuotaBan $ban): ?bool => $ban->delete(), $bans);
as_user('admin');
$messages = function (callable $action): array {
    $action();
    app(NotificationMailbox::class)->flush();
    $notifications = new Notifications();
    $notifications->mount();
    $notifications->pullNotificationsFromSession();

    return $notifications->notifications->map(fn (Notification $notification): ?string => $notification->getTitle())->values()->all();
};
$messages(fn () => null);
$userPage = Livewire::actingAs($admin)->test(ResourceQuotaRelationManager::class, ['ownerRecord' => $alice, 'pageClass' => EditUser::class]);
check('banning on the user page shows a message', [$messages(fn () => $userPage->mountTableAction('ban')->call('callMountedAction')), QuotaBan::query()->where('user_id', $alice->id)->exists()], [['User banned'], true]);
check('and so does lifting the ban there', [$messages(fn () => $userPage->mountTableAction('lift')->call('callMountedAction')), QuotaBan::query()->where('user_id', $alice->id)->exists()], [['Ban lifted'], false]);
$ban = QuotaBan::query()->create(['user_id' => $alice->id]);
$banPage = Livewire::actingAs($admin)->test(ManageQuotaBans::class)->call('loadTable');
$liftInList = $banPage->instance()->getTable()->getAction('delete');
check('the ban list lifts a ban with the icon of the user page', [$liftInList?->getIcon(), $liftInList?->getModalIcon()], array_fill(0, 2, $userPage->instance()->getTable()->getAction('lift')?->getIcon()));
check('and says that the ban is lifted', [$messages(fn () => $banPage->mountTableAction('delete', $ban)->call('callMountedAction')), QuotaBan::query()->whereKey($ban->id)->exists()], [['Ban lifted'], false]);
check('banning in the list shows the message of the user page', [$messages(fn () => $banPage->mountTableAction('create')->set('mountedActions.0.data.user_id', $alice->id)->call('callMountedAction')), QuotaBan::query()->where('user_id', $alice->id)->exists()], [['User banned'], true]);
QuotaBan::query()->where('user_id', $alice->id)->delete();
$loadedColumns = [];
ResourceQuota::retrieved(function (ResourceQuota $quota) use (&$loadedColumns): void {
    $loadedColumns[] = array_keys($quota->getAttributes());
});
app(QuotaAccess::class)->decision($alice->id, fresh: true);
ResourceQuotaResource::getEloquentQuery()->firstOrFail();
check('a quota is always read with all its columns, because a missing one would read as no restriction', array_map(fn (array $columns): array => array_values(array_diff(Schema::getColumnListing('provisioner_quotas'), $columns)), $loadedColumns), [[], []]);
config()->set('pelican-provisioner', [...config('pelican-provisioner'), ...$default]);
$userPage = Livewire::actingAs($admin)->test(ResourceQuotaRelationManager::class, ['ownerRecord' => $bob, 'pageClass' => EditUser::class]);
check('the user page names the default with its units', str_contains($userPage->html(), '150% CPU, 1024 MiB memory, 4096 MiB disk.'), true);
ResourceQuota::query()->where('user_id', $alice->id)->update(['server_limit' => null]);
$userPage = Livewire::actingAs($admin)->test(ResourceQuotaRelationManager::class, ['ownerRecord' => $alice, 'pageClass' => EditUser::class]);
check('the user page shows an empty server limit as no limit', str_contains($userPage->html(), 'No limit'), true);
$manager = Role::query()->create(['name' => 'QuotaManager', 'guard_name' => 'web']);
foreach (['viewList user', 'view user', 'viewList provisionerQuota', 'view provisionerQuota', 'create provisionerQuota', 'update provisionerQuota', 'delete provisionerQuota'] as $permission) {
    $manager->givePermissionTo(Permission::findOrCreate($permission, 'web'));
}
$qadmin->syncRoles([$manager]);
app(PermissionRegistrar::class)->forgetCachedPermissions();
$qadmin = as_user('qadmin');
$opens = fn (string $pageClass, string $action): bool => Livewire::actingAs($qadmin)->test(ResourceQuotaRelationManager::class, ['ownerRecord' => $alice, 'pageClass' => $pageClass])
    ->mountTableAction($action, ResourceQuota::query()->where('user_id', $alice->id)->firstOrFail())->instance()->mountedActions !== [];
check('a quota manager can view but not edit an override on the read-only user page', [$opens(ViewUser::class, 'view'), $opens(ViewUser::class, 'edit')], [true, false]);
check('and edits it on the page that can be edited', [$opens(EditUser::class, 'view'), $opens(EditUser::class, 'edit')], [false, true]);
$qadmin->syncRoles([Role::query()->where('name', 'QuotaViewer')->firstOrFail()]);
$manager->delete();
app(PermissionRegistrar::class)->forgetCachedPermissions();
as_user('admin');
ResourceQuota::query()->where('user_id', $alice->id)->update(['server_limit' => 0]);
$userPage = fn (User $owner) => Livewire::actingAs($admin)->test(ResourceQuotaRelationManager::class, ['ownerRecord' => $owner, 'pageClass' => EditUser::class]);
$editDialog = $userPage($alice)->mountTableAction('edit', ResourceQuota::query()->where('user_id', $alice->id)->firstOrFail())->getMountedActionModalHtml();
check('the quota tab, its dialog and its empty table use the names of the Quotas page', [
    ResourceQuotaRelationManager::getTitle($alice, EditUser::class),
    str_contains($editDialog, 'Edit Quota'),
    str_contains($userPage($bob)->html(), 'No Quotas'),
], ['Quotas', true, true]);
$dialog = ResourceQuotaResource::infolist(\Filament\Schemas\Schema::make(Livewire::actingAs($admin)->test(ManageResourceQuotas::class)->instance()))
    ->record(ResourceQuota::query()->where('user_id', $alice->id)->firstOrFail());
check('the quota dialog shows a server limit of 0 as no limit', str_contains($dialog->toHtml(), 'No limit'), true);
$viewer = Role::query()->where('name', 'QuotaViewer')->firstOrFail();
$viewer->givePermissionTo(Permission::findOrCreate('view provisionerQuota', 'web'));
app(PermissionRegistrar::class)->forgetCachedPermissions();
$qadmin = as_user('qadmin');
$accessShown = function (array $columns) use ($alice, $qadmin, $privateNode): array {
    ResourceQuota::query()->where('user_id', $alice->id)->update([...$columns, 'node_mode' => 'overwrite', 'allowed_node_ids' => json_encode([$privateNode])]);
    $html = Livewire::actingAs($qadmin)->test(ManageResourceQuotas::class)->call('loadTable')
        ->mountTableAction('view', ResourceQuota::query()->where('user_id', $alice->id)->firstOrFail())->getMountedActionModalHtml();
    preg_match('/Egg access (.+?) Node access (.+?\))/', (string) preg_replace('/(<[^>]*>|\s)+/', ' ', $html), $matches);

    return [$matches[1] ?? null, $matches[2] ?? null, str_contains($html, 'Private Tagged')];
};
check('the view dialog tells the access rules apart and names no node', [
    $accessShown(['egg_mode' => 'additive', 'allowed_egg_ids' => json_encode([$allowedEgg, $forbiddenEgg])]),
    $accessShown(['egg_mode' => 'overwrite', 'allowed_egg_ids' => null, 'allow_all_eggs' => true]),
    $accessShown(['egg_mode' => 'overwrite', 'allowed_egg_ids' => null, 'allow_all_eggs' => false]),
    $accessShown(['egg_mode' => null]),
], [
    ['Add to the global list (2)', 'Replace the global list (1)', false],
    ['All eggs', 'Replace the global list (1)', false],
    ['Replace the global list (0)', 'Replace the global list (1)', false],
    ['Use the global rules', 'Replace the global list (1)', false],
]);
ResourceQuota::query()->where('user_id', $alice->id)->update(['node_mode' => null, 'allowed_node_ids' => null]);
$viewer->revokePermissionTo('view provisionerQuota');
app(PermissionRegistrar::class)->forgetCachedPermissions();
as_user('admin');
ResourceQuota::query()->where('user_id', $alice->id)->update(['disk' => 0]);
as_user('alice');
$unlimited = create_server('unlimited', $allowedEgg);
Server::query()->whereKey($unlimited->id)->update(['cpu' => 0, 'disk' => 0]);
as_user('admin');
$usageText = fn (): string => Livewire::actingAs($admin)->test(ManageResourceQuotas::class)->call('loadTable')
    ->mountTableAction('edit', ResourceQuota::query()->where('user_id', $alice->id)->firstOrFail())->getMountedActionModalHtml();
check('the quota dialog says that a server without a limit uses up a finite quota', str_contains($usageText(), 'A server without a limit uses up this quota: CPU.'), true);
Server::query()->whereKey($unlimited->id)->update(['cpu' => 10]);
app()->forgetScopedInstances();
$text = $usageText();
check('and says nothing when only an unlimited quota is affected', [str_contains($text, '10% CPU'), str_contains($text, 'A server without a limit')], [true, false]);

section('Quota history for the owner');

reset_state($default);
as_user('admin');
$bobQuota = ResourceQuota::query()->create(['user_id' => $bob->id, 'cpu' => 100, 'memory' => 1024, 'disk' => 2048, 'server_limit' => 1]);
$bobQuota->forceFill(['cpu' => 150])->save();
$entries = User::query()->findOrFail($bob->id)->activity()->where('event', 'user:provisioner.quota')->orderBy('id')->get();
check('the owner sees an entry for the new and the changed quota', $entries->count(), 2);
$figures = fn (?ActivityLog $entry, string $side): array => array_map(fn (string $field): mixed => $entry?->properties?->get($side.'_'.$field), ['cpu', 'memory', 'disk', 'servers']);
check('the new quota is compared with the default it replaces', $figures($entries->first(), 'old'), ['150%', '1024 MiB', '4096 MiB', '2']);
check('the change names the admin as actor', [$entries->last()?->actor_id, $entries->last()?->properties?->get('actor')], [$admin->id, 'admin']);
check('with the old and new CPU', [(int) $entries->last()?->properties?->get('old_cpu'), (int) $entries->last()?->properties?->get('new_cpu')], [100, 150]);
check('and a translated sentence with units', $entries->last()?->getLabel(), '<b>admin</b> changed the quota from 100% CPU, 1024 MiB memory, 2048 MiB disk, server limit 1 to 150% CPU, 1024 MiB memory, 2048 MiB disk, server limit 1.');
$bobQuota->delete();
check('deleting the override adds its own entry', User::query()->findOrFail($bob->id)->activity()->where('event', 'user:provisioner.quota_removed')->count(), 1);
check('which names the default that applies again', $figures(User::query()->findOrFail($bob->id)->activity()->where('event', 'user:provisioner.quota_removed')->first(), 'new'), ['150%', '1024 MiB', '4096 MiB', '2']);
check('and leaves the edit entries in place', User::query()->findOrFail($bob->id)->activity()->where('event', 'user:provisioner.quota')->count(), 2);
config()->set('pelican-provisioner', $defaultSettings);
ResourceQuota::query()->create(['user_id' => $bob->id, 'cpu' => 100, 'memory' => 1024, 'disk' => 0, 'server_limit' => 1])->delete();
$labels = fn (): array => User::query()->findOrFail($bob->id)->activity()->latest('activity_logs.id')->limit(2)->get()->reverse()->map(fn (ActivityLog $entry): string => $entry->getLabel())->values()->all();
check('without a default the entries say that the account had no quota and has none now', $labels(), [
    '<b>admin</b> gave this account a quota of 100% CPU, 1024 MiB memory, unlimited disk, server limit 1. It had no quota before.',
    '<b>admin</b> removed the quota override. It was 100% CPU, 1024 MiB memory, unlimited disk, server limit 1. The account has no quota now.',
]);
$none = fn (string $side): array => [$side.'_cpu' => '—', $side.'_memory' => '—', $side.'_disk' => '—', $side.'_servers' => '—'];
$some = fn (string $side): array => [$side.'_cpu' => '100%', $side.'_memory' => '1024', $side.'_disk' => 'unlimited', $side.'_servers' => '1'];
foreach (['user:provisioner.quota' => [...$none('old'), ...$some('new')], 'user:provisioner.quota_removed' => [...$some('old'), ...$none('new')]] as $event => $properties) {
    ActivityLog::query()->create(['event' => $event, 'ip' => '127.0.0.1', 'properties' => ['actor' => 'admin', ...$properties]])->subjects()->create(['subject_type' => $bob->getMorphClass(), 'subject_id' => $bob->id]);
}
check('and so do entries that version 0.5.0 stored with dashes', $labels(), [
    '<b>admin</b> gave this account a quota of 100% CPU, 1024 memory, unlimited disk, server limit 1. It had no quota before.',
    '<b>admin</b> removed the quota override. It was 100% CPU, 1024 memory, unlimited disk, server limit 1. The account has no quota now.',
]);
check('reading an older entry does not mark it as changed', ActivityLog::query()->whereIn('event', ['user:provisioner.quota', 'user:provisioner.quota_removed'])->latest('id')->limit(2)->get()->map(fn (ActivityLog $entry): array => [$entry->event, $entry->isDirty()])->all(), [['user:provisioner.quota_cleared', false], ['user:provisioner.quota_added', false]]);
$bansBefore = User::query()->findOrFail($bob->id)->activity()->where('event', 'user:provisioner.quota_ban')->count();
$unbansBefore = User::query()->findOrFail($bob->id)->activity()->where('event', 'user:provisioner.quota_unban')->count();
$ban = QuotaBan::query()->create(['user_id' => $bob->id]);
check('the owner sees the ban', User::query()->findOrFail($bob->id)->activity()->where('event', 'user:provisioner.quota_ban')->count(), $bansBefore + 1);
$ban->delete();
check('and the unban', User::query()->findOrFail($bob->id)->activity()->where('event', 'user:provisioner.quota_unban')->count(), $unbansBefore + 1);
$read = function (string $event, string $property): array {
    $entry = ActivityLog::query()->where('event', $event)->latest('id')->firstOrFail();

    return [$entry->properties->get($property), str_contains($entry->getLabel(), (string) $entry->properties->get($property)), $entry->isDirty()];
};
$bobQuota = ResourceQuota::query()->create(['user_id' => $bob->id, 'cpu' => 0, 'memory' => 1, 'disk' => 1, 'server_limit' => 1, 'egg_mode' => 'negative', 'allowed_egg_ids' => [$forbiddenEgg]]);
check('an unlimited size reads as a word', $read('user:provisioner.quota_added', 'new_cpu'), ['unlimited', true, false]);
check('access rules read as words too', $read('user:provisioner.quota_access', 'eggs'), ['Remove from the global list (1)', true, false]);
$stored = fn (string $event): array => (array) json_decode((string) DB::table('activity_logs')->where('event', $event)->latest('id')->value('properties'), true);
$storedAccess = function (array $rules) use ($bobQuota, $stored): array {
    $bobQuota->forceFill($rules)->save();

    return array_values(array_intersect_key($stored('user:provisioner.quota_access'), ['eggs' => true, 'nodes' => true]));
};
check('an entry stores the words it shows, so the activity search of the panel finds them', [
    $stored('user:provisioner.quota_added')['new_cpu'] ?? null,
    $storedAccess(['node_mode' => 'additive', 'allowed_node_ids' => [$publicNode, $privateNode]]),
    $storedAccess(['egg_mode' => 'overwrite', 'allow_all_eggs' => true, 'node_mode' => null]),
    $storedAccess(['allow_all_eggs' => false, 'node_mode' => 'overwrite', 'allowed_node_ids' => []]),
], [
    'unlimited',
    ['Remove from the global list (1)', 'Add to the global list (2)'],
    ['All eggs', 'Use the global rules'],
    ['Replace the global list (1)', 'Replace the global list (0)'],
]);
ActivityLog::query()->create(['event' => 'user:provisioner.quota_access', 'ip' => '127.0.0.1', 'properties' => ['actor' => 'admin', 'eggs' => 'Rules of an older version', 'nodes' => 'Rules of an older version']]);
check('an entry from an older version still shows its text', $read('user:provisioner.quota_access', 'eggs'), ['Rules of an older version', true, false]);
$bobQuota->delete();
auth()->forgetUser();
ResourceQuota::query()->create(['user_id' => $bob->id, 'cpu' => 1, 'memory' => 1, 'disk' => 1, 'server_limit' => 1])->delete();
check('a change without a signed-in user is credited to the system', User::query()->findOrFail($bob->id)->activity()->where('event', 'user:provisioner.quota_added')->latest('id')->first()?->properties?->get('actor'), 'system');

$badges = fn (): array => [ResourceQuotaResource::getNavigationBadge(), QuotaBanResource::getNavigationBadge()];
Cache::forget(ResourceQuota::COUNT_CACHE_KEY);
Cache::forget(QuotaBan::COUNT_CACHE_KEY);
$shown = [$badges()];
$counted = [ResourceQuota::query()->create(['user_id' => $bob->id, 'cpu' => 1, 'memory' => 1, 'disk' => 1, 'server_limit' => 1]), QuotaBan::query()->create(['user_id' => $bob->id])];
$shown[] = $badges();
array_map(fn (ResourceQuota|QuotaBan $row): ?bool => $row->delete(), $counted);
$shown[] = $badges();
check('the menu counts follow a new and a deleted quota and ban at once', $shown, [['1', null], ['2', '1'], ['1', null]]);
reset_state();

section('Searching the quota list');

reset_state();
as_user('admin');
config()->set('database.connections.search_check', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$usernames = ['john_doe', 'johnxdoe', 'wow!%'];
foreach ([null, 'search_check'] as $connection) {
    if ($connection !== null) {
        Schema::connection($connection)->create('users', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('username');
            $table->string('email');
        });
        Schema::connection($connection)->create('provisioner_quotas', fn (Blueprint $table) => $table->unsignedInteger('user_id'));
    }

    foreach ($usernames as $index => $username) {
        $userId = $connection === null
            ? app(UserCreationService::class)->handle(['email' => "find_{$index}@integration.test", 'username' => $username, 'password' => Str::random(32)])->id
            : DB::connection($connection)->table('users')->insertGetId(['username' => $username, 'email' => "find_{$index}@integration.test"]);
        DB::connection($connection)->table('provisioner_quotas')->insert(['user_id' => $userId] + ($connection === null ? ['cpu' => 1, 'memory' => 1, 'disk' => 1] : []));
    }

    $found = function (string $search) use ($connection): array {
        $quotas = ResourceQuota::on($connection);
        AdminAudience::matchingUsers($quotas, $search);

        return User::on($connection)->whereIn('id', $quotas->pluck('user_id'))->orderBy('id')->pluck('username')->all();
    };
    $database = DB::connection($connection)->getDriverName();
    check("a name with an underscore is found literally on $database", $found('john_doe'), ['john_doe']);
    check("an email with an underscore is found on $database", $found('find_1@'), ['johnxdoe']);
    check("capital letters do not matter on $database", $found('John'), ['john_doe', 'johnxdoe']);
    check("a search for the escape character works on $database", $found('wow!%'), ['wow!%']);
    check("a lone wildcard matches nobody on $database", $found('%'), []);
}
as_user('qadmin');
$quotas = ResourceQuota::query();
AdminAudience::matchingUsers($quotas, 'find_1@');
check('an administrator who cannot list users cannot search by email', $quotas->count(), 0);
as_user('admin');
foreach ($usernames as $username) {
    User::query()->where('username', $username)->first()?->delete();
}
DB::purge('search_check');

section('Audit trail');

reset_state(['allowed_eggs' => $usableEggs, 'can_users_delete_servers' => 'true']);
$server = mark_installed(create_server('audit', $allowedEgg));
resize($server, 20, 128, 256);
$latest = fn (string $event) => ActivityLog::query()->where('event', $event)->latest('id')->first();
$resized = $latest('server:provisioner.resources');
$stored = fn (): array => array_intersect_key((array) json_decode((string) DB::table('activity_logs')->where('id', $resized?->id)->value('properties'), true), array_flip(['old_cpu', 'old_memory', 'old_disk', 'new_cpu', 'new_memory', 'new_disk']));
check('a resize records the old and new sizes', $stored(), [
    'old_cpu' => 10, 'old_memory' => 64, 'old_disk' => 64, 'new_cpu' => 20, 'new_memory' => 128, 'new_disk' => 256,
]);
check('and who did it', $resized?->actor_id, $alice->id);
check('a create records the egg', $latest('server:provisioner.create')?->properties?->get('egg_id'), $allowedEgg);
$panelRequest = request();
as_user('alice');
$response = app(Kernel::class)->handle(Request::create("/api/client/servers/{$server->uuid}/activity", server: ['HTTP_ACCEPT' => 'application/json']));
app()->instance('request', $panelRequest);
$apiEntry = collect(json_decode((string) $response->getContent(), true)['data'] ?? [])->firstWhere('attributes.event', 'server:provisioner.resources');
check('the client API returns the sizes as plain numbers', [$response->getStatusCode(), $apiEntry['attributes']['properties']['new_cpu'] ?? null, $apiEntry['attributes']['properties']['new_memory'] ?? null], [200, '20', '128']);
as_user('alice');
provisioner()->delete(Server::query()->findOrFail($server->id));
check('a delete records the server', $latest('server:provisioner.delete')?->properties?->get('name'), 'audit');
$labels = fn (): array => array_map(fn (string $event): ?string => $latest('server:provisioner.'.$event)?->getLabel(), ['create', 'resources', 'delete']);
check('the activity page describes all three', $labels(), [
    'Created the server with <b>10%</b> CPU, <b>64 MiB</b> memory, and <b>64 MiB</b> disk',
    'Changed the resources from <b>10%</b> CPU, <b>64 MiB</b> memory, and <b>64 MiB</b> disk to <b>20%</b> CPU, <b>128 MiB</b> memory, and <b>256 MiB</b> disk',
    'Deleted the server <b>audit</b>',
]);
app()->setLocale('de');
check('a panel in another language shows the English texts of the plugin', [$labels()[2], trans('pelican-provisioner::strings.no_limit')], ['Deleted the server <b>audit</b>', 'No limit']);
app()->setLocale('en');
DB::table('activity_logs')->where('id', $resized?->id)->update(['properties' => json_encode(['old_cpu' => 0, 'old_memory' => 0, 'old_disk' => 0, 'new_cpu' => 20, 'new_memory' => 128, 'new_disk' => 0])]);
check('and shows 0 as unlimited', $labels()[1], 'Changed the resources from <b>unlimited</b> CPU, <b>unlimited</b> memory, and <b>unlimited</b> disk to <b>20%</b> CPU, <b>128 MiB</b> memory, and <b>unlimited</b> disk');
reset_state(['allowed_eggs' => $usableEggs]);
$server = mark_installed(create_server('audit2', $allowedEgg));
as_user('bob');
outcome(fn () => resize($server, 20, 64, 64));
$logs = glob('/var/www/html/storage/logs/*.log') ?: [];
usort($logs, fn (string $left, string $right): int => filemtime($right) <=> filemtime($left));
$lastLog = (string) file_get_contents($logs[0] ?? '/dev/null');
check('a create reaches the panel log', str_contains($lastLog, 'Created server "audit2" for alice'), true);
check('a refused request reaches the panel log', str_contains($lastLog, 'Refused resize') && str_contains($lastLog, '"reason":"not_owner"'), true);

section('Quota history only for real changes');

reset_state();
$adminUser = User::query()->where('username', 'admin')->firstOrFail();
as_user('admin');
$history = fn (string $event): int => ActivityLog::query()->where('event', $event)->count();
$limitsBefore = $history('user:provisioner.quota');
$accessBefore = $history('user:provisioner.quota_access');
$aliceQuota = ResourceQuota::query()->where('user_id', $alice->id)->firstOrFail();
$aliceQuota->touch();
check('a save that changes nothing writes no entry', [$history('user:provisioner.quota') - $limitsBefore, $history('user:provisioner.quota_access') - $accessBefore], [0, 0]);
$aliceQuota->forceFill(['egg_mode' => 'additive', 'allowed_egg_ids' => [$forbiddenEgg]])->save();
check('an access change writes an access entry and no limits entry', [$history('user:provisioner.quota') - $limitsBefore, $history('user:provisioner.quota_access') - $accessBefore], [0, 1]);
$accessEntry = ActivityLog::query()->where('event', 'user:provisioner.quota_access')->latest('id')->first();
check('the access entry names the actor and the new egg rule', [$accessEntry?->properties?->get('actor'), $accessEntry?->properties?->get('eggs')], ['admin', 'Add to the global list (1)']);
check('and its label is translated', str_contains((string) $accessEntry?->getLabel(), 'changed which eggs and nodes'), true);
$aliceQuota->forceFill(['cpu' => 300])->save();
check('a limits change writes only a limits entry', [$history('user:provisioner.quota') - $limitsBefore, $history('user:provisioner.quota_access') - $accessBefore], [1, 1]);
$accessEntries = function (array $before, array $after) use ($aliceQuota, $history): int {
    $none = ['egg_mode' => null, 'node_mode' => null, 'allow_all_eggs' => false, 'allowed_egg_ids' => null, 'allowed_node_ids' => null];
    $aliceQuota->forceFill([...$none, ...$before])->save();
    $count = $history('user:provisioner.quota_access');
    $aliceQuota->forceFill([...$none, ...$after])->save();

    return $history('user:provisioner.quota_access') - $count;
};
check('clearing a leftover list or switch without effect writes no access entry', [
    $accessEntries(['allowed_node_ids' => [1]], []),
    $accessEntries(['allowed_egg_ids' => [1], 'allow_all_eggs' => true], []),
    $accessEntries(['egg_mode' => 'overwrite', 'allow_all_eggs' => true, 'allowed_egg_ids' => [1]], ['egg_mode' => 'overwrite', 'allow_all_eggs' => true]),
], [0, 0, 0]);
check('a changed mode, list or switch in effect always writes one', [
    $accessEntries([], ['node_mode' => 'additive']),
    $accessEntries(['node_mode' => 'negative', 'allowed_node_ids' => [1]], ['node_mode' => 'negative', 'allowed_node_ids' => [2]]),
    $accessEntries(['egg_mode' => 'overwrite', 'allowed_egg_ids' => [1]], ['egg_mode' => 'overwrite', 'allowed_egg_ids' => [1], 'allow_all_eggs' => true]),
    $accessEntries(['node_mode' => 'overwrite', 'allowed_node_ids' => [1]], ['allowed_node_ids' => [1]]),
], [1, 1, 1, 1]);
$aliceQuota->forceFill(['server_limit' => null])->save();
$limitsBefore = $history('user:provisioner.quota');
$aliceQuota->forceFill(['server_limit' => 0])->save();
$aliceQuota->forceFill(['server_limit' => null])->save();
check('a server limit of 0 instead of none, or back, writes no entry', $history('user:provisioner.quota') - $limitsBefore, 0);

section('Delete dialog');

reset_state(['allowed_eggs' => $usableEggs, 'can_users_delete_servers' => 'true']);
$server = mark_installed(create_server('dd', $allowedEgg));
// Confirming the dialog sends both calls in one request, because the dialog is inside the form.
$confirmDelete = fn (): string => outcome(fn () => $openResizeForm()->set('data.memory', 128)->call('mountAction', 'delete_server')->update(calls: [
    ['method' => 'callMountedAction', 'params' => [], 'path' => ''],
    ['method' => 'save', 'params' => [], 'path' => ''],
]));
node_answers(500);
check('a refused delete does not save the form', [$confirmDelete(), Server::query()->findOrFail($server->id)->memory], ['allowed', 64]);
node_answers(204);
$page = $openResizeForm()->set('data.memory', 128)->call('mountAction', 'delete_server');
config()->set('pelican-provisioner.can_users_delete_servers', 'false');
$page->update(calls: [
    ['method' => 'callMountedAction', 'params' => [], 'path' => ''],
    ['method' => 'save', 'params' => [], 'path' => ''],
]);
check('nor does a delete that was switched off while the dialog was open', Server::query()->findOrFail($server->id)->memory, 64);
config()->set('pelican-provisioner.can_users_delete_servers', 'true');
$listUrl = ListServers::getUrl(panel: 'app');
$page = $openResizeForm()->call('mountAction', 'delete_server')->update(calls: [
    ['method' => 'callMountedAction', 'params' => [], 'path' => ''],
    ['method' => 'save', 'params' => [], 'path' => ''],
]);
check('a confirmed delete returns to the server list', [$page->effects['redirect'] ?? null, Server::query()->whereKey($server->id)->exists()], [$listUrl, false]);

reset_state();
ResourceQuota::query()->where('user_id', $alice->id)->update(['egg_mode' => null, 'allowed_egg_ids' => null]);

section('Cache lock on databases other than MySQL');

$lock = new UserLock(new NamedLock(DB::connection('sqlite'), app('cache')));
$passedThrough = false;
try {
    $lock->run(987654, fn () => throw new QuotaViolationException(QuotaResource::Cpu));
} catch (QuotaViolationException) {
    $passedThrough = true;
}
check('a quota rejection keeps its meaning', $passedThrough, true);
$held = Cache::lock('pp_quota_987655', 30);
$held->get();
$contended = '';
try {
    $lock->run(987655, fn () => null);
} catch (ProvisioningException $exception) {
    $contended = $exception->failure->value;
}
$held->release();
check('a lock held by another request reports busy', $contended, 'busy');
check('a free lock runs the callback', $lock->run(987656, fn (): string => 'ran'), 'ran');
$takenAfterAMinute = $lock->run(987658, function (): bool {
    Carbon::setTestNow(now()->addMinute());

    return Cache::lock('pp_quota_987658', 1)->get();
});
Carbon::setTestNow();
check('a create that takes a minute still holds it', $takenAfterAMinute, false);
Cache::extend('unreachable', fn () => Cache::repository(new class extends ArrayStore
{
    public function lock($name, $seconds = 0, $owner = null)
    {
        return new class($this, $name, $seconds, $owner) extends ArrayLock
        {
            public function release()
            {
                throw new RuntimeException('The cache went away.');
            }
        };
    }
}));
$defaultStore = config('cache.default');
config()->set(['cache.stores.unreachable' => ['driver' => 'unreachable'], 'cache.default' => 'unreachable']);
check('a lock that cannot be released does not undo the work', outcome(fn () => $lock->run(987657, fn (): string => 'ran')), 'allowed');
config()->set('cache.default', $defaultStore);

section('Installing over an older version');

reset_state();
$olderRow = ResourceQuota::query()->where('user_id', $alice->id)->value('id');
Schema::drop('provisioner_quota_bans');
Schema::table('provisioner_quotas', fn (Blueprint $table) => $table->dropColumn(['egg_mode', 'node_mode', 'allow_all_eggs', 'allowed_egg_ids', 'allowed_node_ids']));
$migration = require dirname(__DIR__, 2).'/database/migrations/2026_11_08_000000_create_provisioner_tables.php';
check('the migration runs over the older tables', outcome(fn () => $migration->up()), 'allowed');
check('and adds what they lack', [Schema::hasTable('provisioner_quota_bans'), Schema::hasColumns('provisioner_quotas', ['egg_mode', 'node_mode', 'allow_all_eggs', 'allowed_egg_ids', 'allowed_node_ids'])], [true, true]);
check('and keeps the rows as overrides', ResourceQuota::query()->where('user_id', $alice->id)->value('id'), $olderRow);
check('running it again changes nothing', outcome(fn () => $migration->up()), 'allowed');

section('Migration guide');

reset_state();
preg_match('/```sql\s+(INSERT.*?)```/s', (string) file_get_contents(dirname(__DIR__, 2).'/MIGRATE.md'), $matches);
$copyQuotas = $matches[1] ?? '';
Schema::create('user_resource_limits', function (Blueprint $table): void {
    $table->increments('id');
    $table->unsignedInteger('user_id')->unique();
    $table->unsignedInteger('cpu');
    $table->unsignedInteger('memory');
    $table->unsignedInteger('disk');
    $table->unsignedInteger('server_limit')->nullable();
    $table->timestamps();
});
DB::table('user_resource_limits')->insert([
    ['user_id' => $alice->id, 'cpu' => 1, 'memory' => 1, 'disk' => 1, 'server_limit' => null],
    ['user_id' => $bob->id, 'cpu' => 50, 'memory' => 512, 'disk' => 1024, 'server_limit' => 2],
]);
DB::statement($copyQuotas);
check('the statement copies a quota on MariaDB', ResourceQuota::query()->where('user_id', $bob->id)->value('memory'), 512);
check('and leaves an existing quota alone', ResourceQuota::query()->where('user_id', $alice->id)->value('cpu'), 200);
ResourceQuota::query()->where('user_id', $bob->id)->delete();
Schema::drop('user_resource_limits');

$sqlite = new PDO('sqlite::memory:');
$sqlite->exec('CREATE TABLE user_resource_limits (user_id INT, cpu INT, memory INT, disk INT, server_limit INT, created_at TEXT, updated_at TEXT)');
$sqlite->exec('CREATE TABLE provisioner_quotas (user_id INT UNIQUE, cpu INT, memory INT, disk INT, server_limit INT, created_at TEXT, updated_at TEXT)');
$sqlite->exec('INSERT INTO user_resource_limits VALUES (7, 1, 1, 1, NULL, NULL, NULL)');
$sqlite->exec($copyQuotas);
check('the statement works on SQLite', (int) $sqlite->query('SELECT COUNT(*) FROM provisioner_quotas')->fetchColumn(), 1);

reset_state();

finish();
