<?php

declare(strict_types=1);

namespace PelicanProvisioner\Domain;

/**
 * Sentences for the panel log. The message is the whole line in that viewer, so the ids stay in the structured context.
 */
final class ProvisionerLog
{
    public static function created(string $server, string $owner, string $egg, int $cpu, int $memory, int $disk, string $unit): string
    {
        return sprintf(
            'Created server "%s" for %s with the %s egg (%s CPU, %s memory, %s disk).',
            self::plain($server),
            self::plain($owner),
            self::plain($egg),
            self::size($cpu, '%'),
            self::size($memory, $unit),
            self::size($disk, $unit),
        );
    }

    public static function denied(string $owner, string $action, string $reason, ?string $server): string
    {
        $target = $server === null || trim($server) === ''
            ? 'no server'
            : 'server "'.self::plain($server).'"';

        return sprintf(
            'Refused %s for %s on %s (%s).',
            self::plain($action),
            self::plain($owner),
            $target,
            self::plain($reason),
        );
    }

    /** @param list<string> $variables */
    public static function fixedVariablesInvalid(string $owner, string $egg, array $variables): string
    {
        return sprintf(
            'Could not create a server for %s with the %s egg. Its default is missing or invalid for variables the user cannot change: %s.',
            self::plain($owner),
            self::plain($egg),
            self::plain(implode(', ', $variables)),
        );
    }

    public static function syncFailed(string $server, string $owner, string $reason): string
    {
        return sprintf(
            'Could not sync resource limits for server "%s" owned by %s. The node did not accept the change (%s).',
            self::plain($server),
            self::plain($owner),
            self::plain($reason),
        );
    }

    public static function leftOnNode(string $uuid, string $node, string $port): string
    {
        return sprintf(
            'Server %s was removed from the panel, but node "%s" did not confirm that it deleted it. It may still exist there and use port %s. Remove it on the node.',
            self::plain($uuid),
            self::plain($node),
            self::plain($port),
        );
    }

    private static function size(int $value, string $unit): string
    {
        return $value === 0 ? 'unlimited' : $value.$unit;
    }

    private static function plain(string $value): string
    {
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', $value));

        if ($value === '') {
            return 'unknown';
        }

        if (mb_strlen($value) > 255) {
            return mb_substr($value, 0, 255);
        }

        return $value;
    }
}
