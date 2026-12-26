<?php

declare(strict_types=1);

namespace PelicanProvisioner\Domain;

/** Nothing here uses this any more. Version 0.5.0 does, and PHP can still run its cached files for up to two seconds after an update. Without this file, all server pages would fail until then. Remove it one release later. */
enum GrantSource: string
{
    case Override = 'override';
    case Default = 'default';
}
