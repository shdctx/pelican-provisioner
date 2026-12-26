<?php

declare(strict_types=1);

it('has a text for every key that the code names', function () {
    $root = dirname(__DIR__, 2);
    $texts = require $root.'/lang/en/strings.php';
    $missing = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/src', FilesystemIterator::SKIP_DOTS)) as $file) {
        preg_match_all("/'pelican-provisioner::strings\\.([a-z_.]*[a-z])'/", (string) file_get_contents($file->getPathname()), $keys);

        foreach ($keys[1] as $key) {
            $text = array_reduce(explode('.', $key), fn (mixed $level, string $part): mixed => is_array($level) ? $level[$part] ?? null : null, $texts);

            if (!is_string($text)) {
                $missing[] = $file->getFilename().': '.$key;
            }
        }
    }

    expect($missing)->toBe([]);
});

it('is in English only', function () {
    expect(array_map(basename(...), glob(dirname(__DIR__, 2).'/lang/*') ?: []))->toBe(['en']);
});
