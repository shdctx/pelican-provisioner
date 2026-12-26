<?php

declare(strict_types=1);

namespace PelicanProvisioner\Domain;

enum ProvisioningFailure: string
{
    case Forbidden = 'forbidden';
    case EggNotAllowed = 'egg_not_allowed';
    case NodeNotAllowed = 'node_not_allowed';
    case Quota = 'quota_exceeded';
    case NoNode = 'no_viable_node_found';
    case NoAllocation = 'no_viable_allocation_found';
    case NodeFull = 'node_full';
    case NoAnswer = 'node_did_not_answer';
    case Variables = 'invalid_variables';
    case FixedVariables = 'invalid_fixed_variables';
    case Busy = 'busy';
    case RateLimited = 'rate_limited';
    case InvalidSettings = 'invalid_settings';
    case InvalidName = 'invalid_name';
    case Unknown = 'unknown_server_creation_error';
}
