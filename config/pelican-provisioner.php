<?php

use Illuminate\Support\Env;

// Stored as raw strings. Casting env('false') with (bool) is true in PHP, which would turn the delete switch on.
// The default uses GRANT names because 0.3.0 gave PROVISIONER_DEFAULT_* only to new accounts. Uninstalling keeps the environment file, so reading those names would open self-service to every user on upgrade.
// env() reads the word empty as an empty tag list, which would open every public node. Null is refused instead, so creation stays off until the tags are saved again.

return [
    'database_limit' => env('PROVISIONER_DATABASE_LIMIT', '0'),
    'allocation_limit' => env('PROVISIONER_ALLOCATION_LIMIT', '0'),
    'backup_limit' => env('PROVISIONER_BACKUP_LIMIT', '0'),
    'subdomain_limit' => env('PROVISIONER_SUBDOMAIN_LIMIT', '0'),
    'can_users_update_servers' => env('PROVISIONER_CAN_USERS_UPDATE_SERVERS', 'true'),
    'can_users_delete_servers' => env('PROVISIONER_CAN_USERS_DELETE_SERVERS', 'false'),
    'deployment_tags' => in_array(strtolower((string) Env::getRepository()->get('PROVISIONER_DEPLOYMENT_TAGS')), ['empty', '(empty)'], true)
        ? null
        : env('PROVISIONER_DEPLOYMENT_TAGS', 'user_creatable_servers'),
    'deployment_ports' => env('PROVISIONER_DEPLOYMENT_PORTS', ''),
    'allowed_eggs' => env('PROVISIONER_ALLOWED_EGGS', ''),
    'allow_all_eggs' => env('PROVISIONER_ALLOW_ALL_EGGS', 'false'),
    'default_cpu' => env('PROVISIONER_GRANT_CPU', ''),
    'default_memory' => env('PROVISIONER_GRANT_MEMORY', ''),
    'default_disk' => env('PROVISIONER_GRANT_DISK', ''),
    'default_server_limit' => env('PROVISIONER_GRANT_SERVER_LIMIT', ''),
];
