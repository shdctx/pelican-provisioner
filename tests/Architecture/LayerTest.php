<?php

declare(strict_types=1);

/**
 * Pest's arch() skips classes it cannot load, and the panel and Filament are not installed here. So this reads the names in the code.
 *
 * @return list<string> Every use of one of $namespaces, or of one of Laravel's helpers when $helpers is set.
 */
function foreignNames(string $directory, array $namespaces, bool $helpers = false): array
{
    $found = [];

    foreach (glob(dirname(__DIR__, 2).'/src/'.$directory.'/*.php') as $file) {
        $code = php_strip_whitespace($file);
        preg_match_all('/\b(?:'.implode('|', $namespaces).')\\\\[\w\\\\]+/', $code, $matches);
        $names = $matches[0];

        if ($helpers) {
            preg_match_all('/(?<![\w>:$\\\\]|function )(?:app|config|trans|__|user|request|resolve|report|abort|cache|collect|now|auth)\(/', $code, $matches);
            $names = [...$names, ...$matches[0]];
        }

        foreach ($names as $name) {
            $found[] = basename($file).': '.$name;
        }
    }

    return $found;
}

it('keeps the rules in Domain free of the panel, Laravel, and Filament', function () {
    expect(foreignNames('Domain', ['App', 'Illuminate', 'Filament', 'PelicanProvisioner\\\\(?!Domain\b)\w+'], true))->toBe([]);
});

it('keeps the services free of Filament', function () {
    expect(foreignNames('Services', ['Filament']))->toBe([])
        ->and(foreignNames('Services', ['App']))->not->toBe([]);
});
