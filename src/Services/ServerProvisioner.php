<?php

declare(strict_types=1);

namespace PelicanProvisioner\Services;

use App\Enums\PluginStatus;
use App\Exceptions\Service\Deployment\NoViableAllocationException;
use App\Facades\Activity;
use App\Models\Allocation;
use App\Models\Egg;
use App\Models\EggVariable;
use App\Models\Node;
use App\Models\Plugin;
use App\Models\Server;
use App\Models\User;
use App\Repositories\Daemon\DaemonServerRepository;
use App\Services\Deployment\AllocationSelectionService;
use App\Services\Servers\ServerCreationService;
use App\Services\Servers\ServerDeletionService;
use App\Services\Servers\VariableValidatorService;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PelicanProvisioner\Domain\DeploymentSettings;
use PelicanProvisioner\Domain\EggVariableDefinition;
use PelicanProvisioner\Domain\EnvironmentBuilder;
use PelicanProvisioner\Domain\Grant;
use PelicanProvisioner\Domain\InvalidEnvironmentException;
use PelicanProvisioner\Domain\InvalidResourceAmountException;
use PelicanProvisioner\Domain\InvalidServerNameException;
use PelicanProvisioner\Domain\PositiveId;
use PelicanProvisioner\Domain\ProvisionerLog;
use PelicanProvisioner\Domain\ProvisioningException;
use PelicanProvisioner\Domain\ProvisioningFailure;
use PelicanProvisioner\Domain\QuotaAllowlist;
use PelicanProvisioner\Domain\QuotaPolicy;
use PelicanProvisioner\Domain\QuotaViolationException;
use PelicanProvisioner\Domain\ResourceAmountParser;
use PelicanProvisioner\Domain\ResourceAmounts;
use PelicanProvisioner\Domain\ServerHistory;
use PelicanProvisioner\Domain\ServerName;
use PelicanProvisioner\Domain\SubmittedVariables;
use Psr\Http\Client\NetworkExceptionInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Creates, resizes, and deletes a server for the signed-in user.
 *
 * The egg allowlist and the quota are checked here, not only in the form. One lock per user stops two requests from both passing the quota, and one lock for all users stops two servers from getting the same port or the same last room on a node. After create, the quota is read again and the new server is deleted if it no longer fits. The allocation is chosen here because the panel's deployment path creates a server without one when no ports are set. Subdomain support is read from the panel's plugin list, because this panel version has no plugins table.
 */
final class ServerProvisioner
{
    private const int CREATE_ATTEMPTS = 10;

    private const int CHANGE_ATTEMPTS = 30;

    private const int DECAY_SECONDS = 600;

    private ?bool $subdomainColumn = null;

    public function __construct(
        private readonly ServerCreationService $creation,
        private readonly ServerDeletionService $deletion,
        private readonly VariableValidatorService $validator,
        private readonly EligibleNodes $nodes,
        private readonly AllocationSelectionService $allocations,
        private readonly UsageQuery $usage,
        private readonly UserLock $lock,
        private readonly PlacementLock $placement,
        private readonly SettingsRepository $settings,
        private readonly QuotaPolicy $policy,
        private readonly QuotaAccess $access,
        private readonly EnvironmentBuilder $environment,
        private readonly QuotaAllowlist $allowlist,
    ) {}

    /** @param mixed $variables Repeater rows from the create form. */
    public function create(mixed $name, mixed $eggId, mixed $cpu, mixed $memory, mixed $disk, mixed $variables, mixed $nodeId = null): Server
    {
        $actor = $this->actor();

        try {
            $this->hitRateLimit($actor, 'create', self::CREATE_ATTEMPTS);

            return $this->exclusively($actor, fn (): Server => $this->createWhileLocked(
                $actor,
                $name,
                $eggId,
                $cpu,
                $memory,
                $disk,
                $variables,
                $nodeId,
            ));
        } catch (ProvisioningException|HttpException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->report($exception);

            throw new ProvisioningException(ProvisioningFailure::Unknown);
        }
    }

