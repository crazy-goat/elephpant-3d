<?php

// Builds elephpant.phar: php -d phar.readonly=0 build.php
declare(strict_types=1);

if (ini_get('phar.readonly')) {
    fwrite(STDERR, "Run: php -d phar.readonly=0 build.php\n");
    exit(1);
}
chdir(__DIR__);
$target = __DIR__ . '/elephpant.phar';
if (file_exists($target)) {
    unlink($target);
}
$phar = new Phar($target, 0, 'elephpant.phar');
$phar->startBuffering();
foreach (['start.php', ...glob('src/*.php'), ...glob('assets/*')] as $file) {
    $phar->addFile(__DIR__ . "/$file", $file);
}
$phar->setStub(<<<'STUB'
    #!/usr/bin/env php
    <?php
    if (PHP_VERSION_ID < 80200) {
        fwrite(STDERR, "elephpant.phar needs PHP 8.2 or newer.\n");
        exit(1);
    }
    Phar::mapPhar('elephpant.phar');
    require 'phar://elephpant.phar/start.php';
    __HALT_COMPILER();
    STUB);
$phar->stopBuffering();
chmod($target, 0755);
printf("%s: %.0f kB\n", $target, filesize($target) / 1000);
