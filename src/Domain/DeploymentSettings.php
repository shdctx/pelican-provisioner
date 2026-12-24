<?php

declare(strict_types=1);

namespace PelicanProvisioner\Domain;

final readonly class DeploymentSettings
{
    /**
     * @param  list<string>  $tags
     * @param  list<string>  $ports
     * @param  list<int>  $allowedEggIds
     */
    public function __construct(
        public bool $createUsable,
        public int $databaseLimit,
        public int $allocationLimit,
        public int $backupLimit,
        public int $subdomainLimit,
        public bool $usersCanUpdate,
        public bool $usersCanDelete,
        public array $tags,
        public array $ports,
        public array $allowedEggIds,
        public bool $allowAllEggs,
        public ?Quota $defaultQuota = null,
        public bool $defaultQuotaInvalid = false,
    ) {}

    public static function blocked(): self
    {
        return new self(false, 0, 0, 0, 0, false, false, [], [], [], false);
    }

    /** The panel counts the server's first port against its allocation limit, so the extra ports come on top of that one. 0 stays 0, which adds none. */
    public function serverAllocationLimit(): int
    {
        return $this->allocationLimit === 0 ? 0 : min(ResourceAmounts::ABSOLUTE_MAX, $this->allocationLimit + 1);
    }
}
