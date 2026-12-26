<?php

declare(strict_types=1);

namespace PelicanProvisioner\Domain;

/**
 * The activity entries of a server. They store plain numbers, and 0 means unlimited, so the sizes get their unit when an entry is read.
 */
final class ServerHistory
{
    public const string CREATE_EVENT = 'server:provisioner.create';

    public const string RESIZE_EVENT = 'server:provisioner.resources';

    public const string DELETE_EVENT = 'server:provisioner.delete';

    public const array SIZE_EVENTS = [self::CREATE_EVENT, self::RESIZE_EVENT];

    /**
     * @param  array<array-key, mixed>  $properties
     * @return array<array-key, mixed>
     */
    public static function readable(array $properties, string $unlimited, string $suffix): array
    {
        foreach (['cpu' => '%', 'memory' => $suffix, 'disk' => $suffix] as $field => $unit) {
            foreach (['', 'old_', 'new_'] as $prefix) {
                $value = $properties[$prefix.$field] ?? null;

                if (is_int($value)) {
                    $properties[$prefix.$field] = $value === 0 ? $unlimited : $value.$unit;
                }
            }
        }

        return $properties;
    }
}
