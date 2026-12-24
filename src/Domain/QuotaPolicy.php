<?php

declare(strict_types=1);

namespace PelicanProvisioner\Domain;

/**
 * 0 on CPU, memory, or disk means unlimited. A finite quota cannot create or keep an unlimited server, and an existing 0 server consumes the whole finite quota. Setting such a server to a finite size only looks at the finite sizes of the others, or an owner of two unlimited servers could never limit either of them. A server limit of null or 0 means there is no count cap. Keeping or reducing a finite size is always allowed, so an owner who is over quota can still shrink a server.
 */
final class QuotaPolicy
{
    public function assertCanCreate(Quota $quota, Usage $usage, ResourceAmounts $requested): void
    {
        $this->assertServerSlot($quota, $usage);
        $this->assertResource($quota->cpu, $usage->cpu, $usage->unlimitedCpuServers, $requested->cpu, QuotaResource::Cpu);
        $this->assertResource($quota->memory, $usage->memory, $usage->unlimitedMemoryServers, $requested->memory, QuotaResource::Memory);
        $this->assertResource($quota->disk, $usage->disk, $usage->unlimitedDiskServers, $requested->disk, QuotaResource::Disk);
    }

    public function assertCanUpdate(Quota $quota, Usage $usage, ResourceAmounts $current, ResourceAmounts $requested): void
    {
        $baseline = $usage->without($current);

        $this->assertResize($quota->cpu, $baseline->cpu, $baseline->unlimitedCpuServers, $current->cpu, $requested->cpu, QuotaResource::Cpu);
        $this->assertResize($quota->memory, $baseline->memory, $baseline->unlimitedMemoryServers, $current->memory, $requested->memory, QuotaResource::Memory);
        $this->assertResize($quota->disk, $baseline->disk, $baseline->unlimitedDiskServers, $current->disk, $requested->disk, QuotaResource::Disk);
    }

    public function assertWithin(Quota $quota, Usage $usage): void
    {
        $cap = $quota->serverCap();

        if ($cap !== null && $usage->servers > $cap) {
            throw new QuotaViolationException(QuotaResource::Servers);
        }

        $this->assertConsumed($quota->cpu, $usage->cpu, $usage->unlimitedCpuServers, QuotaResource::Cpu);
        $this->assertConsumed($quota->memory, $usage->memory, $usage->unlimitedMemoryServers, QuotaResource::Memory);
        $this->assertConsumed($quota->disk, $usage->disk, $usage->unlimitedDiskServers, QuotaResource::Disk);
    }

    public function maximum(int $limit, int $used, int $unlimitedServers): ?int
    {
        if ($limit === 0) {
            return null;
        }

        if ($unlimitedServers > 0 || $used < 0 || $used >= $limit) {
            return 0;
        }

        return min(ResourceAmounts::ABSOLUTE_MAX, $limit - $used);
    }

    /** The largest size a server can be resized to. Keeping or reducing a finite size stays possible when the quota is already spent. */
    public function resizeMaximum(int $limit, int $used, int $unlimitedServers, int $current): ?int
    {
        $share = $this->resizeShare($limit, $used, $unlimitedServers, $current);

        return $share === null ? null : max($share, $current);
    }

    /** What the quota leaves for a server besides the others. It is below the current size when the owner is over quota. */
    public function resizeShare(int $limit, int $used, int $unlimitedServers, int $current): ?int
    {
        return $this->maximum($limit, $used, $this->blockingServers($unlimitedServers, $current));
    }

    public function remainingServers(Quota $quota, Usage $usage): ?int
    {
        $cap = $quota->serverCap();

        if ($cap === null) {
            return null;
        }

        return max(0, $cap - max(0, $usage->servers));
    }

    private function assertServerSlot(Quota $quota, Usage $usage): void
    {
        $cap = $quota->serverCap();

        if ($cap !== null && ($usage->servers < 0 || $usage->servers >= $cap)) {
            throw new QuotaViolationException(QuotaResource::Servers);
        }
    }

    private function assertResize(int $limit, int $used, int $unlimitedServers, int $current, int $requested, QuotaResource $resource): void
    {
        if ($current > 0 && $requested > 0 && $requested <= $current) {
            return;
        }

        $this->assertResource($limit, $used, $this->blockingServers($unlimitedServers, $current), $requested, $resource);
    }

    /** Other unlimited servers do not stop an unlimited server from getting a finite size, because that only reduces what the owner holds. */
    private function blockingServers(int $unlimitedServers, int $current): int
    {
        return $current === 0 ? min(0, $unlimitedServers) : $unlimitedServers;
    }

    private function assertResource(int $limit, int $used, int $unlimitedServers, int $requested, QuotaResource $resource): void
    {
        if ($requested < 0 || $requested > ResourceAmounts::ABSOLUTE_MAX || $used < 0 || $unlimitedServers < 0) {
            throw new QuotaViolationException($resource);
        }

        if ($limit === 0) {
            return;
        }

        if ($requested === 0 || $unlimitedServers > 0 || $used > $limit || $requested > ($limit - $used)) {
            throw new QuotaViolationException($resource);
        }
    }

    private function assertConsumed(int $limit, int $used, int $unlimitedServers, QuotaResource $resource): void
    {
        if ($limit === 0) {
            return;
        }

        if ($unlimitedServers > 0 || $used < 0 || $used > $limit) {
            throw new QuotaViolationException($resource);
        }
    }
}
