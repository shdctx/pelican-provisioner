<?php

declare(strict_types=1);

use PelicanProvisioner\Domain\AccessMode;
use PelicanProvisioner\Domain\ProvisionerLog;
use PelicanProvisioner\Domain\Quota;
use PelicanProvisioner\Domain\QuotaHistory;
use PelicanProvisioner\Domain\ServerHistory;

it('records who changed a quota and the old and new limits', function () {
    $created = QuotaHistory::properties('ada', null, new Quota(0, 2048, 10240, 2));
    $updated = QuotaHistory::properties('ada', new Quota(100, 512, 1024, 1), new Quota(200, 1024, 2048, 0));
    $deleted = QuotaHistory::properties('ada', new Quota(200, 1024, 2048, 0), null);

    expect(QuotaHistory::EVENT)->toBe('user:provisioner.quota')
        ->and($created['actor'])->toBe('ada')
        ->and($created)->not->toHaveKey('old_cpu')
        ->and($created['new_cpu'])->toBe('unlimited')
        ->and($created['new_memory'])->toBe('2048')
        ->and($created['new_servers'])->toBe('2')
        ->and($updated['old_cpu'])->toBe('100%')
        ->and($updated['new_cpu'])->toBe('200%')
        ->and($updated['old_servers'])->toBe('1')
        ->and($updated['new_servers'])->toBe('unlimited')
        ->and($deleted)->not->toHaveKey('new_disk')
        ->and($deleted['old_disk'])->toBe('2048');
});

it('writes unlimited limits as unlimited, distinct from a quota that did not exist', function () {
    $properties = QuotaHistory::properties('ada', new Quota(0, 0, 0, 0), new Quota(0, 0, 0, null), 'no limit');
    $created = QuotaHistory::properties('ada', null, new Quota(0, 0, 0, null));

    expect($properties['old_cpu'])->toBe('no limit')
        ->and($properties['old_servers'])->toBe('no limit')
        ->and($properties['new_servers'])->toBe('no limit')
        ->and($created)->not->toHaveKey('old_servers')
        ->and($created['new_servers'])->toBe('unlimited')
        ->and(QuotaHistory::properties('  <b>ada</b>  ', null, null)['actor'])->toBe('ada');
});

it('stores memory and disk with their unit, and leaves unlimited and missing limits without one', function () {
    $properties = QuotaHistory::properties('ada', null, new Quota(100, 2048, 0, 2), suffix: ' MiB');

    expect($properties['new_memory'])->toBe('2048 MiB')
        ->and($properties['new_disk'])->toBe('unlimited')
        ->and($properties)->not->toHaveKey('old_memory')
        ->and($properties['new_cpu'])->toBe('100%')
        ->and($properties['new_servers'])->toBe('2');
});

it('names the server, owner, egg, and size in the panel log', function () {
    $created = ProvisionerLog::created('Survival', 'ada', 'Paper', 100, 2048, 0, ' MiB');
    $denied = ProvisionerLog::denied('ada', 'resize', 'not_owner', 'Survival');
    $sync = ProvisionerLog::syncFailed('Survival', 'ada', 'HTTP 500');

    expect($created)->toBe('Created server "Survival" for ada with the Paper egg (100% CPU, 2048 MiB memory, unlimited disk).')
        ->and($denied)->toContain('ada')
        ->and($denied)->toContain('Survival')
        ->and($denied)->toContain('not_owner')
        ->and($sync)->toBe('Could not sync resource limits for server "Survival" owned by ada. The node did not accept the change (HTTP 500).')
        ->and($created)->not->toBe('pelican-provisioner.created')
        ->and($denied)->not->toBe('pelican-provisioner.denied');
});

it('shows that sentence to the quota owner and keeps the old server events', function () {
    $root = dirname(__DIR__, 2);
    $observer = (string) file_get_contents($root.'/src/Observers/RecordQuotaHistory.php');
    $activity = (string) file_get_contents($root.'/src/Services/OwnerActivity.php');
    $provider = (string) file_get_contents($root.'/src/Providers/PelicanProvisionerServiceProvider.php');
    $provisioner = (string) file_get_contents($root.'/src/Services/ServerProvisioner.php');
    $english = (string) file_get_contents($root.'/lang/en/activity.php');

    expect($activity)->toContain('->subject($owner)')
        ->and($activity)->toContain('->actor($actor)')
        ->and($observer)->toContain('QuotaHistory::EVENT')
        ->and($observer)->toContain('QuotaHistory::REMOVED_EVENT')
        ->and($provider)->toContain('RecordQuotaHistory')
        ->and($provider)->toContain('RecordQuotaBanHistory')
        ->and($english)->toContain(':actor')
        ->and($english)->toContain(':old_cpu')
        ->and($english)->toContain(':new_servers')
        ->and($english)->toContain('quota_removed')
        ->and($english)->toContain('quota_ban')
        ->and($english)->toContain('quota_unban')
        ->and($provisioner)->toContain('ProvisionerLog::created')
        ->and($provisioner)->toContain('ProvisionerLog::denied')
        ->and($provisioner)->toContain('ProvisionerLog::syncFailed')
        ->and($provisioner)->toContain("'server:provisioner.create'")
        ->and($provisioner)->toContain("'server:provisioner.resources'")
        ->and($provisioner)->toContain("'server:provisioner.delete'");
});

