<?php

declare(strict_types=1);

// Loads the library (composer) and the bench's own classes (namespace Bench\ in bench/src), without
// touching composer.json: the bench adds no dependency and no autoload entry.
require_once __DIR__ . '/../vendor/autoload.php';

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Bench\\')) {
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, 6)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
