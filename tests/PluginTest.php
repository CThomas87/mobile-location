<?php

use Nativephp\MobileLocation\Location;
use Nativephp\MobileLocation\LocationManager;

function plugin_path(string $path = ''): string
{
    $base = dirname(__DIR__);

    return $path === '' ? $base : $base.'/'.$path;
}

describe('LocationManager normalization', function () {
    it('normalizes successful bridge response', function () {
        $manager = new LocationManager;

        $result = $manager->normalizeBridgeResult(json_encode([
            'status' => 'success',
            'data' => ['state' => 'active'],
        ]));

        expect($result['ok'])->toBeTrue()
            ->and($result['data'])->toBe(['state' => 'active'])
            ->and($result['error'])->toBeNull();
    });

    it('normalizes error bridge response', function () {
        $manager = new LocationManager;

        $result = $manager->normalizeBridgeResult(json_encode([
            'status' => 'error',
            'code' => 'NO_ACTIVE_SESSION',
            'message' => 'No active session',
        ]));

        expect($result['ok'])->toBeFalse()
            ->and($result['data'])->toBeNull()
            ->and($result['error']['code'])->toBe('NO_ACTIVE_SESSION');
    });

    it('normalizes empty response as error', function () {
        $manager = new LocationManager;

        $result = $manager->normalizeBridgeResult(null);

        expect($result['ok'])->toBeFalse()
            ->and($result['error']['code'])->toBe('EXECUTION_FAILED');
    });
});

describe('LocationManager env configuration', function () {
    it('loads defaults from environment safely', function () {
        putenv('MOBILE_LOCATION_ENABLE_BACKGROUND_WORKERS=');
        putenv('MOBILE_LOCATION_ENABLE_SCHEDULED_TASKS=');
        putenv('MOBILE_LOCATION_REFRESH_INTERVAL_MINUTES=');

        $manager = new LocationManager;
        $config = $manager->envConfiguration();

        expect($config)->toHaveKeys([
            'background_workers_enabled',
            'scheduled_tasks_enabled',
            'refresh_interval_minutes',
            'default_profile',
            'active_os_geofence_window_size',
        ]);
    });

    it('enforces minimum refresh interval and max window cap', function () {
        putenv('MOBILE_LOCATION_REFRESH_INTERVAL_MINUTES=5');
        putenv('MOBILE_LOCATION_ACTIVE_OS_GEOFENCE_WINDOW_SIZE=80');

        $manager = new LocationManager;
        $config = $manager->envConfiguration();

        expect($config['refresh_interval_minutes'])->toBe(15)
            ->and($config['active_os_geofence_window_size'])->toBe(20);
    });

    it('parses boolean env values safely', function () {
        putenv('MOBILE_LOCATION_ENABLE_BACKGROUND_WORKERS=true');
        putenv('MOBILE_LOCATION_ENABLE_SCHEDULED_TASKS=false');

        $manager = new LocationManager;
        $config = $manager->envConfiguration();

        expect($config['background_workers_enabled'])->toBeTrue()
            ->and($config['scheduled_tasks_enabled'])->toBeFalse();
    });
});

describe('LocationManager dispatch', function () {
    it('startSession merges defaults with explicit options', function () {
        $manager = new class extends LocationManager
        {
            public string $method = '';

            public array $params = [];

            protected function call(string $method, array $params): array
            {
                $this->method = $method;
                $this->params = $params;

                return ['ok' => true, 'data' => ['method' => $method], 'error' => null];
            }
        };

        $result = $manager->startSession([
            'profile' => 'navigation',
            'active_os_geofence_window_size' => 100,
        ]);

        expect($result['ok'])->toBeTrue()
            ->and($manager->method)->toBe('Navigation.StartSession')
            ->and($manager->params['profile'])->toBe('navigation')
            ->and($manager->params['active_os_geofence_window_size'])->toBe(20);
    });

    it('upsertGeofences normalizes geofence payload', function () {
        $manager = new class extends LocationManager
        {
            public string $method = '';

            public array $params = [];

            protected function call(string $method, array $params): array
            {
                $this->method = $method;
                $this->params = $params;

                return ['ok' => true, 'data' => [], 'error' => null];
            }
        };

        $manager->upsertGeofences([
            [
                'id' => 'zone-1',
                'name' => 'Downtown',
                'lat' => '37.7749',
                'lon' => '-122.4194',
                'radius' => 804.67,
            ],
            [
                'name' => 'invalid-zone',
            ],
        ], [
            'datasetVersion' => 'fleet-v1',
            'revision' => 2,
        ]);

        expect($manager->method)->toBe('Navigation.UpsertGeofences')
            ->and(count($manager->params['geofences']))->toBe(1)
            ->and($manager->params['datasetVersion'])->toBe('fleet-v1')
            ->and($manager->params['revision'])->toBe(2);
    });
});

