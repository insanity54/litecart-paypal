<?php

declare(strict_types=1);

/**
 * LiteCart does not load Composer's autoloader for add-ons that are copied
 * into a store, so the add-on registers its own PSR-4 loader.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'LiteCartPayPal\\';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';

    if (is_file($file)) {
        require $file;
    }
});
