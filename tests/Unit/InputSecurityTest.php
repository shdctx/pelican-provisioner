<?php

declare(strict_types=1);

use PelicanProvisioner\Domain\EggChoice;
use PelicanProvisioner\Domain\EggVariableDefinition;
use PelicanProvisioner\Domain\EnvironmentBuilder;
use PelicanProvisioner\Domain\InvalidEnvironmentException;
use PelicanProvisioner\Domain\InvalidResourceAmountException;
use PelicanProvisioner\Domain\InvalidServerNameException;
use PelicanProvisioner\Domain\Quota;
use PelicanProvisioner\Domain\QuotaPolicy;
use PelicanProvisioner\Domain\QuotaViolationException;
use PelicanProvisioner\Domain\ResourceAmountParser;
use PelicanProvisioner\Domain\ResourceAmounts;
use PelicanProvisioner\Domain\ServerName;
use PelicanProvisioner\Domain\SubmittedVariables;
use PelicanProvisioner\Domain\UsageFactory;

it('parses aggregate decimals and fails closed on garbage', function () {
    $usage = UsageFactory::fromAggregate([
        'cpu' => '150.0',
        'memory' => 2048,
        'disk' => '0',
        'servers' => '2',
        'unlimited_cpu' => '0',
        'unlimited_memory' => '1',
        'unlimited_disk' => '0',
    ]);

    expect($usage->cpu)->toBe(150)
        ->and($usage->unlimitedMemoryServers)->toBe(1)
        ->and(UsageFactory::fromAggregate(['cpu' => 'nope'])->cpu)->toBe(ResourceAmounts::STORED_MAX + 1);
});

it('counts a missing aggregate column as used up, not as unused', function () {
    $row = ['cpu' => 1, 'memory' => 1, 'disk' => 1, 'servers' => 1, 'unlimited_cpu' => 0, 'unlimited_memory' => 0, 'unlimited_disk' => 0];
    $quota = new Quota(100, 100, 100, 5);

    (new QuotaPolicy())->assertCanCreate($quota, UsageFactory::fromAggregate($row), new ResourceAmounts(1, 1, 1));

    foreach (array_keys($row) as $column) {
        expect(fn () => (new QuotaPolicy())->assertCanCreate($quota, UsageFactory::fromAggregate(array_diff_key($row, [$column => true])), new ResourceAmounts(1, 1, 1)))->toThrow(QuotaViolationException::class);
    }
});

it('parses only canonical resource integers', function () {
    expect(ResourceAmountParser::parse('0'))->toBe(0)
        ->and(ResourceAmountParser::parse(12))->toBe(12);

    expect(fn () => ResourceAmountParser::parse('1.5'))->toThrow(InvalidResourceAmountException::class)
        ->and(fn () => ResourceAmountParser::parse('01'))->toThrow(InvalidResourceAmountException::class)
        ->and(fn () => ResourceAmountParser::parse(-1))->toThrow(InvalidResourceAmountException::class)
        ->and(fn () => ResourceAmountParser::parse('1e2'))->toThrow(InvalidResourceAmountException::class);
});

it('rejects unsafe server names', function () {
    expect(ServerName::parse('  Skyblock  '))->toBe('Skyblock')
        ->and(fn () => ServerName::parse("bad\nname"))->toThrow(InvalidServerNameException::class)
        ->and(fn () => ServerName::parse(str_repeat('a', 256)))->toThrow(InvalidServerNameException::class);
});

it('rejects names that hide or reorder what they appear to say', function () {
    expect(ServerName::parse("Family \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467} server"))->toContain('Family')
        ->and(fn () => ServerName::parse("bad\xFFname"))->toThrow(InvalidServerNameException::class)
        ->and(fn () => ServerName::parse("safe\u{202E}gnp.exe"))->toThrow(InvalidServerNameException::class)
        ->and(fn () => ServerName::parse("line\u{2028}break"))->toThrow(InvalidServerNameException::class)
        ->and(fn () => ServerName::parse("\u{200B}\u{200B}"))->toThrow(InvalidServerNameException::class)
        ->and(fn () => ServerName::parse('   '))->toThrow(InvalidServerNameException::class);
});

it('allows no egg unless it is listed or every egg is explicitly allowed', function () {
    expect((new EggChoice(false, []))->permits(4))->toBeFalse()
        ->and((new EggChoice(false, [4, 8]))->permits(4))->toBeTrue()
        ->and((new EggChoice(false, [4, 8]))->permits(5))->toBeFalse()
        ->and((new EggChoice(true, []))->permits(4))->toBeTrue()
        ->and((new EggChoice(true, []))->permits(0))->toBeFalse();
});

it('keeps hidden and locked egg variables on their defaults', function () {
    $builder = new EnvironmentBuilder();
    $definitions = [
        new EggVariableDefinition('SERVER_JAR', 'server.jar', true, true),
        new EggVariableDefinition('ADMIN_TOKEN', 'secret', false, false),
        new EggVariableDefinition('BUILD_PATH', '/defaults', true, false),
    ];

    $environment = $builder->build($definitions, [
        'SERVER_JAR' => 'paper.jar',
        'ADMIN_TOKEN' => 'pwned',
        'BUILD_PATH' => '/tmp/evil',
        'LD_PRELOAD' => '/tmp/lib.so',
    ]);

    expect($environment)->toBe([
        'SERVER_JAR' => 'paper.jar',
        'ADMIN_TOKEN' => 'secret',
        'BUILD_PATH' => '/defaults',
    ]);
});

