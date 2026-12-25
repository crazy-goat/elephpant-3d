<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\Set\ValueObject\SetList;

// Only sets that do not rewrite arithmetic: a different order of operations changes the last digits of the mesh.
return RectorConfig::configure()
    ->withPaths([__DIR__ . '/src', __DIR__ . '/tests', __DIR__ . '/build.php', __DIR__ . '/start.php'])
    ->withPhpSets(php82: true)
    ->withSets([SetList::DEAD_CODE, SetList::TYPE_DECLARATION]);