    public function updateResources(Server $server, mixed $cpu, mixed $memory, mixed $disk): void
    {
        $actor = $this->actor();
        $this->assertOwner($actor, $server, 'resize');

        $settings = $this->settings->current();

        if (!$settings->usersCanUpdate) {
            $this->deny($actor, $server, 'resize', 'disabled');
        }

        try {
            $this->hitRateLimit($actor, 'change', self::CHANGE_ATTEMPTS);

            $before = $this->exclusively($actor, fn (): ResourceAmounts => $this->placement->run(fn (): ResourceAmounts => DB::transaction(function () use ($server, $cpu, $memory, $disk): ResourceAmounts {
                // SQLite only waits for another writer when the transaction starts with a write. After a read it refuses the first write at once. On PostgreSQL this write could deadlock with a build change in the admin area.
                if (DB::getDriverName() === 'sqlite') {
                    Server::query()->whereKey($server->id)->touch();
                }

                /** @var Server|null $locked */
                $locked = Server::query()->whereKey($server->id)->lockForUpdate()->first();

                if (!$locked instanceof Server) {
                    abort(404);
                }

                $actor = $this->actor();
                $this->assertOwner($actor, $locked, 'resize');

                if ($locked->isInConflictState()) {
                    $this->deny($actor, $locked, 'resize', 'conflict_state');
                }

                $grant = $this->heldGrant($actor, $locked, 'resize');
                $requested = $this->amounts($cpu, $memory, $disk);
                $current = new ResourceAmounts((int) $locked->cpu, (int) $locked->memory, (int) $locked->disk);

                $this->policy->assertCanUpdate(
                    $grant->quota,
                    $this->usage->fresh((int) $actor->id),
                    $current,
                    $requested,
                );
                $this->assertNodeHasRoom($locked, $requested->growthFrom($current));

                $locked->forceFill([
                    'cpu' => $requested->cpu,
                    'memory' => $requested->memory,
                    'disk' => $requested->disk,
                ])->save();

                return $current;
            })));
        } catch (QuotaViolationException) {
            throw new ProvisioningException(ProvisioningFailure::Quota);
        } catch (InvalidResourceAmountException) {
            throw new ProvisioningException(ProvisioningFailure::Quota);
        } catch (ProvisioningException|HttpException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->report($exception);

            throw new ProvisioningException(ProvisioningFailure::Unknown);
        }

        $this->usage->forget((int) $actor->id);
        $server->refresh();
        $this->audit($server, ServerHistory::RESIZE_EVENT, [
            'old_cpu' => $before->cpu,
            'old_memory' => $before->memory,
            'old_disk' => $before->disk,
            'new_cpu' => (int) $server->cpu,
            'new_memory' => (int) $server->memory,
            'new_disk' => (int) $server->disk,
        ]);

        try {
            app(DaemonServerRepository::class)->setServer($server)->sync();
        } catch (Throwable $exception) {
            // Not the exception's message, which can quote the node's address or its answer.
            $reason = $exception instanceof RequestException
                ? 'HTTP '.$exception->response->status()
                : class_basename($exception);

            $this->log('warning', ProvisionerLog::syncFailed((string) $server->name, (string) $actor->username, $reason), [
                'server_id' => $server->id,
                'user_id' => $actor->id,
                'reason' => $reason,
            ]);

            // The size is saved, so the page has to show the same warning for every error, such as a node token that cannot be decrypted.
            throw $exception instanceof ConnectionException || $exception instanceof RequestException
                ? $exception
                : new ConnectionException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * The panel counts a failed install as a conflict state like a suspension or a transfer. Refusing it here would keep the quota and the port on a server its owner cannot use, so a failed install or reinstall stays deletable unless something else blocks it.
     */
    public static function canBeDeleted(Server $server): bool
    {
        if (!$server->isFailedInstall()) {
            return !$server->isInConflictState();
        }

        return !$server->node->isUnderMaintenance() && $server->transfer === null;
    }

    public function delete(Server $server): void
    {
        $actor = $this->actor();
        $this->assertOwner($actor, $server, 'delete');

        if (!$this->settings->current()->usersCanDelete) {
            $this->deny($actor, $server, 'delete', 'disabled');
        }

        $properties = [
            'name' => (string) $server->name,
            'uuid' => (string) $server->uuid,
            'cpu' => (int) $server->cpu,
            'memory' => (int) $server->memory,
            'disk' => (int) $server->disk,
        ];

        try {
            $this->hitRateLimit($actor, 'change', self::CHANGE_ATTEMPTS);

            $this->exclusively($actor, function () use ($server, $actor): void {
                $locked = Server::query()->whereKey($server->id)->first();

                if (!$locked instanceof Server) {
                    abort(404);
                }

                $this->assertOwner($actor, $locked, 'delete');

                if (!self::canBeDeleted($locked)) {
                    $this->deny($actor, $locked, 'delete', 'conflict_state');
                }

                $decision = $this->access->decision((int) $actor->id, fresh: true);

                if (!$decision->allowed()) {
                    $this->deny($actor, $locked, 'delete', $decision->reason ?? 'no_quota');
                }

                $this->deleteServer((int) $locked->id, force: false);
                $this->usage->forget((int) $actor->id);
            });
        } catch (ProvisioningException|HttpException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->report($exception);

            throw new ProvisioningException(ProvisioningFailure::Unknown);
        }

        $this->audit($server, ServerHistory::DELETE_EVENT, $properties);
    }

    /**
     * Runs one change of this user at a time. All of it reads from the write connection, including the panel's own queries for nodes and ports, because a replica can be behind. The locks need that too, because the database only releases one on the connection that took it.
     */
    private function exclusively(User $actor, callable $callback): mixed
    {
        return DB::connection()->usingWritePdo(fn (): mixed => $this->lock->run((int) $actor->id, $callback));
    }

    private function createWhileLocked(User $actor, mixed $name, mixed $eggId, mixed $cpu, mixed $memory, mixed $disk, mixed $variables, mixed $nodeId): Server
    {
        $settings = $this->settings->current();

        if (!$settings->createUsable) {
            throw new ProvisioningException(ProvisioningFailure::InvalidSettings);
        }

        try {
            $serverName = ServerName::parse($name);
            $requested = $this->amounts($cpu, $memory, $disk);
        } catch (InvalidServerNameException) {
            throw new ProvisioningException(ProvisioningFailure::InvalidName);
        } catch (InvalidResourceAmountException) {
            throw new ProvisioningException(ProvisioningFailure::Quota);
        }

        $resolvedEggId = PositiveId::parse($eggId);
        $decision = $this->access->decision((int) $actor->id, fresh: true);

        if (!$decision->allowed() || !$decision->grant instanceof Grant) {
            $this->logDenied($actor, null, 'create', $decision->reason ?? 'no_quota');

            throw new ProvisioningException(ProvisioningFailure::Forbidden);
        }

        $grant = $decision->grant;
        $eggChoice = $this->allowlist->eggsFor($settings, $grant);

        if ($resolvedEggId === null || !$eggChoice->permits($resolvedEggId)) {
            $this->logDenied($actor, null, 'create', 'egg_not_allowed');

            throw new ProvisioningException(ProvisioningFailure::EggNotAllowed);
        }

        try {
            $this->policy->assertCanCreate($grant->quota, $this->usage->fresh((int) $actor->id), $requested);
        } catch (QuotaViolationException) {
            throw new ProvisioningException(ProvisioningFailure::Quota);
        }

        $egg = Egg::query()->whereKey($resolvedEggId)->first(['id', 'name']);

        if (!$egg instanceof Egg) {
            throw new ProvisioningException(ProvisioningFailure::EggNotAllowed);
        }

        $egg->load(['variables' => fn ($query) => $query
            ->select(['id', 'egg_id', 'env_variable', 'default_value', 'user_viewable', 'user_editable', 'rules'])
            ->orderBy('sort'),
        ]);

        try {
            $submitted = SubmittedVariables::fromRepeater($variables);
            $definitions = $egg->variables
                ->map(fn (EggVariable $variable): EggVariableDefinition => new EggVariableDefinition(
                    environmentName: $variable->env_variable,
                    defaultValue: (string) $variable->default_value,
                    userViewable: (bool) $variable->user_viewable,
                    userEditable: (bool) $variable->user_editable,
                ))
                ->all();
            $environment = $this->environment->build($definitions, $submitted);
            $this->validator->setUserLevel(User::USER_LEVEL_USER)->handle($egg->id, $environment);
            $this->assertFixedVariablesValid($actor, $egg, $environment);
        } catch (InvalidEnvironmentException|ValidationException $exception) {
            $detail = $exception instanceof ValidationException
                ? $this->validationDetail($exception)
                : null;

            throw new ProvisioningException(ProvisioningFailure::Variables, $detail);
        }

        [$server, $allocationId] = $this->placement->run(function () use ($actor, $requested, $settings, $grant, $nodeId, $serverName, $egg, $environment): array {
            $allocation = $this->chooseAllocation($actor, $requested, $settings, $grant, $nodeId);

            return [$this->placeServer($actor, $serverName, $egg, $allocation, $requested, $environment, $settings), (int) $allocation->id];
        });

        // An administrator or the API can take the port without this lock. The panel then saves the server without it, and its owner would see an address that belongs to someone else.
        if (!Allocation::query()->whereKey($allocationId)->where('server_id', $server->id)->exists()) {
            $this->deleteServer((int) $server->id, force: true);

            throw new ProvisioningException(ProvisioningFailure::Busy);
        }

        $latest = $this->access->decision((int) $actor->id, fresh: true);

        if (!$latest->allowed() || !$latest->grant instanceof Grant) {
            $this->deleteServer((int) $server->id, force: true);

            throw new ProvisioningException(ProvisioningFailure::Forbidden);
        }

        try {
            $this->policy->assertWithin($latest->grant->quota, $this->usage->fresh((int) $actor->id));
        } catch (QuotaViolationException) {
            $this->deleteServer((int) $server->id, force: true);

            throw new ProvisioningException(ProvisioningFailure::Quota);
        }

        $this->applySubdomainLimit($server, $settings);
        $this->audit($server, ServerHistory::CREATE_EVENT, [
            'egg_id' => (int) $egg->id,
            'cpu' => $requested->cpu,
            'memory' => $requested->memory,
            'disk' => $requested->disk,
        ]);

        $this->log('info', ProvisionerLog::created(
            (string) $server->name,
            (string) $actor->username,
            (string) ($egg->name ?? ''),
            $requested->cpu,
            $requested->memory,
            $requested->disk,
            ' '.MemoryUnit::name(),
        ), [
            'server_id' => $server->id,
            'user_id' => $actor->id,
            'egg_id' => $egg->id,
            'cpu' => $requested->cpu,
            'memory' => $requested->memory,
            'disk' => $requested->disk,
        ]);

        return $server;
    }

    /** @param array<string, string> $environment */
    private function placeServer(User $actor, string $serverName, Egg $egg, Allocation $allocation, ResourceAmounts $requested, array $environment, DeploymentSettings $settings): Server
    {
        try {
            return $this->creation->handle([
                'name' => $serverName,
                'owner_id' => $actor->id,
                'egg_id' => $egg->id,
                'node_id' => $allocation->node_id,
                'allocation_id' => $allocation->id,
                'cpu' => $requested->cpu,
                'memory' => $requested->memory,
                'disk' => $requested->disk,
                'swap' => 0,
                'io' => 500,
                'environment' => $environment,
                'skip_scripts' => false,
                'start_on_completion' => true,
                'oom_killer' => false,
                'database_limit' => $settings->databaseLimit,
                'allocation_limit' => $settings->serverAllocationLimit(),
                'backup_limit' => $settings->backupLimit,
            ]);
        } catch (ValidationException $exception) {
            if (array_key_exists('allocation_id', $exception->errors())) {
                throw new ProvisioningException(ProvisioningFailure::NoAllocation);
            }

            throw new ProvisioningException(ProvisioningFailure::Variables, $this->validationDetail($exception));
        } catch (ModelNotFoundException) {
            throw new ProvisioningException(ProvisioningFailure::EggNotAllowed);
        } catch (Throwable $exception) {
            $this->report($exception);

            // The panel only cleans up after some errors, and its cleanup can fail too. The server would stay "installing", count against the quota, and be out of its owner's reach.
            if ($this->placement->savedServerId !== null) {
                $this->deleteServer($this->placement->savedServerId, force: true);
            }

            // The panel also uses a connection exception for an answer with the wrong node token, which is no silent node.
            throw new ProvisioningException($exception instanceof ConnectionException && $exception->getPrevious() instanceof NetworkExceptionInterface
                ? ProvisioningFailure::NoAnswer
                : ProvisioningFailure::Unknown);
        }
    }

    private function chooseAllocation(User $actor, ResourceAmounts $requested, DeploymentSettings $settings, Grant $grant, mixed $submittedNode): Allocation
    {
        $resolved = $this->nodes->forCreate($grant, $settings, $requested, $submittedNode);
        $placement = $this->allowlist->placement($submittedNode, $resolved, $grant->nodeMode);

        if ($placement->rejected) {
            $this->logDenied($actor, null, 'create', 'node_not_allowed');

            throw new ProvisioningException(ProvisioningFailure::NodeNotAllowed);
        }

        if ($placement->nodeIds === []) {
            throw new ProvisioningException(ProvisioningFailure::NoNode);
        }

        try {
            return $this->allocations
                ->setDedicated(false)
                ->setNodes($placement->nodeIds)
                ->setPorts($settings->ports)
                ->handle();
        } catch (NoViableAllocationException) {
            throw new ProvisioningException(ProvisioningFailure::NoAllocation);
        }
    }

    /**
     * The panel's deletion reads before it writes in its transaction, so SQLite fails at once when another connection is writing. The write before a repeat waits for that connection. The server is read again each time, because the models of a failed attempt no longer match the rows after the rollback.
     */
    private function deleteServer(int $serverId, bool $force): void
    {
        retry(5, function (int $attempt) use ($serverId, $force): void {
            // Laravel has no connection after it lost one in a transaction.
            DB::connection()->reconnectIfMissingConnection();

            // When SQLite refuses a commit, Laravel leaves the transaction open. The server would look deleted in there, although nothing is saved.
            if (DB::transactionLevel() === 0 && DB::getPdo()->inTransaction()) {
                DB::getPdo()->rollBack();
            }

            if ($attempt > 1) {
                Server::query()->whereKey($serverId)->touch();
            }

            $server = Server::query()->find($serverId);

            if ($server instanceof Server) {
                // The service is used for every deletion of this request and remembers the flag.
                $this->deletion->withForce($force)->handle($server);
            }
        }, 100, fn (Throwable $exception): bool => (new ConcurrencyErrorDetector())->causedByConcurrencyError($exception));

        // A forced deletion removes the server from the panel even when the node did not delete it.
        $left = $this->placement->serverOnNode;

        if ($left?->id === $serverId) {
            $this->log('warning', ProvisionerLog::leftOnNode((string) $left->uuid, (string) $left->node->name, (string) $left->allocation?->port), [
                'server_uuid' => $left->uuid,
                'node_id' => $left->node_id,
            ]);
        }
    }

    private function assertNodeHasRoom(Server $server, ResourceAmounts $growth): void
    {
        if ($growth->isZero()) {
            return;
        }

        /** @var Node|null $node */
        $node = Node::query()->whereKey($server->node_id)->lockForUpdate()->first();

        if (!$node instanceof Node) {
            throw new ProvisioningException(ProvisioningFailure::NodeFull);
        }

        // isViable() also refuses when a resource that does not grow is already over the node's limit. 0 means unlimited there, so only the growing ones are compared. This copy of the node is never saved.
        foreach (['memory' => $growth->memory, 'disk' => $growth->disk, 'cpu' => $growth->cpu] as $resource => $added) {
            if ($added === 0) {
                $node->setAttribute($resource, 0);
            }
        }

        if (!$node->isViable($growth->memory, $growth->disk, $growth->cpu)) {
            throw new ProvisioningException(ProvisioningFailure::NodeFull);
        }
    }

    /**
     * The server already exists and the column default of 0 is the safe value, so a failure here must not report the create as failed.
     */
    private function applySubdomainLimit(Server $server, DeploymentSettings $settings): void
    {
        try {
            if (!$this->subdomainsEnabled() || !$this->hasSubdomainColumn()) {
                return;
            }

            $server->forceFill([
                'subdomain_limit' => $settings->subdomainLimit,
            ])->save();
        } catch (Throwable $exception) {
            $this->report($exception);
        }
    }

    private function subdomainsEnabled(): bool
    {
        try {
            $plugin = Plugin::query()->find('subdomains', ['id', 'status']);
        } catch (Throwable) {
            return false;
        }

        return $plugin instanceof Plugin && $plugin->status === PluginStatus::Enabled;
    }

    private function hasSubdomainColumn(): bool
    {
        return $this->subdomainColumn ??= Schema::hasColumn('servers', 'subdomain_limit');
    }

    private function heldGrant(User $actor, Server $server, string $action): Grant
    {
        $decision = $this->access->decision((int) $actor->id, lock: true, fresh: true);

        if (!$decision->allowed() || !$decision->grant instanceof Grant) {
            $this->deny($actor, $server, $action, $decision->reason ?? 'no_quota');
        }

        return $decision->grant;
    }

    private function amounts(mixed $cpu, mixed $memory, mixed $disk): ResourceAmounts
    {
        return new ResourceAmounts(
            ResourceAmountParser::parse($cpu),
            ResourceAmountParser::parse($memory),
            ResourceAmountParser::parse($disk),
        );
    }

    private function actor(): User
    {
        $actor = user();

        if (!$actor instanceof User) {
            abort(403);
        }

        // The panel's demo mode lets nobody change a server, not even its owner or a root administrator. Older panels have no such setting.
        if (config('panel.demo')) {
            abort(403);
        }

        return $actor;
    }

    private function assertOwner(User $actor, Server $server, string $action): void
    {
        if ((int) $actor->id !== (int) $server->owner_id) {
            $this->deny($actor, $server, $action, 'not_owner');
        }
    }

    private function deny(User $actor, Server $server, string $action, string $reason): never
    {
        $this->logDenied($actor, $server, $action, $reason);

        abort(403);
    }

    private function logDenied(User $actor, ?Server $server, string $action, string $reason): void
    {
        $this->log('warning', ProvisionerLog::denied((string) $actor->username, $action, $reason, $server === null ? null : (string) $server->name), [
            'user_id' => $actor->id,
            'server_id' => $server?->id,
            'action' => $action,
            'reason' => $reason,
        ]);
    }

    /** A log that cannot be written must not stop the cleanup or hide the message for the user. */
    private function report(Throwable $exception): void
    {
        rescue(fn () => report($exception), report: false);
    }

    /**
     * A log that cannot be written must not turn a finished create into an error, or a refusal into a different one.
     *
     * @param  array<string, mixed>  $context
     */
    private function log(string $level, string $message, array $context): void
    {
        rescue(fn () => Log::log($level, $message, $context), report: false);
    }

    private function hitRateLimit(User $actor, string $action, int $attempts): void
    {
        $key = 'pelican-provisioner:'.$action.':'.$actor->id;

        if (RateLimiter::tooManyAttempts($key, $attempts)) {
            $this->logDenied($actor, null, $action, 'rate_limited');

            throw new ProvisioningException(ProvisioningFailure::RateLimited);
        }

        RateLimiter::increment($key, self::DECAY_SECONDS);
    }

    /**
     * The check before this one covers the variables the user can edit. The panel checks the others too, but its message names fields the user cannot see, so only the log says which ones they are. Values stay out of it, because hidden ones can be secrets.
     *
     * @param  array<string, string>  $environment
     */
    private function assertFixedVariablesValid(User $actor, Egg $egg, array $environment): void
    {
        try {
            $this->validator->setUserLevel(User::USER_LEVEL_ADMIN)->handle($egg->id, $environment);
        } catch (ValidationException $exception) {
            $variables = array_map(
                fn (string $key): string => Str::after($key, 'environment.'),
                array_keys($exception->errors()),
            );

            $this->log('warning', ProvisionerLog::fixedVariablesInvalid((string) $actor->username, (string) $egg->name, $variables), [
                'user_id' => $actor->id,
                'egg_id' => $egg->id,
                'variables' => $variables,
            ]);

            throw new ProvisioningException(ProvisioningFailure::FixedVariables);
        }
    }

    private function validationDetail(ValidationException $exception): string
    {
        $messages = [];

        foreach ($exception->errors() as $error) {
            foreach ($error as $message) {
                if (is_string($message)) {
                    $messages[] = $message;
                }
            }
        }

        $text = trim((string) preg_replace('/\s+/', ' ', implode(' ', $messages)));
        $text = (string) preg_replace('/[\x00-\x1F\x7F]/', '', $text);

        if (mb_strlen($text) > 300) {
            $text = mb_substr($text, 0, 300);
        }

        return $text;
    }

    /** @param array<string, int|string> $properties */
    private function audit(Server $server, string $event, array $properties): void
    {
        if (!class_exists(Activity::class)) {
            return;
        }

        try {
            Activity::event($event)->subject($server)->property($properties)->log();
        } catch (Throwable $exception) {
            $this->report($exception);
        }
    }
}
