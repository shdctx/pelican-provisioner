<?php

declare(strict_types=1);

namespace PelicanProvisioner\Services;

use App\Repositories\Daemon\DaemonServerRepository;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * The panel saves a new server, commits, and then calls the node, all in one method. This call is the first point where the port and the size are visible to other requests, so the placement lock is given back here.
 *
 * $more accepts any parameter a later panel adds to these methods. PHP refuses to load an override with fewer parameters than its parent, which is how panel rc.4 crashed this plugin.
 */
final class PlacingDaemonServerRepository extends DaemonServerRepository
{
    /** The status the node or a proxy in front of it answered with, or null without an answer. The exception does not always tell it, because the panel replaces an error from a node with another token by a plain ConnectionException. */
    private ?int $status = null;

    public function __construct(private readonly PlacementLock $placement) {}

    public function getHttpClient(array $headers = [], mixed ...$more): PendingRequest
    {
        return parent::getHttpClient($headers, ...$more)->withResponseMiddleware(function (ResponseInterface $response): ResponseInterface {
            $this->status = $response->getStatusCode();

            return $response;
        });
    }

    public function create(bool $startOnCompletion = true, mixed ...$more): void
    {
        $this->placement->savedServerId = $this->server?->id;
        $this->placement->serverOnNode = $this->server;
        $this->placement->release();
        $this->status = null;

        try {
            parent::create($startOnCompletion, ...$more);
        } catch (Throwable $exception) {
            if (!$this->nodeMayHaveIt($exception)) {
                $this->placement->serverOnNode = null;
            }

            throw $exception;
        }
    }

    /** Wings only answers with an error when it did not take the server. So the node may have it when no answer came back, or when a proxy gave up waiting for one (504, or 524 from Cloudflare). */
    private function nodeMayHaveIt(Throwable $exception): bool
    {
        if ($this->status !== null) {
            return in_array($this->status, [504, 524], true);
        }

        return $exception instanceof ConnectionException && !$exception->getPrevious() instanceof ConnectException;
    }
}
