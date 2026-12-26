<?php

declare(strict_types=1);

it('keeps validation rules and editability out of browser state', function () {
    $directory = dirname(__DIR__, 2).'/src/Filament/App';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    $sources = '';

    foreach ($files as $file) {
        $sources .= file_get_contents($file->getPathname());
    }

    expect($sources)->toContain('class CreateServerPage')
        ->and($sources)->not->toContain('fromForm(')
        ->and($sources)->not->toContain("Hidden::make('rules')")
        ->and($sources)->not->toContain("Hidden::make('user_editable')")
        ->and($sources)->not->toContain("Hidden::make('default_value')");
});
