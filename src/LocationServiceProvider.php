<?php

namespace Nativephp\MobileLocation;

use Illuminate\Support\ServiceProvider;

class LocationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(LocationManager::class, function () {
            return new LocationManager();
        });

        $this->app->singleton(Location::class, function ($app) {
            return new Location($app->make(LocationManager::class));
        });
    }
}
