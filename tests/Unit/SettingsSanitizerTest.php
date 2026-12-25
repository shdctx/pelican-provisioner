<?php

declare(strict_types=1);

use PelicanProvisioner\Domain\InvalidSettingsException;
use PelicanProvisioner\Domain\SettingsSanitizer;

function sanitizer(): SettingsSanitizer
{
    return new SettingsSanitizer();
}

/** @return array<string, mixed> */
function storedSettings(): array
{
    return [
        'database_limit' => '0',
        'allocation_limit' => '0',
        'backup_limit' => '0',
        'subdomain_limit' => '0',
        'can_users_update_servers' => 'true',
        'can_users_delete_servers' => 'false',
        'deployment_tags' => 'nodes',
        'deployment_ports' => '',
        'allowed_eggs' => '5',
        'allow_all_eggs' => 'false',
    ];
}

/** What the config file makes of the tags when this value is in the environment. */
function tagsReadBack(string $value): mixed
{
    $_SERVER['PROVISIONER_DEPLOYMENT_TAGS'] = $value;

    try {
        return (require dirname(__DIR__, 2).'/config/pelican-provisioner.php')['deployment_tags'];
    } finally {
        unset($_SERVER['PROVISIONER_DEPLOYMENT_TAGS']);
    }
}

it('treats the string false as false', function () {
    $settings = sanitizer()->fromConfig([
        'database_limit' => '0',
        'allocation_limit' => '1',
        'backup_limit' => '2',
        'subdomain_limit' => '3',
        'can_users_update_servers' => 'false',
        'can_users_delete_servers' => 'true',
        'deployment_tags' => 'user_creatable_servers',
        'deployment_ports' => '',
        'allowed_eggs' => '',
        'allow_all_eggs' => 'false',
    ]);

    expect($settings->createUsable)->toBeTrue()
        ->and($settings->usersCanUpdate)->toBeFalse()
        ->and($settings->usersCanDelete)->toBeTrue()
        ->and($settings->ports)->toBe([])
        ->and($settings->allowedEggIds)->toBe([])
        ->and($settings->allowAllEggs)->toBeFalse();
});

it('reads a feature limit that does not fit every database as the largest that does', function (int|string $stored) {
    $settings = sanitizer()->fromConfig(['database_limit' => $stored] + storedSettings());

    expect($settings->createUsable)->toBeTrue()
        ->and($settings->databaseLimit)->toBe(2_147_483_647)
        ->and(sanitizer()->natural('4294967296'))->toBeNull();
})->with([4_294_967_295, '4294967295']);

it('accepts boolean values already cast by the environment loader', function () {
    $settings = sanitizer()->fromConfig([
        'database_limit' => 0,
        'allocation_limit' => 0,
        'backup_limit' => 0,
        'subdomain_limit' => 0,
        'can_users_update_servers' => false,
        'can_users_delete_servers' => true,
        'deployment_tags' => ['one', 'two'],
        'deployment_ports' => ['25565', '25565-25575'],
        'allowed_eggs' => ['4', 8],
        'allow_all_eggs' => true,
    ]);

    expect($settings->usersCanUpdate)->toBeFalse()
        ->and($settings->usersCanDelete)->toBeTrue()
        ->and($settings->allowedEggIds)->toBe([4, 8])
        ->and($settings->allowAllEggs)->toBeTrue()
        ->and($settings->ports)->toBe(['25565', '25565-25575']);
});

it('refuses to widen a corrupt tag or port list to everything', function () {
    $form = [
        'database_limit' => '0',
        'allocation_limit' => '0',
        'backup_limit' => '0',
        'can_users_update_servers' => true,
        'can_users_delete_servers' => false,
        'allow_all_eggs' => false,
        'deployment_tags' => [],
        'deployment_ports' => [],
        'allowed_eggs' => [],
    ];

    expect(fn () => sanitizer()->toEnvironment($form, false, ['deployment_tags' => "lab\nEVIL=1", 'subdomain_limit' => '0']))->toThrow(InvalidSettingsException::class)
        ->and(fn () => sanitizer()->toEnvironment($form, false, ['deployment_ports' => '80-90', 'subdomain_limit' => '0']))->toThrow(InvalidSettingsException::class);
});

it('lets an empty egg list repair a corrupt one, because it allows nothing', function () {
    $environment = sanitizer()->toEnvironment([
        'database_limit' => '0',
        'allocation_limit' => '0',
        'backup_limit' => '0',
        'can_users_update_servers' => true,
        'can_users_delete_servers' => false,
        'allow_all_eggs' => false,
        'deployment_tags' => ['nodes'],
        'deployment_ports' => [],
        'allowed_eggs' => [],
    ], false, ['allowed_eggs' => 'abc', 'subdomain_limit' => '0']);

    expect($environment['PROVISIONER_ALLOWED_EGGS'])->toBe('')
        ->and($environment['PROVISIONER_ALLOW_ALL_EGGS'])->toBe('false');
});

