<?php

declare(strict_types=1);

namespace PelicanProvisioner\Domain;

/**
 * The activity entry for a quota change. The actor is named in the sentence. When the account had no quota before, or has none after, that side is left out and the entry gets its own event with a sentence that says so. A limit of 0, and a server limit that is empty, mean unlimited and are written that way, because "0% CPU" would read as none.
 */
final class QuotaHistory
{
    public const string EVENT = 'user:provisioner.quota';

    /** A quota for an account that had none, because no default was saved. */
    public const string ADDED_EVENT = 'user:provisioner.quota_added';

    public const string REMOVED_EVENT = 'user:provisioner.quota_removed';

    /** A removed override that leaves the account without a quota. */
    public const string CLEARED_EVENT = 'user:provisioner.quota_cleared';

    public const string ACCESS_EVENT = 'user:provisioner.quota_access';

    public const string BAN_EVENT = 'user:provisioner.quota_ban';

    public const string UNBAN_EVENT = 'user:provisioner.quota_unban';

    /** Changing one of these writes a limits entry. */
    public const array LIMIT_FIELDS = ['cpu', 'memory', 'disk', 'server_limit'];

    /** Changing one of these writes an access entry, because it decides which eggs and nodes the owner may use. */
    public const array ACCESS_FIELDS = ['egg_mode', 'node_mode', 'allow_all_eggs', 'allowed_egg_ids', 'allowed_node_ids'];

    public static function limitsEvent(string $event, bool $before, bool $after): string
    {
        return match (true) {
            !$after => self::CLEARED_EVENT,
            !$before => self::ADDED_EVENT,
            default => $event,
        };
    }

    /**
     * The event whose sentence fits an entry from version 0.5.0 or older. Those stored a dash for every limit of a quota that did not exist.
     *
     * @param  array<array-key, mixed>  $properties
     */
    public static function readableEvent(string $event, array $properties): string
    {
        return self::limitsEvent($event, ($properties['old_cpu'] ?? null) !== '—', ($properties['new_cpu'] ?? null) !== '—');
    }

    /**
     * @return array<string, string>
     */
    public static function properties(?string $actor, ?Quota $before, ?Quota $after, string $unlimited = 'unlimited', string $suffix = ''): array
    {
        return [
            'actor' => self::actor($actor),
            ...self::limits('old', $before, $unlimited, $suffix),
            ...self::limits('new', $after, $unlimited, $suffix),
        ];
    }

    /** @return array<string, string> */
    private static function limits(string $side, ?Quota $quota, string $unlimited, string $suffix): array
    {
        if ($quota === null) {
            return [];
        }

        return [
            $side.'_cpu' => self::figure($quota->cpu, $unlimited, '%'),
            $side.'_memory' => self::figure($quota->memory, $unlimited, $suffix),
            $side.'_disk' => self::figure($quota->disk, $unlimited, $suffix),
            $side.'_servers' => self::figure($quota->serverLimit, $unlimited),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function access(?string $actor, string $eggs, string $nodes): array
    {
        return [
            'actor' => self::actor($actor),
            'eggs' => $eggs,
            'nodes' => $nodes,
        ];
    }

    /** @return array<string, string> */
    public static function notice(?string $actor): array
    {
        return [
            'actor' => self::actor($actor),
        ];
    }

    /** A server limit of null and one of 0 are the same limit. */
    public static function limitsDiffer(?Quota $before, ?Quota $after): bool
    {
        $limits = static fn (?Quota $quota): ?array => $quota === null ? null : [$quota->cpu, $quota->memory, $quota->disk, $quota->serverCap()];

        return $limits($before) !== $limits($after);
    }

    /**
     * The parts of an access rule that decide something. A list without a mode, a list under "all eggs", and the "all eggs" switch under another mode do nothing, and neither does the order of a list.
     *
     * @param  list<int>  $ids
     * @return list<mixed>
     */
    public static function effectiveAccess(?AccessMode $mode, array $ids, bool $everyEgg): array
    {
        if ($mode === null) {
            return ['inherit'];
        }

        if ($mode === AccessMode::Overwrite && $everyEgg) {
            return ['all_eggs'];
        }

        sort($ids);

        return [$mode->value, $ids];
    }

    private static function actor(?string $actor): string
    {
        $name = trim(strip_tags($actor ?? ''));
        $name = (string) preg_replace('/\s+/', ' ', $name);

        return $name === '' ? 'system' : $name;
    }

    private static function figure(?int $value, string $unlimited, string $unit = ''): string
    {
        return $value === null || $value === 0 ? $unlimited : $value.$unit;
    }
}
