<?php

declare(strict_types=1);

namespace PelicanProvisioner\Domain;

final readonly class ResourceAmounts
{
    /** The largest amount anyone may enter. PostgreSQL has no unsigned integer, so the columns of the panel and of this plugin end here on that database. */
    public const int ABSOLUTE_MAX = 2_147_483_647;

    /** The largest amount a row on MySQL, MariaDB, or SQLite may already hold from before ABSOLUTE_MAX was lowered. Reading and adding up stored amounts goes up to here, or a quota above ABSOLUTE_MAX would count less than is really used. */
    public const int STORED_MAX = 4_294_967_295;

    public function __construct(
        public int $cpu,
        public int $memory,
        public int $disk,
    ) {}

    public function growthFrom(self $current): self
    {
        return new self(
            max(0, $this->cpu - $current->cpu),
            max(0, $this->memory - $current->memory),
            max(0, $this->disk - $current->disk),
        );
    }

    public function isZero(): bool
    {
        return $this->cpu === 0 && $this->memory === 0 && $this->disk === 0;
    }
}
