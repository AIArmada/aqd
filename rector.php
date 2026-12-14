<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__.'/app',
        __DIR__.'/config',
        __DIR__.'/database',
        __DIR__.'/bootstrap',
        __DIR__.'/tests',
    ])
    ->withSkip([__DIR__.'/bootstrap/cache/*'])
    ->withCache(cacheDirectory: __DIR__.'/.dune/cache/rector')
    ->withPhpSets();
