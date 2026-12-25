<?php

declare(strict_types=1);

use CrazyGoat\Elephpant3d\Cli;

// The program has no dependencies, so it does not need the Composer autoloader.
spl_autoload_register(static function (string $class): void {
    $prefix = 'CrazyGoat\\Elephpant3d\\';
    if (str_starts_with($class, $prefix)) {
        require __DIR__ . '/src/' . substr($class, strlen($prefix)) . '.php';
    }
});

exit(Cli::run($_SERVER['argv'], Phar::running(false) ?: __FILE__));
