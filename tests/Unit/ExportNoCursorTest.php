<?php

it('never uses cursor() in export code', function () {
    $directories = ['Jobs', 'Services', 'Exports'];

    foreach ($directories as $directory) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src/' . $directory)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                expect(str_contains(file_get_contents($file->getPathname()), '->cursor('))
                    ->toBeFalse("cursor() found in {$file->getPathname()}: use lazyById()");
            }
        }
    }
});
