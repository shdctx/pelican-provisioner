<?php

declare(strict_types=1);

namespace PelicanProvisioner\Services;

use Closure;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Connection;
use PelicanProvisioner\Domain\ProvisioningException;
use PelicanProvisioner\Domain\ProvisioningFailure;
use Throwable;

/**
 * MySQL and MariaDB use GET_LOCK, which survives across Octane workers. Other databases use the cache lock. The wait is short because a waiting request keeps a PHP worker busy.
 */
final class NamedLock
{
    private const int WAIT_SECONDS = 3;

    private const int CACHE_LOCK_SECONDS = 120;

    public function __construct(
        private readonly Connection $connection,
        private readonly CacheManager $cache,
    ) {}

    /** @return Closure(): void Releases the lock. */
    public function acquire(string $name): Closure
    {
        if (in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $name = self::databaseName($name);
            $row = $this->connection->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$name, self::WAIT_SECONDS]);

            if ($this->acquired($row) !== 1) {
                throw new ProvisioningException(ProvisioningFailure::Busy);
            }

            return function () use ($name): void {
                $this->connection->select('SELECT RELEASE_LOCK(?)', [$name]);
            };
        }

        try {
            $lock = $this->cache->lock($name, self::CACHE_LOCK_SECONDS);
            $lock->block(self::WAIT_SECONDS);
        } catch (LockTimeoutException) {
            throw new ProvisioningException(ProvisioningFailure::Busy);
        } catch (Throwable $exception) {
            report($exception);

            throw new ProvisioningException(ProvisioningFailure::Busy);
        }

        // A create releases its lock after the server row is saved and before the node is called. An unreachable cache must not end the create there, because the row would stay "installing". The lock expires by itself.
        return static function () use ($lock): void {
            try {
                $lock->release();
            } catch (Throwable $exception) {
                report($exception);
            }
        };
    }

    /** GET_LOCK names are shared by everyone on the database server, so each panel derives its own names from its key. They may have 64 characters. */
    public static function databaseName(string $name): string
    {
        return 'pp_'.substr(hash_hmac('sha256', $name, (string) config('app.key')), 0, 60);
    }

    private function acquired(mixed $row): int
    {
        if (is_object($row) && isset($row->acquired)) {
            return (int) $row->acquired;
        }

        if (is_array($row) && isset($row['acquired'])) {
            return (int) $row['acquired'];
        }

        return 0;
    }
}
