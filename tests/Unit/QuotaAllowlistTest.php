<?php

declare(strict_types=1);

use PelicanProvisioner\Domain\AccessMode;
use PelicanProvisioner\Domain\QuotaAllowlist;

it('keeps the global rules when a quota has no mode', function () {
    $allowlist = new QuotaAllowlist();
    $choice = $allowlist->eggs(false, [5], null, [9]);
    $open = $allowlist->eggs(true, [], null, [9]);

    expect($choice->permits(5))->toBeTrue()
        ->and($choice->permits(9))->toBeFalse()
        ->and($open->allowAll)->toBeTrue()
        ->and($open->permits(9))->toBeTrue()
        ->and($allowlist->nodes([1, 2], null, [3]))->toBe([1, 2])
        ->and($allowlist->placement(null, [1, 2], null)->nodeIds)->toBe([1, 2])
        ->and($allowlist->placement(1, [1, 2], null)->rejected)->toBeTrue();
});

it('adds eggs and nodes the global rules do not allow', function () {
    $allowlist = new QuotaAllowlist();
    $choice = $allowlist->eggs(false, [5], AccessMode::Additive, [9]);

    expect($choice->permits(5))->toBeTrue()
        ->and($choice->permits(9))->toBeTrue()
        ->and($allowlist->nodes([1], AccessMode::Additive, [4]))->toBe([1, 4])
        ->and($allowlist->placement(4, [1, 4], AccessMode::Additive)->nodeIds)->toBe([4]);
});

it('removes eggs and nodes from the global rules', function () {
    $allowlist = new QuotaAllowlist();
    $finite = $allowlist->eggs(false, [5, 6], AccessMode::Negative, [6]);
    $open = $allowlist->eggs(true, [], AccessMode::Negative, [6]);

    expect($finite->permits(5))->toBeTrue()
        ->and($finite->permits(6))->toBeFalse()
        ->and($open->permits(8))->toBeTrue()
        ->and($open->permits(6))->toBeFalse()
        ->and($allowlist->nodes([1, 2], AccessMode::Negative, [2]))->toBe([1]);
});

it('replaces the global rules with the quota selection', function () {
    $allowlist = new QuotaAllowlist();
    $oneEgg = $allowlist->eggs(false, [5, 6], AccessMode::Overwrite, [9]);
    $none = $allowlist->eggs(true, [], AccessMode::Overwrite, []);
    $everyEgg = $allowlist->eggs(false, [5], AccessMode::Overwrite, [], true);
    $oneNode = $allowlist->nodes([1, 2], AccessMode::Overwrite, [4]);

    expect($oneEgg->permits(9))->toBeTrue()
        ->and($oneEgg->permits(5))->toBeFalse()
        ->and($none->permits(5))->toBeFalse()
        ->and($everyEgg->permits(12))->toBeTrue()
        ->and($oneNode)->toBe([4])
        ->and($allowlist->placement(4, $oneNode, AccessMode::Overwrite)->rejected)->toBeFalse()
        ->and($allowlist->placement(1, $oneNode, AccessMode::Overwrite)->rejected)->toBeTrue()
        ->and($allowlist->placement(null, $oneNode, AccessMode::Overwrite)->rejected)->toBeTrue();
});

it('reads node lists by their values, so a filtered list keeps its nodes', function () {
    $allowlist = new QuotaAllowlist();

    expect($allowlist->nodes([1], AccessMode::Overwrite, [0 => 4, 2 => 8]))->toBe([4, 8])
        ->and($allowlist->nodes([0 => 1, 2 => 2], AccessMode::Negative, []))->toBe([1, 2]);
});

it('reads a stored list whose keys have gaps, so a remove list still removes', function () {
    $allowlist = new QuotaAllowlist();
    $gapped = [1 => 5, 3 => 7];

    expect(QuotaAllowlist::ids($gapped))->toBe([5, 7])
        ->and(QuotaAllowlist::ids('{"1":5,"3":7}'))->toBe([5, 7])
        ->and($allowlist->eggs(false, [4, 5, 7], 'negative', $gapped)->ids)->toBe([4])
        ->and($allowlist->eggs(true, [], 'negative', $gapped)->excludedIds)->toBe([5, 7])
        ->and($allowlist->nodes([1, 5, 7], 'negative', $gapped))->toBe([1]);
});
