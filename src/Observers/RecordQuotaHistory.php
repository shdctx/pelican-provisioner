<?php

declare(strict_types=1);

namespace PelicanProvisioner\Observers;

use PelicanProvisioner\Domain\AccessMode;
use PelicanProvisioner\Domain\DefaultQuota;
use PelicanProvisioner\Domain\InvalidResourceAmountException;
use PelicanProvisioner\Domain\Quota;
use PelicanProvisioner\Domain\QuotaAllowlist;
use PelicanProvisioner\Domain\QuotaHistory;
use PelicanProvisioner\Models\ResourceQuota;
use PelicanProvisioner\Services\MemoryUnit;
use PelicanProvisioner\Services\OwnerActivity;

/**
 * Writes activity entries for the quota owner. Limits and egg or node access get separate entries, and a save that changes neither writes nothing. Creating or deleting an override is compared with the saved default, because that is what the owner had before the row and what they return to after it is gone.
 */
class RecordQuotaHistory
{
    public function __construct(private readonly OwnerActivity $activity) {}

    public function created(ResourceQuota $quota): void
    {
        $this->writeLimits($quota, $this->savedDefault(), $this->quota($quota, false), QuotaHistory::EVENT);

        if (AccessMode::parse($quota->egg_mode) !== null || AccessMode::parse($quota->node_mode) !== null) {
            $this->writeAccess($quota);
        }
    }

    public function updated(ResourceQuota $quota): void
    {
        $before = $this->quota($quota, true);
        $after = $this->quota($quota, false);

        if ($quota->wasChanged(QuotaHistory::LIMIT_FIELDS) && QuotaHistory::limitsDiffer($before, $after)) {
            $this->writeLimits($quota, $before, $after, QuotaHistory::EVENT);
        }

        if ($quota->wasChanged(QuotaHistory::ACCESS_FIELDS) && $this->access($quota, true) !== $this->access($quota, false)) {
            $this->writeAccess($quota);
        }
    }

    public function deleted(ResourceQuota $quota): void
    {
        $this->writeLimits($quota, $this->quota($quota, false), $this->savedDefault(), QuotaHistory::REMOVED_EVENT);
    }

    private function writeLimits(ResourceQuota $quota, ?Quota $before, ?Quota $after, string $event): void
    {
        $suffix = ' '.MemoryUnit::name();

        $this->activity->write(
            (int) $quota->user_id,
            QuotaHistory::limitsEvent($event, $before !== null, $after !== null),
            fn (?string $actor): array => QuotaHistory::properties($actor, $before, $after, suffix: $suffix),
        );
    }

    private function writeAccess(ResourceQuota $quota): void
    {
        $rules = $quota->accessRules();

        $this->activity->write(
            (int) $quota->user_id,
            QuotaHistory::ACCESS_EVENT,
            fn (?string $actor): array => QuotaHistory::access($actor, $rules['eggs'], $rules['nodes']),
        );
    }

    /** @return array<string, list<mixed>> */
    private function access(ResourceQuota $quota, bool $original): array
    {
        $value = fn (string $field): mixed => $original ? $quota->getOriginal($field) : $quota->getAttribute($field);

        return [
            'eggs' => QuotaHistory::effectiveAccess(AccessMode::parse($value('egg_mode')), QuotaAllowlist::ids($value('allowed_egg_ids')), (bool) $value('allow_all_eggs')),
            'nodes' => QuotaHistory::effectiveAccess(AccessMode::parse($value('node_mode')), QuotaAllowlist::ids($value('allowed_node_ids')), false),
        ];
    }

    private function quota(ResourceQuota $quota, bool $original): ?Quota
    {
        $cpu = $original ? $quota->getOriginal('cpu') : $quota->cpu;
        $memory = $original ? $quota->getOriginal('memory') : $quota->memory;
        $disk = $original ? $quota->getOriginal('disk') : $quota->disk;
        $servers = $original ? $quota->getOriginal('server_limit') : $quota->server_limit;

        if ($cpu === null || $memory === null || $disk === null) {
            return null;
        }

        return new Quota((int) $cpu, (int) $memory, (int) $disk, $servers === null ? null : (int) $servers);
    }

    private function savedDefault(): ?Quota
    {
        $config = config('pelican-provisioner');

        if (!is_array($config)) {
            return null;
        }

        try {
            return DefaultQuota::parse($config);
        } catch (InvalidResourceAmountException) {
            return null;
        }
    }
}
