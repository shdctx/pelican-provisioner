<?php

declare(strict_types=1);

namespace PelicanProvisioner\Models;

use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use PelicanProvisioner\Domain\AccessMode;
use PelicanProvisioner\Domain\Quota;
use PelicanProvisioner\Domain\QuotaAllowlist;
use Throwable;

/**
 * @property int $id
 * @property int $user_id
 * @property int $cpu
 * @property int $memory
 * @property int $disk
 * @property int|null $server_limit
 * @property string|null $egg_mode
 * @property string|null $node_mode
 * @property bool $allow_all_eggs
 * @property array<int, mixed>|null $allowed_egg_ids
 * @property array<int, mixed>|null $allowed_node_ids
 * @property User|null $user
 */
class ResourceQuota extends Model
{
    public const string COUNT_CACHE_KEY = 'pelican-provisioner:quota-count';

    protected $table = 'provisioner_quotas';

    protected $fillable = [
        'user_id',
        'cpu',
        'memory',
        'disk',
        'server_limit',
        'egg_mode',
        'node_mode',
        'allow_all_eggs',
        'allowed_egg_ids',
        'allowed_node_ids',
    ];

    protected static function booted(): void
    {
        $forget = static function (): void {
            try {
                Cache::forget(self::COUNT_CACHE_KEY);
            } catch (Throwable) {
            }
        };

        // The form leaves out a hidden list, so without this the nodes would stay after the mode is removed.
        static::saving(static function (self $quota): void {
            if (AccessMode::parse($quota->node_mode) === null) {
                $quota->allowed_node_ids = null;
            }
        });

        static::saved($forget);
        static::deleted($forget);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Server, $this> */
    public function ownedServers(): HasMany
    {
        return $this->hasMany(Server::class, 'owner_id', 'user_id');
    }

    public function toQuota(): Quota
    {
        return new Quota(
            cpu: (int) $this->cpu,
            memory: (int) $this->memory,
            disk: (int) $this->disk,
            serverLimit: $this->server_limit === null ? null : (int) $this->server_limit,
        );
    }

    /**
     * The egg and node rules as the history and the view dialog show them. They only count the entries, because an override can name nodes that the reader may not see.
     *
     * @return array{eggs: string, nodes: string}
     */
    public function accessRules(): array
    {
        return [
            'eggs' => $this->accessRule($this->egg_mode, $this->allowed_egg_ids, (bool) $this->allow_all_eggs),
            'nodes' => $this->accessRule($this->node_mode, $this->allowed_node_ids, false),
        ];
    }

    private function accessRule(mixed $mode, mixed $ids, bool $everyEgg): string
    {
        $parsed = AccessMode::parse($mode);

        if ($parsed === null) {
            return trans('pelican-provisioner::strings.admin.mode_inherit');
        }

        if ($parsed === AccessMode::Overwrite && $everyEgg) {
            return trans('pelican-provisioner::strings.admin.all_eggs');
        }

        return trans('pelican-provisioner::strings.admin.mode_'.$parsed->value).' ('.count(QuotaAllowlist::ids($ids)).')';
    }

    /** Whether this override rules on an existing node that $admin may not use. */
    public function namesNodeHiddenFrom(User $admin): bool
    {
        if ($admin->isRootAdmin()) {
            return false;
        }

        $ids = AccessMode::parse($this->node_mode) === null ? [] : QuotaAllowlist::ids($this->allowed_node_ids);

        return $ids !== []
            && $admin->accessibleNodes()->whereIn('id', $ids)->count() < Node::query()->whereIn('id', $ids)->count();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'cpu' => 'integer',
            'memory' => 'integer',
            'disk' => 'integer',
            'server_limit' => 'integer',
            'allow_all_eggs' => 'boolean',
            'allowed_egg_ids' => 'array',
            'allowed_node_ids' => 'array',
        ];
    }
}