it('names a ban without pretending it changed the limits', function () {
    expect(QuotaHistory::BAN_EVENT)->toBe('user:provisioner.quota_ban')
        ->and(QuotaHistory::UNBAN_EVENT)->toBe('user:provisioner.quota_unban')
        ->and(QuotaHistory::REMOVED_EVENT)->toBe('user:provisioner.quota_removed')
        ->and(QuotaHistory::notice('  <b>ada</b> '))->toBe(['actor' => 'ada']);
});

it('has its own event when the account had no quota before or has none after', function () {
    $dashes = ['old_cpu' => '—', 'new_cpu' => '100%'];

    expect(QuotaHistory::limitsEvent(QuotaHistory::EVENT, false, true))->toBe('user:provisioner.quota_added')
        ->and(QuotaHistory::limitsEvent(QuotaHistory::REMOVED_EVENT, true, false))->toBe('user:provisioner.quota_cleared')
        ->and(QuotaHistory::limitsEvent(QuotaHistory::EVENT, true, true))->toBe(QuotaHistory::EVENT)
        ->and(QuotaHistory::readableEvent(QuotaHistory::EVENT, $dashes))->toBe(QuotaHistory::ADDED_EVENT)
        ->and(QuotaHistory::readableEvent(QuotaHistory::REMOVED_EVENT, ['old_cpu' => '100%', 'new_cpu' => '—']))->toBe(QuotaHistory::CLEARED_EVENT)
        ->and(QuotaHistory::readableEvent(QuotaHistory::EVENT, ['old_cpu' => '100%', 'new_cpu' => '—']))->toBe(QuotaHistory::CLEARED_EVENT)
        ->and(QuotaHistory::readableEvent(QuotaHistory::REMOVED_EVENT, ['old_cpu' => '100%', 'new_cpu' => '200%']))->toBe(QuotaHistory::REMOVED_EVENT);
});

it('describes an access change with its own event and fields', function () {
    expect(QuotaHistory::ACCESS_EVENT)->toBe('user:provisioner.quota_access')
        ->and(QuotaHistory::access('  <i>ada</i> ', 'Add to the global list (2)', 'Use the global rules'))->toBe([
            'actor' => 'ada',
            'eggs' => 'Add to the global list (2)',
            'nodes' => 'Use the global rules',
        ])
        ->and(array_intersect(QuotaHistory::LIMIT_FIELDS, QuotaHistory::ACCESS_FIELDS))->toBe([]);
});

it('sees no limits change between a server limit of null and 0', function () {
    $quota = fn (int $cpu, ?int $servers): Quota => new Quota($cpu, 1, 1, $servers);

    expect(QuotaHistory::limitsDiffer($quota(1, null), $quota(1, 0)))->toBeFalse()
        ->and(QuotaHistory::limitsDiffer($quota(1, 0), $quota(1, null)))->toBeFalse()
        ->and(QuotaHistory::limitsDiffer($quota(1, null), $quota(1, 1)))->toBeTrue()
        ->and(QuotaHistory::limitsDiffer($quota(1, 2), $quota(1, 0)))->toBeTrue()
        ->and(QuotaHistory::limitsDiffer($quota(1, null), $quota(0, 0)))->toBeTrue()
        ->and(QuotaHistory::limitsDiffer(null, $quota(0, null)))->toBeTrue();
});

it('sees an access change only in what is in effect', function (array $before, array $after, bool $changed) {
    expect(QuotaHistory::effectiveAccess(...$before) !== QuotaHistory::effectiveAccess(...$after))->toBe($changed);
})->with([
    'leftover list without a mode' => [[null, [1], false], [null, [], false], false],
    'leftover switch without a mode' => [[null, [], true], [null, [], false], false],
    'switch under add' => [[AccessMode::Additive, [1], true], [AccessMode::Additive, [1], false], false],
    'switch under remove' => [[AccessMode::Negative, [1], false], [AccessMode::Negative, [1], true], false],
    'list under all eggs' => [[AccessMode::Overwrite, [1], true], [AccessMode::Overwrite, [], true], false],
    'order of a list' => [[AccessMode::Additive, [2, 1], false], [AccessMode::Additive, [1, 2], false], false],
    'another egg, same count' => [[AccessMode::Additive, [1], false], [AccessMode::Additive, [2], false], true],
    'list under remove' => [[AccessMode::Negative, [1], false], [AccessMode::Negative, [1, 2], false], true],
    'list under replace' => [[AccessMode::Overwrite, [1], false], [AccessMode::Overwrite, [], false], true],
    'switch under replace' => [[AccessMode::Overwrite, [1], false], [AccessMode::Overwrite, [1], true], true],
    'mode set with an empty list' => [[null, [], false], [AccessMode::Additive, [], false], true],
    'mode removed, list kept' => [[AccessMode::Negative, [1], false], [null, [1], false], true],
    'add to remove' => [[AccessMode::Additive, [1], false], [AccessMode::Negative, [1], false], true],
    'all eggs to add' => [[AccessMode::Overwrite, [1], true], [AccessMode::Additive, [1], true], true],
]);

it('shows the sizes of a server entry with units and 0 as unlimited', function () {
    expect(ServerHistory::readable(['egg_id' => 0, 'cpu' => 100, 'memory' => 0, 'disk' => 512, 'name' => 'x'], 'unlimited', ' MiB'))
        ->toBe(['egg_id' => 0, 'cpu' => '100%', 'memory' => 'unlimited', 'disk' => '512 MiB', 'name' => 'x']);
});
