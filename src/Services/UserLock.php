<?php

declare(strict_types=1);

namespace PelicanProvisioner\Services;

/**
 * One lock per user so two creates cannot both pass the quota.
 */
final class UserLock
{
    public function __construct(private readonly NamedLock $lock) {}

    public function run(int $userId, callable $callback): mixed
    {
        $release = $this->lock->acquire('pp_quota_'.$userId);

        try {
            return $callback();
        } finally {
            $release();
        }
    }
}
