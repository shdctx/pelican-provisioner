<?php

declare(strict_types=1);

use PelicanProvisioner\Domain\UpdateManifest;

it('publishes one wildcard manifest for the release zip', function () {
    $root = dirname(__DIR__, 2);
    $plugin = json_decode((string) file_get_contents($root.'/plugin.json'), true, flags: JSON_THROW_ON_ERROR);
    $workflow = (string) file_get_contents($root.'/.github/workflows/release.yml');

    expect(UpdateManifest::document('0.4.0', 'abc123'))->toBe([
        '*' => [
            'version' => '0.4.0',
            'download_url' => 'https://github.com/HttpRafa/pelican-provisioner/releases/download/v0.4.0/pelican-provisioner-0.4.0.zip',
            'sha256' => 'abc123',
        ],
    ])
        ->and($plugin['version'])->toMatch('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/')
        ->and($plugin['update_url'])->toBe(UpdateManifest::updateUrl())
        ->and($workflow)->toContain('scripts/write-update-json.php')
        ->and($workflow)->toContain('dist/update.json');
});

it('only tells the release that replaced the tables to uninstall', function () {
    expect(UpdateManifest::releaseNotes('0.4.0'))->toContain('Uninstall')
        ->and(UpdateManifest::releaseNotes('0.4.1'))->not->toContain('Uninstall')
        ->and(UpdateManifest::releaseNotes('1.0.0'))->not->toContain('Uninstall');
});

it('tells every later release that extra allocations count differently', function (string $version) {
    expect(UpdateManifest::releaseNotes($version))->toContain('extra allocations');
})->with(['0.5.1', '1.0.0']);

it('sends users of 0.3.0 and older to the upgrade guide', function () {
    expect(UpdateManifest::releaseNotes('0.5.1'))->toContain('https://github.com/HttpRafa/pelican-provisioner/blob/main/MIGRATE.md');
});

it('sets the version from the tag on the release branch', function () {
    $workflow = (string) file_get_contents(dirname(__DIR__, 2).'/.github/workflows/release.yml');

    expect($workflow)->toContain('"version": "0.0.0-nightly"')
        ->and($workflow)->toContain('release/$TAG')
        ->and($workflow)->toContain('--draft');
});

it('puts the list of merged pull requests below the upgrade note', function () {
    $workflow = (string) file_get_contents(dirname(__DIR__, 2).'/.github/workflows/release.yml');

    expect($workflow)->toMatch('/gh release create .*--notes-file dist\/release-notes\.md --generate-notes/');
});
