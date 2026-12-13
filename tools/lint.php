<?php

declare(strict_types=1);

$roots = [
    dirname(__DIR__) . '/public_html',
    dirname(__DIR__) . '/tests',
    dirname(__DIR__) . '/tools',
];

$files = [];
foreach ($roots as $root) {
    if (!is_dir($root)) {
        continue;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo) {
            continue;
        }

        $path = $file->getPathname();
        if (!str_ends_with($path, '.php')) {
            continue;
        }

        if (str_contains($path, '/vendor/') || str_contains($path, '/.cache/')) {
            continue;
        }

        $files[] = $path;
    }
}

sort($files);

$failures = 0;
foreach ($files as $file) {
    $output = [];
    $exitCode = 0;
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file), $output, $exitCode);

    if ($exitCode !== 0) {
        $failures++;
        fwrite(STDERR, implode(PHP_EOL, $output) . PHP_EOL);
    }
}

if ($failures > 0) {
    fwrite(STDERR, $failures . ' PHP file(s) failed syntax validation.' . PHP_EOL);
    exit(1);
}

echo 'Linted ' . count($files) . ' PHP files.' . PHP_EOL;
