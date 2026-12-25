<?php

declare(strict_types=1);

/**
 * Pest's arch() skips classes it cannot load, and the panel and Filament are not installed here. So these tests read the code itself.
 *
 * @return array<string, string> The path and the code of every file in $directory, without comments.
 */
function sources(string $directory): array
{
    $root = dirname(__DIR__, 2).'/src/'.$directory;
    $sources = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $sources[substr($file->getPathname(), strlen($root) + 1)] = php_strip_whitespace($file->getPathname());
    }

    expect($sources)->not->toBe([]);

    return $sources;
}

/** @return list<string> Every use of one of $namespaces, also inside a string. */
function foreignNames(string $directory, array $namespaces): array
{
    $found = [];

    foreach (sources($directory) as $file => $code) {
        preg_match_all('/\b(?:'.implode('|', $namespaces).')\\\\[\w\\\\]+/', $code, $matches);

        foreach ($matches[0] as $name) {
            $found[] = $file.': '.$name;
        }
    }

    return $found;
}

/** @return list<string> Every function call, import, and name with a namespace that is neither part of PHP nor of $directory. */
function namesOutsidePhp(string $directory): array
{
    $found = [];

    foreach (sources($directory) as $file => $code) {
        $tokens = array_values(array_filter(PhpToken::tokenize($code), fn (PhpToken $token): bool => !$token->isIgnorable()));

        foreach ($tokens as $index => $token) {
            $before = $tokens[$index - 1] ?? null;
            $name = ltrim($token->text, '\\');
            $qualified = $token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]);

            if (!$qualified && !$token->is(T_STRING)) {
                continue;
            }

            if (($tokens[$index + 1] ?? null)?->text === '(' && !$before?->is([T_FUNCTION, T_NEW, T_ATTRIBUTE, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])) {
                $allowed = function_exists($name) && (new ReflectionFunction($name))->isInternal();
            } elseif ($qualified || $before?->is(T_USE)) {
                // Classes of PHP are always loaded, so nothing else has to be.
                $allowed = str_starts_with($name.'\\', 'PelicanProvisioner\\'.$directory.'\\')
                    || defined($name)
                    || ((class_exists($name, false) || interface_exists($name, false)) && (new ReflectionClass($name))->isInternal());
            } else {
                continue;
            }

            if (!$allowed) {
                $found[] = $file.': '.$token->text;
            }
        }
    }

    return $found;
}

it('keeps the rules in Domain free of the panel, Laravel, and Filament', function () {
    expect(namesOutsidePhp('Domain'))->toBe([])
        ->and(foreignNames('Domain', ['App', 'Illuminate', 'Filament']))->toBe([]);
});

it('keeps the services free of Filament', function () {
    expect(foreignNames('Services', ['Filament']))->toBe([])
        ->and(foreignNames('Services', ['App']))->not->toBe([]);
});
