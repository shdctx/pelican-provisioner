<?php

declare(strict_types=1);

use PelicanProvisioner\Domain\Quota;
use PelicanProvisioner\Domain\QuotaPolicy;
use PelicanProvisioner\Domain\QuotaResource;
use PelicanProvisioner\Domain\QuotaViolationException;
use PelicanProvisioner\Domain\ResourceAmounts;
use PelicanProvisioner\Domain\Usage;
use PelicanProvisioner\Domain\UsageFactory;

function quotaPolicy(): QuotaPolicy
{
    return new QuotaPolicy();
}

it('allows a request that fits a finite quota', function () {
    $quota = new Quota(200, 2048, 4096, 2);
    $usage = Usage::fromServers([new ResourceAmounts(50, 512, 1024)]);

    quotaPolicy()->assertCanCreate($quota, $usage, new ResourceAmounts(100, 512, 1024));

    expect(quotaPolicy()->maximum(200, 50, 0))->toBe(150);
});

it('rejects a request over the remaining quota', function () {
    $quota = new Quota(100, 1024, 1024, null);

    expect(fn () => quotaPolicy()->assertCanCreate(
        $quota,
        Usage::fromServers([new ResourceAmounts(80, 0, 0)]),
        new ResourceAmounts(30, 128, 128),
    ))->toThrow(fn (QuotaViolationException $exception) => $exception->resource === QuotaResource::Cpu);
});

it('rejects an unlimited server when the quota is finite', function () {
    expect(fn () => quotaPolicy()->assertCanCreate(
        new Quota(100, 1024, 1024, null),
        Usage::none(),
        new ResourceAmounts(0, 128, 128),
    ))->toThrow(QuotaViolationException::class);
});

it('allows an unlimited server when that resource quota is unlimited', function () {
    quotaPolicy()->assertCanCreate(
        new Quota(0, 0, 0, null),
        Usage::none(),
        new ResourceAmounts(0, 0, 0),
    );

    expect(quotaPolicy()->maximum(0, 0, 0))->toBeNull();
});

it('treats an existing unlimited server as consuming a finite quota', function () {
    $usage = Usage::fromServers([new ResourceAmounts(0, 512, 512)]);

    expect(fn () => quotaPolicy()->assertCanCreate(
        new Quota(200, 4096, 4096, null),
        $usage,
        new ResourceAmounts(50, 512, 512),
    ))->toThrow(fn (QuotaViolationException $exception) => $exception->resource === QuotaResource::Cpu);
});

it('lets an owner turn their unlimited server into a finite one that fits', function () {
    $usage = Usage::fromServers([new ResourceAmounts(0, 512, 512)]);

    expect(fn () => quotaPolicy()->assertCanUpdate(
        new Quota(200, 4096, 4096, null),
        $usage,
        new ResourceAmounts(0, 512, 512),
        new ResourceAmounts(100, 512, 512),
    ))->not->toThrow(QuotaViolationException::class);
});

it('lets an owner of several unlimited servers limit them one at a time', function () {
    $quota = new Quota(200, 4096, 4096, null);
    $unlimited = new ResourceAmounts(0, 512, 512);
    $finite = new ResourceAmounts(50, 512, 512);
    $usage = Usage::fromServers([$unlimited, $unlimited, $finite]);
    $resize = fn (ResourceAmounts $current, int $cpu): Closure => fn () => quotaPolicy()->assertCanUpdate($quota, $usage, $current, new ResourceAmounts($cpu, 512, 512));

    expect($resize($unlimited, 150))->not->toThrow(QuotaViolationException::class)
        ->and($resize($unlimited, 151))->toThrow(QuotaViolationException::class)
        ->and($resize($unlimited, 0))->toThrow(QuotaViolationException::class)
        ->and($resize($finite, 51))->toThrow(QuotaViolationException::class)
        ->and($resize($finite, 50))->not->toThrow(QuotaViolationException::class)
        ->and(fn () => quotaPolicy()->assertCanCreate($quota, $usage, new ResourceAmounts(10, 512, 512)))->toThrow(QuotaViolationException::class);
});