describe('Location wrapper', function () {
    it('proxies methods to manager', function () {
        $manager = new class extends LocationManager
        {
            protected function call(string $method, array $params): array
            {
                return ['ok' => true, 'data' => ['method' => $method], 'error' => null];
            }
        };

        $location = new Location($manager);

        expect($location->startSession()['ok'])->toBeTrue()
            ->and($location->stopSession()['ok'])->toBeTrue()
            ->and($location->getStatus()['ok'])->toBeTrue()
            ->and($location->upsertGeofences([])['ok'])->toBeTrue()
            ->and($location->clearGeofences()['ok'])->toBeTrue()
            ->and($location->setTrackingProfile('eco')['ok'])->toBeTrue()
            ->and($location->calculateRoute(['lat' => 37.77, 'lon' => -122.41], ['lat' => 37.78, 'lon' => -122.42], [], ['mode' => 'offline'])['ok'])->toBeTrue()
            ->and($location->snapToRoad([
                ['lat' => 37.77, 'lon' => -122.41],
                ['lat' => 37.78, 'lon' => -122.42],
            ], ['mode' => 'offline'])['ok'])->toBeTrue()
            ->and($location->getSpeedLimit([
                ['lat' => 37.77, 'lon' => -122.41],
            ], ['mode' => 'offline', 'fallback_speed_limit' => 50])['ok'])->toBeTrue()
            ->and($location->processPosition([
                'lat' => 37.77,
                'lon' => -122.41,
                'speed' => 20,
            ], ['mode' => 'offline', 'fallback_speed_limit' => 60])['ok'])->toBeTrue();
    });
});

describe('Manifest and files', function () {
    it('has valid nativephp.json', function () {
        $manifestPath = plugin_path('nativephp.json');

        expect(file_exists($manifestPath))->toBeTrue();

        $manifest = json_decode(file_get_contents($manifestPath), true);

        expect(json_last_error())->toBe(JSON_ERROR_NONE)
            ->and($manifest['name'])->toBe('nativephp/mobile-location')
            ->and($manifest['namespace'])->toBe('Navigation');
    });

    it('pins plugin release version to 1.0.0', function () {
        $manifest = json_decode(file_get_contents(plugin_path('nativephp.json')), true);
        $composer = json_decode(file_get_contents(plugin_path('composer.json')), true);

        expect($manifest['version'] ?? null)->toBe('1.0.0')
            ->and($composer['version'] ?? null)->toBe('1.0.0');
    });

    it('declares required bridge functions', function () {
        $manifest = json_decode(file_get_contents(plugin_path('nativephp.json')), true);
        $bridgeNames = array_column($manifest['bridge_functions'], 'name');

        expect($bridgeNames)->toContain('Navigation.StartSession')
            ->toContain('Navigation.StopSession')
            ->toContain('Navigation.GetStatus')
            ->toContain('Navigation.UpsertGeofences')
            ->toContain('Navigation.ClearGeofences')
            ->toContain('Navigation.SetTrackingProfile');
    });

    it('declares required env secrets for scheduling support', function () {
        $manifest = json_decode(file_get_contents(plugin_path('nativephp.json')), true);

        expect($manifest['secrets'])->toHaveKeys([
            'MOBILE_LOCATION_ENABLE_BACKGROUND_WORKERS',
            'MOBILE_LOCATION_ENABLE_SCHEDULED_TASKS',
            'MOBILE_LOCATION_REFRESH_INTERVAL_MINUTES',
            'MOBILE_LOCATION_DEFAULT_PROFILE',
            'MOBILE_LOCATION_ACTIVE_OS_GEOFENCE_WINDOW_SIZE',
            'MOBILE_LOCATION_DEFAULT_PROVIDER',
            'MOBILE_LOCATION_SPEED_LIMIT_UNIT',
            'MOBILE_LOCATION_GOOGLE_API_KEY',
            'MOBILE_LOCATION_MAPBOX_ACCESS_TOKEN',
            'MOBILE_LOCATION_HERE_API_KEY',
            'MOBILE_LOCATION_TOMTOM_API_KEY',
            'MOBILE_LOCATION_MAPBOX_PROFILE',
            'MOBILE_LOCATION_HERE_TRANSPORT_MODE',
            'MOBILE_LOCATION_TOMTOM_TRAVEL_MODE',
        ]);
    });

    it('declares route and speed events', function () {
        $manifest = json_decode(file_get_contents(plugin_path('nativephp.json')), true);

        expect($manifest['events'])->toContain(
            'Native\\Mobile\\Events\\Location\\RouteUpdated',
            'Native\\Mobile\\Events\\Location\\RoadSnapped',
            'Native\\Mobile\\Events\\Location\\SpeedLimitObserved',
            'Native\\Mobile\\Events\\Location\\SpeedLimitExceeded',
        );
    });

    it('includes native source files', function () {
        expect(file_exists(plugin_path('resources/android/src/LocationFunctions.kt')))->toBeTrue()
            ->and(file_exists(plugin_path('resources/ios/Sources/LocationFunctions.swift')))->toBeTrue();
    });

    it('includes mit license', function () {
        $licensePath = plugin_path('LICENSE');

        expect(file_exists($licensePath))->toBeTrue()
            ->and(file_get_contents($licensePath))->toContain('MIT License');
    });
});
