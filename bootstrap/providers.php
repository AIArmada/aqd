<?php

declare(strict_types=1);

use App\Features\PromiseTracker\FeatureServiceProvider;
use App\Platform\PlatformServiceProvider;
use App\Providers\AppServiceProvider;
use Spatie\MediaLibrary\MediaLibraryServiceProvider;

return [
    PlatformServiceProvider::class,
    FeatureServiceProvider::class,
    AppServiceProvider::class,
    MediaLibraryServiceProvider::class,
];
