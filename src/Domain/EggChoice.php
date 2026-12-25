<?php

declare(strict_types=1);

namespace PelicanProvisioner\Domain;

final readonly class EggChoice
{
    /**
     * @param  list<int>  $ids
     * @param  list<int>  $excludedIds
     */
    public function __construct(
        public bool $allowAll,
        public array $ids,
        public array $excludedIds = [],
    ) {}

    /** An empty list allows nothing. Every egg is only available through the explicit $allowAll setting. Excluded ids are refused even then, so a user can lose eggs from an otherwise open list. */
    public function permits(int $eggId): bool
    {
        if ($eggId <= 0 || in_array($eggId, $this->excludedIds, true)) {
            return false;
        }

        return $this->allowAll || in_array($eggId, $this->ids, true);
    }
}