it('repairs a corrupt subdomain limit while its field is hidden', function (mixed $stored, string $written) {
    $form = ['deployment_tags' => ['nodes']] + storedSettings();

    expect(sanitizer()->toEnvironment($form, false, ['subdomain_limit' => $stored])['PROVISIONER_SUBDOMAIN_LIMIT'])->toBe($written);
})->with([['unlimited', '0'], ['-1', '0'], [null, '0'], ['3', '3']]);

it('leaves creation on when no default quota is saved', function () {
    $settings = sanitizer()->fromConfig(storedSettings());

    expect($settings->createUsable)->toBeTrue()
        ->and($settings->defaultQuotaInvalid)->toBeFalse()
        ->and($settings->defaultQuota)->toBeNull();
});

it('keeps creation on when only the default quota is corrupt', function () {
    $settings = sanitizer()->fromConfig(storedSettings() + [
        'default_cpu' => '100',
        'default_memory' => '',
        'default_disk' => '1',
        'default_server_limit' => '1',
    ]);

    expect($settings->createUsable)->toBeTrue()
        ->and($settings->defaultQuotaInvalid)->toBeTrue()
        ->and($settings->defaultQuota)->toBeNull()
        ->and(fn () => sanitizer()->toEnvironment([
            'database_limit' => '0',
            'allocation_limit' => '0',
            'backup_limit' => '0',
            'can_users_update_servers' => true,
            'can_users_delete_servers' => false,
            'allow_all_eggs' => false,
            'deployment_tags' => ['nodes'],
            'deployment_ports' => [],
            'allowed_eggs' => [],
            'default_cpu' => '-1',
            'default_memory' => '1',
            'default_disk' => '1',
            'default_server_limit' => '1',
        ], false, storedSettings()))->toThrow(InvalidSettingsException::class);
});

it('turns creation off when a stored setting is missing or corrupt', function (string $key, mixed $value) {
    expect(sanitizer()->fromConfig([$key => $value] + storedSettings())->createUsable)->toBeFalse();
})->with([
    'missing egg list' => ['allowed_eggs', null],
    'commas only' => ['allowed_eggs', ',,'],
    'blank entries only' => ['allowed_eggs', ' , '],
    'unreadable eggs' => ['allowed_eggs', 'abc'],
    'missing tags' => ['deployment_tags', null],
    'commas instead of tags' => ['deployment_tags', ','],
    'missing ports' => ['deployment_ports', null],
    'missing allow-all switch' => ['allow_all_eggs', null],
    'unreadable allow-all switch' => ['allow_all_eggs', 'maybe'],
    'unreadable database limit' => ['database_limit', 'abc'],
    'unreadable allocation limit' => ['allocation_limit', 'abc'],
    'unreadable backup limit' => ['backup_limit', 'abc'],
    'unreadable subdomain limit' => ['subdomain_limit', 'abc'],
    'unreadable resize switch' => ['can_users_update_servers', 'maybe'],
    'unreadable delete switch' => ['can_users_delete_servers', 'maybe'],
]);

it('reads a switch that cannot be read as off, also for the settings form', function () {
    $settings = sanitizer()->fromConfig(['can_users_update_servers' => 'maybe', 'can_users_delete_servers' => 'maybe', 'allow_all_eggs' => 'maybe'] + storedSettings());

    expect([$settings->usersCanUpdate, $settings->usersCanDelete, $settings->allowAllEggs])->toBe([false, false, false]);
});

it('allows no egg, no deleting, and no default quota until an administrator saves them', function () {
    $settings = sanitizer()->fromConfig(require dirname(__DIR__, 2).'/config/pelican-provisioner.php');

    expect($settings)
        ->createUsable->toBeTrue()
        ->usersCanDelete->toBeFalse()
        ->allowAllEggs->toBeFalse()
        ->allowedEggIds->toBe([])
        ->defaultQuota->toBeNull();
});

it('refuses tags the environment loader would expand', function () {
    expect(sanitizer()->tags('${SOME_VALUE}'))->toBeNull()
        ->and(sanitizer()->tags('$SOME_VALUE'))->toBeNull()
        ->and(sanitizer()->tags(['eu-west', 'EU (West) #2']))->toBe(['eu-west', 'EU (West) #2']);
});

it('refuses tags that would end the quotes in the environment file', function () {
    expect(sanitizer()->tags(['a"b']))->toBeNull()
        ->and(sanitizer()->tags(['a\\b']))->toBeNull();
});

it('counts the characters of a tag, not its bytes', function () {
    expect(sanitizer()->tags([str_repeat('ü', 100)]))->toBe([str_repeat('ü', 100)])
        ->and(sanitizer()->tags([str_repeat('ü', 101)]))->toBeNull();
});

it('refuses a tag list that env() would read back as something else', function (string $tags) {
    expect(sanitizer()->tags(explode(',', $tags)))->toBeNull();
})->with(['true', 'False', '(true)', '(false)', 'null', '(NULL)', 'empty', 'Empty', '(empty)', "'eu'", "''", "'eu','us'"]);

