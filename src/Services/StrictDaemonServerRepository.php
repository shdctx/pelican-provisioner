<?php

declare(strict_types=1);

namespace PelicanProvisioner\Services;

use App\Repositories\Daemon\DaemonServerRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * The panel's deletion service only stops on a ConnectionException. An HTTP error from the node would still remove the panel row, free the quota, and leave the server running. Turning that error into a ConnectionException makes the service stop, while a forced delete still goes through. A 404 means the node has nothing left to delete. The service also carries on after any other error, such as a node token that cannot be decrypted, so those are turned into one as well.
 *
 * Panel rc.4 added $keepBackups to delete(). PHP refuses to load an override with fewer parameters, which crashed the plugin, so the argument is accepted and passed on. An optional extra parameter is still a valid override of the older delete() without one. Only the arguments the caller gave are forwarded, because older panels take none and never pass one.
 */
final class StrictDaemonServerRepository extends DaemonServerRepository
{
    public function __construct(private readonly PlacementLock $placement) {}

    public function delete(bool $keepBackups = false): void
    {
        try {
            parent::delete(...func_get_args());
        } catch (RequestException $exception) {
            if ($exception->response->status() !== 404) {
                throw new ConnectionException($exception->getMessage(), $exception->getCode(), $exception);
            }
        } catch (ConnectionException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // Code 0, because the panel reads a 404 as already gone.
            throw new ConnectionException($exception->getMessage(), 0, $exception);
        }

        $this->placement->serverOnNode = null;
    }
}
