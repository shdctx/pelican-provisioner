<?php

declare(strict_types=1);

namespace PelicanProvisioner\Services;

/**
 * The unit the panel is set to show memory and disk in.
 */
final class MemoryUnit
{
    public static function name(): string
    {
        return config('panel.use_binary_prefix') ? 'MiB' : 'MB';
    }
}
