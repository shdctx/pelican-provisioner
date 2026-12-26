<?php

declare(strict_types=1);

// A panel that already ran a migration never runs it again, so an edit would only reach new installs. Put the change in a new file, and add that file here once it is released.
it('leaves the released migrations as they are', function (string $file, string $hash) {
    expect(hash_file('sha256', dirname(__DIR__, 2).'/database/migrations/'.$file))->toBe($hash);
})->with([
    ['2026_11_08_000000_create_provisioner_tables.php', 'a07f1fca43767a78c8193777408c7ef8c54a4184bb6b965d180684fbf4f15ecd'],
]);