it('offers the same maximum for a resize as it accepts', function () {
    expect(quotaPolicy()->resizeMaximum(200, 50, 1, 0))->toBe(150)
        ->and(quotaPolicy()->resizeMaximum(200, 250, 1, 0))->toBe(0)
        ->and(quotaPolicy()->resizeMaximum(200, 0, 2, 50))->toBe(50)
        ->and(quotaPolicy()->resizeMaximum(200, 100, 0, 50))->toBe(100)
        ->and(quotaPolicy()->resizeMaximum(200, 250, 0, 50))->toBe(50)
        ->and(quotaPolicy()->resizeMaximum(0, 50, 1, 0))->toBeNull();
});

it('leaves an owner who is over quota only the share inside the quota', function () {
    expect(quotaPolicy()->resizeShare(500, 0, 0, 1000))->toBe(500)
        ->and(quotaPolicy()->resizeShare(500, 600, 0, 1000))->toBe(0)
        ->and(quotaPolicy()->resizeShare(200, 50, 1, 0))->toBe(150)
        ->and(quotaPolicy()->resizeShare(200, 50, 1, 50))->toBe(0)
        ->and(quotaPolicy()->resizeShare(0, 50, 1, 0))->toBeNull();
});

it('lets an owner who is over quota shrink but not grow', function () {
    $quota = new Quota(100, 1024, 1024, null);
    $current = new ResourceAmounts(90, 512, 512);
    $usage = Usage::fromServers([$current, $current, $current]);

    expect(fn () => quotaPolicy()->assertCanUpdate($quota, $usage, $current, new ResourceAmounts(10, 512, 256)))->not->toThrow(QuotaViolationException::class)
        ->and(fn () => quotaPolicy()->assertCanUpdate($quota, $usage, $current, new ResourceAmounts(91, 512, 512)))->toThrow(QuotaViolationException::class);
});

it('does not treat a resize to unlimited as shrinking', function () {
    $current = new ResourceAmounts(90, 512, 512);

    expect(fn () => quotaPolicy()->assertCanUpdate(
        new Quota(100, 1024, 1024, null),
        Usage::fromServers([$current]),
        $current,
        new ResourceAmounts(0, 512, 512),
    ))->toThrow(QuotaViolationException::class);
});

it('measures only the growth of a resize', function () {
    $growth = (new ResourceAmounts(150, 100, 512))->growthFrom(new ResourceAmounts(100, 200, 512));

    expect($growth)->toEqual(new ResourceAmounts(50, 0, 0))
        ->and($growth->isZero())->toBeFalse()
        ->and((new ResourceAmounts(1, 1, 1))->growthFrom(new ResourceAmounts(2, 2, 2))->isZero())->toBeTrue();
});

it('enforces the server count and treats zero as no cap', function () {
    expect(fn () => quotaPolicy()->assertCanCreate(
        new Quota(0, 0, 0, 1),
        Usage::fromServers([new ResourceAmounts(10, 10, 10)]),
        new ResourceAmounts(10, 10, 10),
    ))->toThrow(fn (QuotaViolationException $exception) => $exception->resource === QuotaResource::Servers);

    quotaPolicy()->assertCanCreate(
        new Quota(0, 0, 0, 0),
        Usage::fromServers([new ResourceAmounts(10, 10, 10)]),
        new ResourceAmounts(10, 10, 10),
    );
});

it('fails closed when stored usage is already over the cap', function () {
    expect(fn () => quotaPolicy()->assertWithin(
        new Quota(100, 1024, 1024, 1),
        new Usage(150, 100, 100, 1, 0, 0, 0),
    ))->toThrow(QuotaViolationException::class);
});