it('keeps a hidden variable on its default even if the egg marks it editable', function () {
    expect((new EnvironmentBuilder())->build([new EggVariableDefinition('ADMIN_TOKEN', 'secret', false, true)], ['ADMIN_TOKEN' => 'pwned']))->toBe(['ADMIN_TOKEN' => 'secret']);
});

it('rejects variable values that are too long or hold a null byte', function () {
    $build = fn (string $value): Closure => fn () => (new EnvironmentBuilder())->build([new EggVariableDefinition('FLAG', '0', true, true)], ['FLAG' => $value]);

    expect($build(str_repeat('a', EnvironmentBuilder::MAX_VALUE_LENGTH)))->not->toThrow(InvalidEnvironmentException::class)
        ->and($build(str_repeat('a', EnvironmentBuilder::MAX_VALUE_LENGTH + 1)))->toThrow(InvalidEnvironmentException::class)
        ->and($build("a\0b"))->toThrow(InvalidEnvironmentException::class);
});

it('rejects variable values that are not scalars', function () {
    $builder = new EnvironmentBuilder();

    expect(fn () => $builder->build(
        [new EggVariableDefinition('FLAG', '0', true, true)],
        ['FLAG' => ['nested' => true]],
    ))->toThrow(InvalidEnvironmentException::class);

    expect($builder->build(
        [new EggVariableDefinition('FLAG', '0', true, true)],
        ['FLAG' => true],
    )['FLAG'])->toBe('1');
});

it('stores the numbers and blanks the create form submits', function () {
    $builder = new EnvironmentBuilder();
    $definitions = [new EggVariableDefinition('FLAG', 'default', true, true)];

    expect($builder->build($definitions, ['FLAG' => 1.0])['FLAG'])->toBe('1')
        ->and($builder->build($definitions, ['FLAG' => 1.5])['FLAG'])->toBe('1.5')
        ->and($builder->build($definitions, ['FLAG' => 76561198000.0])['FLAG'])->toBe('76561198000')
        ->and($builder->build($definitions, ['FLAG' => null])['FLAG'])->toBe('')
        ->and($builder->build($definitions, [])['FLAG'])->toBe('default');
});

it('rejects numbers that can no longer be stored exactly', function () {
    $builder = new EnvironmentBuilder();
    $definitions = [new EggVariableDefinition('FLAG', '0', true, true)];

    expect(fn () => $builder->build($definitions, ['FLAG' => 9_007_199_254_740_992.0]))->toThrow(InvalidEnvironmentException::class)
        ->and(fn () => $builder->build($definitions, ['FLAG' => INF]))->toThrow(InvalidEnvironmentException::class)
        ->and(fn () => $builder->build($definitions, ['FLAG' => NAN]))->toThrow(InvalidEnvironmentException::class);
});

it('treats a row without a value as a locked field the form did not submit', function () {
    expect(SubmittedVariables::fromRepeater([
        ['env_variable' => 'LOCKED_PATH'],
        ['env_variable' => 'OPTIONAL_FLAG', 'variable_value' => null],
    ]))->toBe(['OPTIONAL_FLAG' => null]);
});

it('keeps every variable name the panel accepts', function (string $name) {
    $submitted = SubmittedVariables::fromRepeater([['env_variable' => $name, 'variable_value' => 'typed']]);

    expect((new EnvironmentBuilder())->build([new EggVariableDefinition($name, 'default', true, true)], $submitted))->toBe([$name => 'typed']);
})->with(['SERVER_JAR', 'MOD-ID', '2FA_CODE', '-', '123', 'CAFÉ', str_repeat('ä', 255)]);

it('ignores variable names the panel would refuse', function (string $name) {
    expect(SubmittedVariables::fromRepeater([['env_variable' => $name, 'variable_value' => 'typed']]))->toBe([]);
})->with(['', 'WITH SPACE', 'A.B', 'A=B', "A\n", "A\0", "A\xFF", str_repeat('ä', 256)]);

it('accepts an egg with more than 100 variables', function () {
    $rows = array_map(fn (int $number): array => ['env_variable' => 'VAR_'.$number, 'variable_value' => 'x'], range(1, 1000));

    expect(SubmittedVariables::fromRepeater($rows))->toHaveCount(1000);
});

it('ignores forged repeater rows and rejects huge payloads', function () {
    expect(SubmittedVariables::fromRepeater([
        ['env_variable' => 'SERVER_JAR', 'variable_value' => 'paper.jar'],
        ['env_variable' => 'not valid', 'variable_value' => 'x'],
    ]))->toBe(['SERVER_JAR' => 'paper.jar']);

    expect(fn () => SubmittedVariables::fromRepeater(['nope']))->toThrow(InvalidEnvironmentException::class);

    expect(fn () => SubmittedVariables::fromRepeater(array_fill(0, 1001, [
        'env_variable' => 'SERVER_JAR',
        'variable_value' => 'x',
    ])))->toThrow(InvalidEnvironmentException::class);
});