it('accepts every other tag list, because env() only converts a complete value', function (string $tags) {
    $stored = tagsReadBack($tags);

    expect(sanitizer()->tags(explode(',', $tags)))->toBe(explode(',', $tags))
        ->and(sanitizer()->tags($stored))->toBe(explode(',', $tags));
})->with(['user_creatable_servers', 'true,eu', 'eu,empty', 'null,null', 'trueish', 'empty nodes', '(empty', "it's #1", "'", "'eu',us"]);

it('turns creation off when the stored tags are a word env() converts', function (string $word) {
    $stored = tagsReadBack($word);

    expect(sanitizer()->fromConfig(['deployment_tags' => $stored] + storedSettings())->createUsable)->toBeFalse()
        ->and(sanitizer()->listError('deployment_tags', [], ['deployment_tags' => $stored]))->toBe('repair');
})->with(['true', 'false', 'null', 'empty', '(EMPTY)']);

it('still reads an empty tag setting as every public node', function () {
    $stored = tagsReadBack('');

    expect(sanitizer()->fromConfig(['deployment_tags' => $stored] + storedSettings()))
        ->createUsable->toBeTrue()
        ->tags->toBe([]);
});

it('accepts far more eggs than tags or ports', function () {
    $ids = range(1, SettingsSanitizer::EGG_LIMIT);

    expect(sanitizer()->eggs($ids))->toBe($ids)
        ->and(sanitizer()->eggs(implode(',', $ids)))->toBe($ids)
        ->and(sanitizer()->eggs([...$ids, SettingsSanitizer::EGG_LIMIT + 1]))->toBeNull()
        ->and(sanitizer()->tags(array_map(strval(...), range(1, 101))))->toBeNull();
});

it('writes only safe environment values', function () {
    $environment = sanitizer()->toEnvironment([
        'database_limit' => '1',
        'allocation_limit' => '2',
        'backup_limit' => '3',
        'subdomain_limit' => '4',
        'can_users_update_servers' => false,
        'can_users_delete_servers' => false,
        'allow_all_eggs' => false,
        'deployment_tags' => ['user_creatable_servers'],
        'deployment_ports' => ['25565-25665'],
        'allowed_eggs' => [9],
    ], true, []);

    expect($environment['PROVISIONER_CAN_USERS_UPDATE_SERVERS'])->toBe('false')
        ->and($environment['PROVISIONER_DEPLOYMENT_TAGS'])->toBe('user_creatable_servers')
        ->and($environment['PROVISIONER_ALLOWED_EGGS'])->toBe('9')
        ->and(implode('', $environment))->not->toContain("\n");
});

it('fails closed when a port range would be ignored or too large', function () {
    $settings = sanitizer()->fromConfig([
        'database_limit' => '0',
        'allocation_limit' => '0',
        'backup_limit' => '0',
        'subdomain_limit' => '0',
        'can_users_update_servers' => 'true',
        'can_users_delete_servers' => 'false',
        'deployment_tags' => 'nodes',
        'deployment_ports' => '80-90',
        'allowed_eggs' => '1',
        'allow_all_eggs' => 'false',
    ]);

    expect($settings->createUsable)->toBeFalse()
        ->and(sanitizer()->validPort('25565'))->toBeTrue()
        ->and(sanitizer()->validPort('1024-2023'))->toBeTrue()
        ->and(sanitizer()->validPort('1024-2024'))->toBeFalse()
        ->and(sanitizer()->validPort('2000-1000'))->toBeFalse()
        ->and(sanitizer()->validPort('0'))->toBeFalse()
        ->and(sanitizer()->validPort('65535'))->toBeTrue()
        ->and(sanitizer()->validPort('65536'))->toBeFalse();
});

it('stores the default under names 0.3.0 never wrote, so an upgrade does not open self-service', function () {
    $environment = sanitizer()->toEnvironment([
        'database_limit' => 0,
        'allocation_limit' => 0,
        'backup_limit' => 0,
        'can_users_update_servers' => true,
        'can_users_delete_servers' => false,
        'allow_all_eggs' => false,
        'default_cpu' => 50,
        'default_memory' => 512,
        'default_disk' => 1024,
        'default_server_limit' => 1,
    ], false, storedSettings());
    $config = (string) file_get_contents(dirname(__DIR__, 2).'/config/pelican-provisioner.php');

    expect($environment)->toMatchArray([
        'PROVISIONER_GRANT_CPU' => '50',
        'PROVISIONER_GRANT_MEMORY' => '512',
        'PROVISIONER_GRANT_DISK' => '1024',
        'PROVISIONER_GRANT_SERVER_LIMIT' => '1',
    ])
        ->and(array_keys($environment))->not->toContain('PROVISIONER_DEFAULT_CPU')
        ->and($config)->toContain("env('PROVISIONER_GRANT_CPU'")
        ->and($config)->not->toContain("env('PROVISIONER_DEFAULT_");
});
