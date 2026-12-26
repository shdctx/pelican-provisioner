<?php

declare(strict_types=1);

namespace PelicanProvisioner\Services;

use App\Models\Node;
use App\Services\Deployment\FindViableNodesService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use PelicanProvisioner\Domain\AccessMode;
use PelicanProvisioner\Domain\DeploymentSettings;
use PelicanProvisioner\Domain\Grant;
use PelicanProvisioner\Domain\PositiveId;
use PelicanProvisioner\Domain\QuotaAllowlist;
use PelicanProvisioner\Domain\ResourceAmounts;

/**
 * The nodes a server may be placed on. The create form offers them and the provisioner checks against them, so both ask here and cannot disagree. The panel's node selection ignores maintenance, but a server placed on such a node could not be resized or deleted by its owner until it ends.
 */
final class EligibleNodes
{
    public function __construct(
        private readonly FindViableNodesService $viable,
        private readonly QuotaAllowlist $allowlist,
    ) {}

    /** @return Collection<int, Node> The nodes a user with a node mode may choose, with or without room, and what their servers already take. */
    public function choices(Grant $grant, DeploymentSettings $settings): Collection
    {
        $selected = QuotaAllowlist::ids($grant->allowedNodeIds);
        $nodes = Node::query()
            ->withSum('servers', 'memory')
            ->withSum('servers', 'disk')
            ->withSum('servers', 'cpu')
            ->where('maintenance_mode', false)
            ->where(fn (Builder $query): Builder => AccessMode::parse($grant->nodeMode) === AccessMode::Overwrite
                ? $query->whereIn('id', $selected)
                : $query->where('public', true)->orWhereIn('id', $selected))
            ->orderBy('name')
            ->get();

        // A node without servers has no sum, and isViable() would then query each of its three sums again.
        foreach ($nodes as $node) {
            $node->servers_sum_memory ??= 0;
            $node->servers_sum_disk ??= 0;
            $node->servers_sum_cpu ??= 0;
        }

        return $this->allowed($nodes, $grant, $settings);
    }

    /**
     * The nodes that fit this request. With a node mode that is the submitted node or none. This runs under the placement lock, so checking every allowed node would hold up all other users.
     *
     * @return list<int>
     */
    public function forCreate(Grant $grant, DeploymentSettings $settings, ResourceAmounts $requested, mixed $submittedNode): array
    {
        if (AccessMode::parse($grant->nodeMode) === null) {
            return $this->automatic($settings, $requested);
        }

        $nodes = Node::query()
            ->whereKey(PositiveId::parse($submittedNode))
            ->where('maintenance_mode', false)
            ->get();

        return $this->ids($this->allowed($nodes, $grant, $settings)->filter(fn (Node $node): bool => self::hasRoom($node, $requested)));
    }

    public static function hasRoom(Node $node, ResourceAmounts $requested): bool
    {
        return $node->isViable($requested->memory, $requested->disk, $requested->cpu);
    }

    /** @return list<int> */
    private function automatic(DeploymentSettings $settings, ResourceAmounts $requested): array
    {
        $viable = $this->viable->handle($requested->memory, $requested->disk, $requested->cpu, $settings->tags);

        return Node::query()
            ->whereIn('id', $viable->pluck('id')->all())
            ->where('maintenance_mode', false)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * The rules for a tagged node are those of FindViableNodesService, which cannot check a single one.
     *
     * @param  Collection<int, Node>  $nodes
     * @return Collection<int, Node>
     */
    private function allowed(Collection $nodes, Grant $grant, DeploymentSettings $settings): Collection
    {
        $tagged = $nodes->filter(fn (Node $node): bool => $node->public && $this->allowlist->tagsAllow($settings->tags, (array) $node->tags));

        return $nodes->whereIn('id', $this->allowlist->nodes($this->ids($tagged), $grant->nodeMode, $grant->allowedNodeIds));
    }

    /**
     * @param  Collection<int, Node>  $nodes
     * @return list<int>
     */
    private function ids(Collection $nodes): array
    {
        return array_values($nodes->map(fn (Node $node): int => (int) $node->id)->all());
    }
}