it('limits every resource on its own', function (string $resource) {
    $quota = new Quota(100, 100, 100, null);
    $size = fn (int $amount): ResourceAmounts => new ResourceAmounts(...[...['cpu' => 10, 'memory' => 10, 'disk' => 10], $resource => $amount]);
    $usage = Usage::fromServers([$size(60)]);

    expect(fn () => quotaPolicy()->assertCanCreate($quota, $usage, $size(41)))->toThrow(QuotaViolationException::class)
        ->and(fn () => quotaPolicy()->assertCanCreate($quota, $usage, $size(40)))->not->toThrow(QuotaViolationException::class)
        ->and(fn () => quotaPolicy()->assertCanUpdate($quota, $usage, $size(60), $size(101)))->toThrow(QuotaViolationException::class)
        ->and(fn () => quotaPolicy()->assertCanUpdate($quota, $usage, $size(60), $size(100)))->not->toThrow(QuotaViolationException::class)
        ->and(fn () => quotaPolicy()->assertWithin($quota, Usage::fromServers([$size(60), $size(41)])))->toThrow(QuotaViolationException::class)
        ->and(fn () => quotaPolicy()->assertWithin($quota, Usage::fromServers([$size(0)])))->toThrow(QuotaViolationException::class)
        ->and(fn () => quotaPolicy()->assertWithin($quota, Usage::fromServers([$size(60), $size(40)])))->not->toThrow(QuotaViolationException::class);
})->with(['cpu', 'memory', 'disk']);

it('notices one server too many after a create', function () {
    $one = new ResourceAmounts(1, 1, 1);

    expect(fn () => quotaPolicy()->assertWithin(new Quota(0, 0, 0, 1), Usage::fromServers([$one, $one])))->toThrow(QuotaViolationException::class)
        ->and(fn () => quotaPolicy()->assertWithin(new Quota(0, 0, 0, 1), Usage::fromServers([$one])))->not->toThrow(QuotaViolationException::class);
});

it('rejects values above the database ceiling', function () {
    expect(fn () => quotaPolicy()->assertCanCreate(
        new Quota(0, 0, 0, null),
        Usage::none(),
        new ResourceAmounts(2_147_483_648, 1, 1),
    ))->toThrow(QuotaViolationException::class)
        ->and(quotaPolicy()->maximum(4_294_967_295, 0, 0))->toBe(2_147_483_647);

    quotaPolicy()->assertCanCreate(new Quota(0, 0, 0, null), Usage::none(), new ResourceAmounts(2_147_483_647, 1, 1));
});

it('still counts correctly for a quota stored above that ceiling', function () {
    $quota = new Quota(4_294_967_295, 0, 0, null);
    $current = new ResourceAmounts(3_000_000_000, 1, 1);
    $usage = UsageFactory::fromAggregate(['cpu' => '3000000000', 'memory' => '1', 'disk' => '1', 'servers' => '1', 'unlimited_cpu' => '0', 'unlimited_memory' => '0', 'unlimited_disk' => '0']);

    expect($usage)->toEqual(Usage::fromServers([$current]))
        ->and(quotaPolicy()->maximum($quota->cpu, $usage->cpu, 0))->toBe(1_294_967_295)
        ->and(fn () => quotaPolicy()->assertCanCreate($quota, $usage, new ResourceAmounts(1_294_967_296, 1, 1)))->toThrow(QuotaViolationException::class);

    quotaPolicy()->assertCanUpdate($quota, $usage, $current, new ResourceAmounts(3_000_000_000, 2, 2));
});

it('counts the servers that are left', function () {
    $server = new ResourceAmounts(10, 64, 64);
    $left = fn (?int $limit, int $used): ?int => quotaPolicy()->remainingServers(new Quota(0, 0, 0, $limit), Usage::fromServers(array_fill(0, $used, $server)));

    expect($left(3, 1))->toBe(2)
        ->and($left(3, 4))->toBe(0)
        ->and($left(null, 1))->toBeNull()
        ->and($left(0, 1))->toBeNull();
});
