<?php

namespace Nativephp\MobileLocation;

use Illuminate\Support\Facades\Http;

class LocationManager
{
    /**
     * @var array<string>
     */
    protected array $providers = ['google', 'mapbox', 'here', 'tomtom'];

    public function startSession(array $options = []): array
    {
        $defaults = $this->envConfiguration();

        $payload = array_merge($defaults, $options);
        $payload['profile'] = $this->normalizeProfile((string) ($payload['profile'] ?? $defaults['default_profile']));
        $payload['active_os_geofence_window_size'] = min(20, max(1, (int) ($payload['active_os_geofence_window_size'] ?? 20)));
        $payload['datasetVersion'] = (string) ($payload['datasetVersion'] ?? 'v1');
        $payload['emit_inside_heartbeat'] = (bool) ($payload['emit_inside_heartbeat'] ?? false);

        return $this->call('Navigation.StartSession', $payload);
    }

    public function stopSession(?string $id = null): array
    {
        $payload = $id ? ['id' => $id] : [];

        return $this->call('Navigation.StopSession', $payload);
    }

    public function getStatus(): array
    {
        return $this->call('Navigation.GetStatus', $this->envConfiguration());
    }

    public function upsertGeofences(array $geofences, array $options = []): array
    {
        $payload = array_merge([
            'geofences' => $this->normalizeGeofences($geofences),
            'datasetVersion' => (string) ($options['datasetVersion'] ?? 'v1'),
            'revision' => isset($options['revision']) ? (int) $options['revision'] : null,
            'replace' => (bool) ($options['replace'] ?? false),
            'chunkIndex' => isset($options['chunkIndex']) ? (int) $options['chunkIndex'] : null,
            'chunkCount' => isset($options['chunkCount']) ? (int) $options['chunkCount'] : null,
        ], $options);

        $payload['active_os_geofence_window_size'] = min(20, max(1, (int) ($payload['active_os_geofence_window_size'] ?? $this->envConfiguration()['active_os_geofence_window_size'])));

        return $this->call('Navigation.UpsertGeofences', $payload);
    }

    public function clearGeofences(?array $ids = null, ?string $group = null): array
    {
        $payload = [];

        if ($ids !== null) {
            $payload['ids'] = array_values(array_filter(array_map(fn ($id) => is_scalar($id) ? (string) $id : '', $ids)));
        }

        if ($group !== null && trim($group) !== '') {
            $payload['group'] = trim($group);
        }

        return $this->call('Navigation.ClearGeofences', $payload);
    }

    public function setTrackingProfile(string $profile): array
    {
        return $this->call('Navigation.SetTrackingProfile', [
            'profile' => $this->normalizeProfile($profile),
        ]);
    }

    public function envConfiguration(): array
    {
        return [
            'background_workers_enabled' => $this->envBool('MOBILE_LOCATION_ENABLE_BACKGROUND_WORKERS', false),
            'scheduled_tasks_enabled' => $this->envBool('MOBILE_LOCATION_ENABLE_SCHEDULED_TASKS', false),
            'refresh_interval_minutes' => max(15, (int) env('MOBILE_LOCATION_REFRESH_INTERVAL_MINUTES', 30)),
            'default_profile' => $this->normalizeProfile((string) env('MOBILE_LOCATION_DEFAULT_PROFILE', 'balanced')),
            'active_os_geofence_window_size' => min(20, max(1, (int) env('MOBILE_LOCATION_ACTIVE_OS_GEOFENCE_WINDOW_SIZE', 20))),
            'default_provider' => $this->normalizeProvider((string) env('MOBILE_LOCATION_DEFAULT_PROVIDER', 'google')),
            'speed_limit_unit' => strtoupper((string) env('MOBILE_LOCATION_SPEED_LIMIT_UNIT', 'KPH')) === 'MPH' ? 'MPH' : 'KPH',
        ];
    }

    public function providerConfiguration(): array
    {
        return [
            'default_provider' => $this->envConfiguration()['default_provider'],
            'google' => [
                'api_key' => (string) env('MOBILE_LOCATION_GOOGLE_API_KEY', ''),
            ],
            'mapbox' => [
                'api_key' => (string) env('MOBILE_LOCATION_MAPBOX_ACCESS_TOKEN', ''),
                'profile' => (string) env('MOBILE_LOCATION_MAPBOX_PROFILE', 'mapbox/driving-traffic'),
            ],
            'here' => [
                'api_key' => (string) env('MOBILE_LOCATION_HERE_API_KEY', ''),
                'transport_mode' => (string) env('MOBILE_LOCATION_HERE_TRANSPORT_MODE', 'car'),
            ],
            'tomtom' => [
                'api_key' => (string) env('MOBILE_LOCATION_TOMTOM_API_KEY', ''),
                'travel_mode' => (string) env('MOBILE_LOCATION_TOMTOM_TRAVEL_MODE', 'car'),
            ],
        ];
    }

    public function calculateRoute(array $origin, array $destination, array $waypoints = [], array $options = []): array
    {
        $provider = $this->normalizeProvider((string) ($options['provider'] ?? $this->envConfiguration()['default_provider']));
        $mode = strtolower((string) ($options['mode'] ?? 'online'));

        if ($mode === 'offline') {
            return $this->offlineRoute($origin, $destination, $waypoints, $options);
        }

        if (! $this->hasProviderCredentials($provider, $options)) {
            return $this->providerError('PROVIDER_KEY_MISSING', 'Missing provider API key', $provider);
        }

        return match ($provider) {
            'google' => $this->googleRoute($origin, $destination, $waypoints, $options),
            'mapbox' => $this->mapboxRoute($origin, $destination, $waypoints, $options),
            'here' => $this->hereRoute($origin, $destination, $waypoints, $options),
            'tomtom' => $this->tomtomRoute($origin, $destination, $waypoints, $options),
            default => $this->providerError('UNSUPPORTED_PROVIDER', 'Unsupported provider', $provider),
        };
    }

    public function snapToRoad(array $points, array $options = []): array
    {
        $provider = $this->normalizeProvider((string) ($options['provider'] ?? $this->envConfiguration()['default_provider']));
        $mode = strtolower((string) ($options['mode'] ?? 'online'));

        if (count($points) < 2) {
            return $this->providerError('INVALID_POINTS', 'snapToRoad requires at least 2 points', $provider);
        }

        if ($mode === 'offline') {
            return $this->offlineSnap($points, $options);
        }

        if (! $this->hasProviderCredentials($provider, $options)) {
            return $this->providerError('PROVIDER_KEY_MISSING', 'Missing provider API key', $provider);
        }

        return match ($provider) {
            'google' => $this->googleSnap($points, $options),
            'mapbox' => $this->mapboxSnap($points, $options),
            'here' => $this->hereSnap($points, $options),
            'tomtom' => $this->tomtomSnap($points, $options),
            default => $this->providerError('UNSUPPORTED_PROVIDER', 'Unsupported provider', $provider),
        };
    }

    public function getSpeedLimit(array $points, array $options = []): array
    {
        $provider = $this->normalizeProvider((string) ($options['provider'] ?? $this->envConfiguration()['default_provider']));
        $mode = strtolower((string) ($options['mode'] ?? 'online'));

        if (count($points) < 1) {
            return $this->providerError('INVALID_POINTS', 'getSpeedLimit requires at least 1 point', $provider);
        }

        if ($mode === 'offline') {
            $limit = isset($options['fallback_speed_limit']) ? (float) $options['fallback_speed_limit'] : null;

            return [
                'ok' => true,
                'data' => [
                    'provider' => 'offline',
                    'speedLimit' => $limit,
                    'unit' => $this->envConfiguration()['speed_limit_unit'],
                    'source' => 'offline-fallback',
                    'raw' => null,
                ],
                'error' => null,
            ];
        }

        if (! $this->hasProviderCredentials($provider, $options)) {
            return $this->providerError('PROVIDER_KEY_MISSING', 'Missing provider API key', $provider);
        }

        return match ($provider) {
            'google' => $this->googleSpeedLimit($points, $options),
            'mapbox' => $this->mapboxSpeedLimit($points, $options),
            'here' => $this->hereSpeedLimit($points, $options),
            'tomtom' => $this->tomtomSpeedLimit($points, $options),
            default => $this->providerError('UNSUPPORTED_PROVIDER', 'Unsupported provider', $provider),
        };
    }

    public function processPosition(array $position, array $options = []): array
    {
        $lat = isset($position['lat']) ? (float) $position['lat'] : null;
        $lon = isset($position['lon']) ? (float) $position['lon'] : null;

        if ($lat === null || $lon === null) {
            return [
                'ok' => false,
                'data' => null,
                'error' => [
                    'code' => 'INVALID_POSITION',
                    'message' => 'Position must contain lat/lon',
                    'recoverable' => true,
                ],
            ];
        }

        $speedMps = isset($position['speed']) ? max(0.0, (float) $position['speed']) : 0.0;
        $speedKph = $speedMps * 3.6;
        $mode = strtolower((string) ($options['mode'] ?? 'offline'));
        $provider = $this->normalizeProvider((string) ($options['provider'] ?? $this->envConfiguration()['default_provider']));

        $speedLimitResult = $this->getSpeedLimit([
            ['lat' => $lat, 'lon' => $lon],
        ], array_merge($options, ['mode' => $mode, 'provider' => $provider]));

        $speedLimit = null;
        $unit = $this->envConfiguration()['speed_limit_unit'];

        if ($speedLimitResult['ok']) {
            $speedLimit = isset($speedLimitResult['data']['speedLimit']) ? (float) $speedLimitResult['data']['speedLimit'] : null;
            $unit = (string) ($speedLimitResult['data']['unit'] ?? $unit);
        } elseif (isset($options['fallback_speed_limit'])) {
            $speedLimit = (float) $options['fallback_speed_limit'];
        }

        $thresholdKph = max(0.0, (float) ($options['overspeed_threshold_kph'] ?? 0.0));
        $overLimit = $speedLimit !== null && $speedKph > ($speedLimit + $thresholdKph);

        $payload = [
            'lat' => $lat,
            'lon' => $lon,
            'heading' => isset($position['heading']) ? (float) $position['heading'] : null,
            'speedKph' => $speedKph,
            'speedLimit' => $speedLimit,
            'unit' => $unit,
            'provider' => $mode === 'offline' ? 'offline' : $provider,
            'mode' => $mode,
            'overLimit' => $overLimit,
            'timestamp' => isset($position['timestamp']) ? (int) $position['timestamp'] : (int) floor(microtime(true) * 1000),
        ];

        $this->dispatchLaravelEvent('Native\\Mobile\\Events\\Location\\SpeedLimitObserved', $payload);

        if ($overLimit) {
            $this->dispatchLaravelEvent('Native\\Mobile\\Events\\Location\\SpeedLimitExceeded', $payload);
        }

        return [
            'ok' => true,
            'data' => $payload,
            'error' => null,
        ];
    }

    protected function normalizeProfile(string $profile): string
    {
        $normalized = strtolower(trim($profile));

        return in_array($normalized, ['eco', 'balanced', 'navigation'], true)
            ? $normalized
            : 'balanced';
    }

    protected function normalizeProvider(string $provider): string
    {
        $normalized = strtolower(trim($provider));

        return in_array($normalized, $this->providers, true) ? $normalized : 'google';
    }

    protected function hasProviderCredentials(string $provider, array $options): bool
    {
        return $this->providerApiKey($provider, $options) !== '';
    }

    protected function providerApiKey(string $provider, array $options): string
    {
        if (isset($options['api_key']) && is_string($options['api_key']) && trim($options['api_key']) !== '') {
            return trim($options['api_key']);
        }

        $config = $this->providerConfiguration();

        return (string) ($config[$provider]['api_key'] ?? '');
    }

    protected function coordToLatLng(array $point): ?array
    {
        if (! isset($point['lat'], $point['lon'])) {
            return null;
        }

        return [
            'lat' => (float) $point['lat'],
            'lon' => (float) $point['lon'],
        ];
    }

    protected function normalizePoints(array $points): array
    {
        $normalized = [];

        foreach ($points as $point) {
            if (! is_array($point)) {
                continue;
            }

            $candidate = $this->coordToLatLng($point);

            if ($candidate !== null) {
                $normalized[] = $candidate;
            }
        }

        return $normalized;
    }

    protected function offlineRoute(array $origin, array $destination, array $waypoints = [], array $options = []): array
    {
        $originPoint = $this->coordToLatLng($origin);
        $destinationPoint = $this->coordToLatLng($destination);

        if ($originPoint === null || $destinationPoint === null) {
            return $this->providerError('INVALID_COORDINATES', 'origin/destination must contain lat/lon', 'offline');
        }

        $geometry = [$originPoint];

        foreach ($this->normalizePoints($waypoints) as $waypoint) {
            $geometry[] = $waypoint;
        }

        $geometry[] = $destinationPoint;

        $distance = 0.0;

        for ($i = 1; $i < count($geometry); $i++) {
            $distance += $this->haversineMeters($geometry[$i - 1], $geometry[$i]);
        }

        $speedKph = max(10.0, (float) ($options['assumed_speed_kph'] ?? 45.0));
        $duration = $distance / max(1.0, ($speedKph * 1000.0 / 3600.0));

        $payload = [
            'provider' => 'offline',
            'mode' => 'offline',
            'geometry' => $geometry,
            'distanceMeters' => $distance,
            'durationSeconds' => $duration,
            'summary' => [
                'distanceMeters' => $distance,
                'durationSeconds' => $duration,
            ],
            'raw' => null,
        ];

        $this->dispatchLaravelEvent('Native\\Mobile\\Events\\Location\\RouteUpdated', $payload);

        return ['ok' => true, 'data' => $payload, 'error' => null];
    }

    protected function offlineSnap(array $points, array $options = []): array
    {
        $normalized = $this->normalizePoints($points);

        if (count($normalized) < 2) {
            return $this->providerError('INVALID_POINTS', 'snapToRoad requires at least 2 valid points', 'offline');
        }

        $payload = [
            'provider' => 'offline',
            'mode' => 'offline',
            'snappedPoints' => $normalized,
            'geometry' => $normalized,
            'raw' => null,
        ];

        $this->dispatchLaravelEvent('Native\\Mobile\\Events\\Location\\RoadSnapped', $payload);

        return ['ok' => true, 'data' => $payload, 'error' => null];
    }

    protected function googleRoute(array $origin, array $destination, array $waypoints, array $options): array
    {
        $originPoint = $this->coordToLatLng($origin);
        $destinationPoint = $this->coordToLatLng($destination);

        if ($originPoint === null || $destinationPoint === null) {
            return $this->providerError('INVALID_COORDINATES', 'origin/destination must contain lat/lon', 'google');
        }

        $apiKey = $this->providerApiKey('google', $options);
        $url = 'https://routes.googleapis.com/directions/v2:computeRoutes';
        $travelMode = strtoupper((string) ($options['travel_mode'] ?? 'DRIVE'));

        $body = [
            'origin' => ['location' => ['latLng' => ['latitude' => $originPoint['lat'], 'longitude' => $originPoint['lon']]]],
            'destination' => ['location' => ['latLng' => ['latitude' => $destinationPoint['lat'], 'longitude' => $destinationPoint['lon']]]],
            'travelMode' => $travelMode,
            'routingPreference' => (string) ($options['routing_preference'] ?? 'TRAFFIC_AWARE'),
            'computeAlternativeRoutes' => (bool) ($options['alternatives'] ?? false),
            'languageCode' => (string) ($options['language'] ?? 'en-US'),
            'units' => strtoupper((string) ($options['units'] ?? 'METRIC')),
        ];

        $normalizedWaypoints = $this->normalizePoints($waypoints);
        if ($normalizedWaypoints !== []) {
            $body['intermediates'] = array_map(fn ($point) => [
                'location' => ['latLng' => ['latitude' => $point['lat'], 'longitude' => $point['lon']]],
            ], $normalizedWaypoints);
        }

        $response = Http::timeout(20)
            ->withHeaders([
                'X-Goog-Api-Key' => $apiKey,
                'X-Goog-FieldMask' => 'routes.distanceMeters,routes.duration,routes.polyline.encodedPolyline,routes.legs',
            ])
            ->post($url, $body);

        if (! $response->successful()) {
            return $this->providerError('GOOGLE_ROUTE_FAILED', 'Google route request failed', 'google', $response->json());
        }

        $json = $response->json();
        $route = $json['routes'][0] ?? null;

        if (! is_array($route)) {
            return $this->providerError('GOOGLE_NO_ROUTE', 'Google returned no routes', 'google', $json);
        }

        $encoded = (string) ($route['polyline']['encodedPolyline'] ?? '');
        $geometry = $encoded !== '' ? $this->decodeGooglePolyline($encoded) : [];
        $duration = $this->durationSeconds((string) ($route['duration'] ?? '0s'));
        $distance = (float) ($route['distanceMeters'] ?? 0.0);

        $payload = [
            'provider' => 'google',
            'mode' => 'online',
            'distanceMeters' => $distance,
            'durationSeconds' => $duration,
            'geometry' => $geometry,
            'encodedPolyline' => $encoded,
            'raw' => $json,
        ];

        $this->dispatchLaravelEvent('Native\\Mobile\\Events\\Location\\RouteUpdated', $payload);

        return ['ok' => true, 'data' => $payload, 'error' => null];
    }

    protected function mapboxRoute(array $origin, array $destination, array $waypoints, array $options): array
    {
        $allPoints = array_merge([$origin], $waypoints, [$destination]);
        $normalized = $this->normalizePoints($allPoints);

        if (count($normalized) < 2) {
            return $this->providerError('INVALID_COORDINATES', 'At least 2 valid points required', 'mapbox');
        }

        $token = $this->providerApiKey('mapbox', $options);
        $profile = (string) ($options['profile'] ?? $this->providerConfiguration()['mapbox']['profile']);
        $coordinates = implode(';', array_map(fn ($point) => $point['lon'].','.$point['lat'], $normalized));
        $annotations = (string) ($options['annotations'] ?? 'maxspeed,duration,distance');

        $response = Http::timeout(20)->get("https://api.mapbox.com/directions/v5/{$profile}/{$coordinates}", [
            'access_token' => $token,
            'geometries' => 'geojson',
            'overview' => 'full',
            'steps' => filter_var($options['steps'] ?? false, FILTER_VALIDATE_BOOL),
            'annotations' => $annotations,
        ]);

        if (! $response->successful()) {
            return $this->providerError('MAPBOX_ROUTE_FAILED', 'Mapbox route request failed', 'mapbox', $response->json());
        }

        $json = $response->json();
        $route = $json['routes'][0] ?? null;

        if (! is_array($route)) {
            return $this->providerError('MAPBOX_NO_ROUTE', 'Mapbox returned no routes', 'mapbox', $json);
        }

        $geometryCoords = $route['geometry']['coordinates'] ?? [];
        $geometry = array_values(array_filter(array_map(function ($coord) {
            if (! is_array($coord) || count($coord) < 2) {
                return null;
            }

            return ['lat' => (float) $coord[1], 'lon' => (float) $coord[0]];
        }, $geometryCoords)));

        $payload = [
            'provider' => 'mapbox',
            'mode' => 'online',
            'distanceMeters' => (float) ($route['distance'] ?? 0.0),
            'durationSeconds' => (float) ($route['duration'] ?? 0.0),
            'geometry' => $geometry,
            'raw' => $json,
        ];

        $this->dispatchLaravelEvent('Native\\Mobile\\Events\\Location\\RouteUpdated', $payload);

        return ['ok' => true, 'data' => $payload, 'error' => null];
    }

    protected function hereRoute(array $origin, array $destination, array $waypoints, array $options): array
    {
        $originPoint = $this->coordToLatLng($origin);
        $destinationPoint = $this->coordToLatLng($destination);

        if ($originPoint === null || $destinationPoint === null) {
            return $this->providerError('INVALID_COORDINATES', 'origin/destination must contain lat/lon', 'here');
        }

        $apiKey = $this->providerApiKey('here', $options);
        $params = [
            'transportMode' => (string) ($options['transport_mode'] ?? $this->providerConfiguration()['here']['transport_mode']),
            'origin' => $originPoint['lat'].','.$originPoint['lon'],
            'destination' => $destinationPoint['lat'].','.$destinationPoint['lon'],
            'return' => (string) ($options['return'] ?? 'polyline,summary,actions,instructions'),
            'spans' => (string) ($options['spans'] ?? 'maxSpeed'),
            'apiKey' => $apiKey,
        ];

        $via = $this->normalizePoints($waypoints);
        if ($via !== []) {
            $params['via'] = array_map(fn ($point) => $point['lat'].','.$point['lon'], $via);
        }

        $response = Http::timeout(20)->get('https://router.hereapi.com/v8/routes', $params);

        if (! $response->successful()) {
            return $this->providerError('HERE_ROUTE_FAILED', 'HERE route request failed', 'here', $response->json());
        }

        $json = $response->json();
        $route = $json['routes'][0] ?? null;

        if (! is_array($route)) {
            return $this->providerError('HERE_NO_ROUTE', 'HERE returned no routes', 'here', $json);
        }

        $distance = 0.0;
        $duration = 0.0;
        $geometry = [];

        foreach (($route['sections'] ?? []) as $section) {
            $distance += (float) ($section['summary']['length'] ?? 0.0);
            $duration += (float) ($section['summary']['duration'] ?? 0.0);
        }

        $payload = [
            'provider' => 'here',
            'mode' => 'online',
            'distanceMeters' => $distance,
            'durationSeconds' => $duration,
            'geometry' => $geometry,
            'raw' => $json,
        ];

        $this->dispatchLaravelEvent('Native\\Mobile\\Events\\Location\\RouteUpdated', $payload);

        return ['ok' => true, 'data' => $payload, 'error' => null];
    }

    protected function tomtomRoute(array $origin, array $destination, array $waypoints, array $options): array
    {
        $allPoints = array_merge([$origin], $waypoints, [$destination]);
        $normalized = $this->normalizePoints($allPoints);

        if (count($normalized) < 2) {
            return $this->providerError('INVALID_COORDINATES', 'At least 2 valid points required', 'tomtom');
        }

        $apiKey = $this->providerApiKey('tomtom', $options);
        $sequence = implode(':', array_map(fn ($point) => $point['lat'].','.$point['lon'], $normalized));

        $response = Http::timeout(20)->get("https://api.tomtom.com/routing/1/calculateRoute/{$sequence}/json", [
            'key' => $apiKey,
            'traffic' => filter_var($options['traffic'] ?? true, FILTER_VALIDATE_BOOL),
            'travelMode' => (string) ($options['travel_mode'] ?? $this->providerConfiguration()['tomtom']['travel_mode']),
            'routeRepresentation' => 'polyline',
            'computeTravelTimeFor' => (string) ($options['compute_travel_time_for'] ?? 'all'),
        ]);

        if (! $response->successful()) {
            return $this->providerError('TOMTOM_ROUTE_FAILED', 'TomTom route request failed', 'tomtom', $response->json());
        }

        $json = $response->json();
        $route = $json['routes'][0] ?? null;

        if (! is_array($route)) {
            return $this->providerError('TOMTOM_NO_ROUTE', 'TomTom returned no routes', 'tomtom', $json);
        }

        $points = [];
        foreach (($route['legs'] ?? []) as $leg) {
            foreach (($leg['points'] ?? []) as $point) {
                if (isset($point['latitude'], $point['longitude'])) {
                    $points[] = ['lat' => (float) $point['latitude'], 'lon' => (float) $point['longitude']];
                }
            }
        }

        $summary = $route['summary'] ?? [];
        $payload = [
            'provider' => 'tomtom',
            'mode' => 'online',
            'distanceMeters' => (float) ($summary['lengthInMeters'] ?? 0.0),
            'durationSeconds' => (float) ($summary['travelTimeInSeconds'] ?? 0.0),
            'geometry' => $points,
            'raw' => $json,
        ];

        $this->dispatchLaravelEvent('Native\\Mobile\\Events\\Location\\RouteUpdated', $payload);

        return ['ok' => true, 'data' => $payload, 'error' => null];
    }

    protected function googleSnap(array $points, array $options): array
    {
        $normalized = $this->normalizePoints($points);
        $path = implode('|', array_map(fn ($point) => $point['lat'].','.$point['lon'], $normalized));

        $response = Http::timeout(20)->get('https://roads.googleapis.com/v1/snapToRoads', [
            'path' => $path,
            'interpolate' => filter_var($options['interpolate'] ?? true, FILTER_VALIDATE_BOOL) ? 'true' : 'false',
            'key' => $this->providerApiKey('google', $options),
        ]);

        if (! $response->successful()) {
            return $this->providerError('GOOGLE_SNAP_FAILED', 'Google snapToRoads request failed', 'google', $response->json());
        }

        $json = $response->json();
        $snapped = array_values(array_filter(array_map(function ($item) {
            if (! isset($item['location']['latitude'], $item['location']['longitude'])) {
                return null;
            }

            return [
                'lat' => (float) $item['location']['latitude'],
                'lon' => (float) $item['location']['longitude'],
                'placeId' => (string) ($item['placeId'] ?? ''),
            ];
        }, $json['snappedPoints'] ?? [])));

        $payload = [
            'provider' => 'google',
            'mode' => 'online',
            'snappedPoints' => $snapped,
            'geometry' => array_map(fn ($point) => ['lat' => $point['lat'], 'lon' => $point['lon']], $snapped),
            'raw' => $json,
        ];

        $this->dispatchLaravelEvent('Native\\Mobile\\Events\\Location\\RoadSnapped', $payload);

        return ['ok' => true, 'data' => $payload, 'error' => null];
    }

    protected function mapboxSnap(array $points, array $options): array
    {
        $normalized = $this->normalizePoints($points);
        $coordinates = implode(';', array_map(fn ($point) => $point['lon'].','.$point['lat'], $normalized));
        $profile = (string) ($options['profile'] ?? 'mapbox/driving');

        $response = Http::timeout(20)->get("https://api.mapbox.com/matching/v5/{$profile}/{$coordinates}.json", [
            'access_token' => $this->providerApiKey('mapbox', $options),
            'geometries' => 'geojson',
            'overview' => 'full',
            'annotations' => (string) ($options['annotations'] ?? 'maxspeed'),
            'steps' => filter_var($options['steps'] ?? false, FILTER_VALIDATE_BOOL),
        ]);

        if (! $response->successful()) {
            return $this->providerError('MAPBOX_SNAP_FAILED', 'Mapbox map matching request failed', 'mapbox', $response->json());
        }

        $json = $response->json();
        $match = $json['matchings'][0] ?? [];
        $tracepoints = $json['tracepoints'] ?? [];

        $geometry = array_values(array_filter(array_map(function ($coord) {
            if (! is_array($coord) || count($coord) < 2) {
                return null;
            }

            return ['lat' => (float) $coord[1], 'lon' => (float) $coord[0]];
        }, $match['geometry']['coordinates'] ?? [])));

        $snappedPoints = array_values(array_filter(array_map(function ($tracepoint) {
            if (! is_array($tracepoint) || ! isset($tracepoint['location'][0], $tracepoint['location'][1])) {
                return null;
            }

            return [
                'lat' => (float) $tracepoint['location'][1],
                'lon' => (float) $tracepoint['location'][0],
                'name' => (string) ($tracepoint['name'] ?? ''),
            ];
        }, $tracepoints)));

        $payload = [
            'provider' => 'mapbox',
            'mode' => 'online',
            'snappedPoints' => $snappedPoints,
            'geometry' => $geometry,
            'raw' => $json,
        ];

        $this->dispatchLaravelEvent('Native\\Mobile\\Events\\Location\\RoadSnapped', $payload);

        return ['ok' => true, 'data' => $payload, 'error' => null];
    }

    protected function hereSnap(array $points, array $options): array
    {
        if (count($points) < 2) {
            return $this->providerError('INVALID_POINTS', 'HERE snap requires at least 2 points', 'here');
        }

        $origin = $points[0];
        $destination = $points[count($points) - 1];
        $waypoints = array_slice($points, 1, -1);

        return $this->hereRoute($origin, $destination, $waypoints, $options);
    }

    protected function tomtomSnap(array $points, array $options): array
    {
        $normalized = $this->normalizePoints($points);

        $response = Http::timeout(20)->get('https://api.tomtom.com/snapToRoads/1', [
            'key' => $this->providerApiKey('tomtom', $options),
            'points' => implode(';', array_map(fn ($point) => $point['lon'].','.$point['lat'], $normalized)),
            'fields' => '{projectedPoints{type,geometry{type,coordinates},properties{routeIndex,snapResult}},route{type,geometry{type,coordinates},properties{id,speedLimits{value,unit,type}}}}',
            'vehicleType' => (string) ($options['vehicle_type'] ?? 'PassengerCar'),
            'measurementSystem' => (string) ($options['measurement_system'] ?? 'auto'),
        ]);

        if (! $response->successful()) {
            return $this->providerError('TOMTOM_SNAP_FAILED', 'TomTom snap-to-roads request failed', 'tomtom', $response->json());
        }

        $json = $response->json();
        $snappedPoints = array_values(array_filter(array_map(function ($point) {
            if (! isset($point['geometry']['coordinates'][0], $point['geometry']['coordinates'][1])) {
                return null;
            }

            return [
                'lat' => (float) $point['geometry']['coordinates'][1],
                'lon' => (float) $point['geometry']['coordinates'][0],
                'snapResult' => (string) ($point['properties']['snapResult'] ?? ''),
            ];
        }, $json['projectedPoints'] ?? [])));

        $geometry = [];
        foreach (($json['route'] ?? []) as $element) {
            foreach (($element['geometry']['coordinates'] ?? []) as $coord) {
                if (is_array($coord) && count($coord) >= 2) {
                    $geometry[] = ['lat' => (float) $coord[1], 'lon' => (float) $coord[0]];
                }
            }
        }

        $payload = [
            'provider' => 'tomtom',
            'mode' => 'online',
            'snappedPoints' => $snappedPoints,
            'geometry' => $geometry,
            'raw' => $json,
        ];

        $this->dispatchLaravelEvent('Native\\Mobile\\Events\\Location\\RoadSnapped', $payload);

        return ['ok' => true, 'data' => $payload, 'error' => null];
    }

    protected function googleSpeedLimit(array $points, array $options): array
    {
        $normalized = $this->normalizePoints($points);
        $path = implode('|', array_map(fn ($point) => $point['lat'].','.$point['lon'], array_slice($normalized, 0, 100)));

        $response = Http::timeout(20)->get('https://roads.googleapis.com/v1/speedLimits', [
            'path' => $path,
            'units' => strtoupper((string) ($options['units'] ?? $this->envConfiguration()['speed_limit_unit'])),
            'key' => $this->providerApiKey('google', $options),
        ]);

        if (! $response->successful()) {
            return $this->providerError('GOOGLE_SPEED_LIMIT_FAILED', 'Google speed limit request failed', 'google', $response->json());
        }

        $json = $response->json();
        $entry = $json['speedLimits'][0] ?? null;

        return [
            'ok' => true,
            'data' => [
                'provider' => 'google',
                'speedLimit' => is_array($entry) ? (float) ($entry['speedLimit'] ?? 0.0) : null,
                'unit' => is_array($entry) ? (string) ($entry['units'] ?? 'KPH') : 'KPH',
                'source' => 'roads.speedLimits',
                'raw' => $json,
            ],
            'error' => null,
        ];
    }

    protected function mapboxSpeedLimit(array $points, array $options): array
    {
        $snap = $this->mapboxSnap($points, array_merge($options, ['annotations' => 'maxspeed']));

        if (! $snap['ok']) {
            return $snap;
        }

        $raw = $snap['data']['raw'] ?? [];
        $tracepoint = $raw['tracepoints'][0]['maxspeed'] ?? null;
        $legMax = $raw['matchings'][0]['legs'][0]['annotation']['maxspeed'][0] ?? null;
        $entry = is_array($tracepoint) ? $tracepoint : (is_array($legMax) ? $legMax : null);

        return [
            'ok' => true,
            'data' => [
                'provider' => 'mapbox',
                'speedLimit' => isset($entry['speed']) ? (float) $entry['speed'] : null,
                'unit' => (string) ($entry['unit'] ?? 'km/h'),
                'source' => 'mapbox.maxspeed',
                'raw' => $raw,
            ],
            'error' => null,
        ];
    }

    protected function hereSpeedLimit(array $points, array $options): array
    {
        if (count($points) < 2) {
            $points[] = $points[0];
        }

        $route = $this->hereSnap($points, array_merge($options, ['return' => 'polyline,summary', 'spans' => 'maxSpeed']));

        if (! $route['ok']) {
            return $route;
        }

        $raw = $route['data']['raw'] ?? [];
        $maxSpeed = null;

        $sections = $raw['routes'][0]['sections'] ?? [];
        foreach ($sections as $section) {
            foreach (($section['spans'] ?? []) as $span) {
                if (isset($span['maxSpeed'])) {
                    $maxSpeed = (float) $span['maxSpeed'];
                    break 2;
                }
            }
        }

        return [
            'ok' => true,
            'data' => [
                'provider' => 'here',
                'speedLimit' => $maxSpeed,
                'unit' => 'km/h',
                'source' => 'here.spans.maxSpeed',
                'raw' => $raw,
            ],
            'error' => null,
        ];
    }

    protected function tomtomSpeedLimit(array $points, array $options): array
    {
        $snap = $this->tomtomSnap($points, $options);

        if (! $snap['ok']) {
            return $snap;
        }

        $raw = $snap['data']['raw'] ?? [];
        $limit = null;
        $unit = 'kmph';

        foreach (($raw['route'] ?? []) as $element) {
            $speedLimits = $element['properties']['speedLimits'] ?? null;

            if (is_array($speedLimits) && isset($speedLimits['value'])) {
                $limit = (float) $speedLimits['value'];
                $unit = (string) ($speedLimits['unit'] ?? $unit);
                break;
            }
        }

        return [
            'ok' => true,
            'data' => [
                'provider' => 'tomtom',
                'speedLimit' => $limit,
                'unit' => $unit,
                'source' => 'tomtom.snapToRoads.speedLimits',
                'raw' => $raw,
            ],
            'error' => null,
        ];
    }

    protected function haversineMeters(array $a, array $b): float
    {
        $earthRadius = 6371000.0;
        $dLat = deg2rad($b['lat'] - $a['lat']);
        $dLon = deg2rad($b['lon'] - $a['lon']);

        $lat1 = deg2rad($a['lat']);
        $lat2 = deg2rad($b['lat']);

        $x = sin($dLat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($dLon / 2) ** 2;

        return $earthRadius * (2 * atan2(sqrt($x), sqrt(1 - $x)));
    }

    protected function durationSeconds(string $duration): float
    {
        $trimmed = trim($duration);

        if ($trimmed === '') {
            return 0.0;
        }

        if (str_ends_with($trimmed, 's')) {
            return (float) substr($trimmed, 0, -1);
        }

        return (float) $trimmed;
    }

    protected function decodeGooglePolyline(string $encoded): array
    {
        $points = [];
        $index = 0;
        $lat = 0;
        $lng = 0;
        $length = strlen($encoded);

        while ($index < $length) {
            $result = 1;
            $shift = 0;

            do {
                $b = ord($encoded[$index++]) - 63 - 1;
                $result += $b << $shift;
                $shift += 5;
            } while ($b >= 0x1f && $index < $length);

            $lat += ($result & 1) ? ~($result >> 1) : ($result >> 1);

            $result = 1;
            $shift = 0;

            do {
                $b = ord($encoded[$index++]) - 63 - 1;
                $result += $b << $shift;
                $shift += 5;
            } while ($b >= 0x1f && $index < $length);

            $lng += ($result & 1) ? ~($result >> 1) : ($result >> 1);

            $points[] = [
                'lat' => $lat / 1e5,
                'lon' => $lng / 1e5,
            ];
        }

        return $points;
    }

    protected function dispatchLaravelEvent(string $className, array $payload): void
    {
        if (! class_exists($className) || ! function_exists('event')) {
            return;
        }

        try {
            event(new $className($payload));
        } catch (\Throwable) {
            // no-op
        }
    }

    protected function providerError(string $code, string $message, string $provider, mixed $raw = null): array
    {
        return [
            'ok' => false,
            'data' => [
                'provider' => $provider,
                'raw' => $raw,
            ],
            'error' => [
                'code' => $code,
                'message' => $message,
                'recoverable' => true,
            ],
        ];
    }

    protected function normalizeGeofences(array $geofences): array
    {
        $normalized = [];

        foreach ($geofences as $index => $geofence) {
            if (! is_array($geofence)) {
                continue;
            }

            $id = isset($geofence['id']) ? trim((string) $geofence['id']) : 'zone-'.($index + 1);
            $name = isset($geofence['name']) ? trim((string) $geofence['name']) : $id;
            $lat = isset($geofence['lat']) ? (float) $geofence['lat'] : null;
            $lon = isset($geofence['lon']) ? (float) $geofence['lon'] : null;
            $radius = isset($geofence['radius']) ? (float) $geofence['radius'] : 804.67;

            if ($id === '' || $lat === null || $lon === null) {
                continue;
            }

            $normalized[] = [
                'id' => $id,
                'name' => $name !== '' ? $name : $id,
                'lat' => $lat,
                'lon' => $lon,
                'radius' => max(1.0, $radius),
                'group' => isset($geofence['group']) ? trim((string) $geofence['group']) : null,
                'meta' => isset($geofence['meta']) && is_array($geofence['meta']) ? $geofence['meta'] : null,
            ];
        }

        return $normalized;
    }

    protected function envBool(string $key, bool $default): bool
    {
        $value = env($key);

        if ($value === null || $value === '') {
            return $default;
        }

        if (is_bool($value)) {
            return $value;
        }

        $normalized = strtolower(trim((string) $value));

        return match ($normalized) {
            '1', 'true', 'on', 'yes' => true,
            '0', 'false', 'off', 'no' => false,
            default => $default,
        };
    }

    protected function call(string $method, array $params): array
    {
        if (! is_callable('\\nativephp_call')) {
            return [
                'ok' => false,
                'data' => null,
                'error' => [
                    'code' => 'NATIVEPHP_UNAVAILABLE',
                    'message' => 'nativephp_call is not available in the current runtime',
                    'recoverable' => true,
                ],
            ];
        }

        $encoded = json_encode($params);

        if (! is_string($encoded)) {
            return [
                'ok' => false,
                'data' => null,
                'error' => [
                    'code' => 'INVALID_PAYLOAD',
                    'message' => 'Failed to encode location bridge payload',
                    'recoverable' => true,
                ],
            ];
        }

        $raw = call_user_func('\\nativephp_call', $method, $encoded);

        return $this->normalizeBridgeResult($raw);
    }

    public function normalizeBridgeResult(?string $raw): array
    {
        if (! $raw) {
            return [
                'ok' => false,
                'data' => null,
                'error' => [
                    'code' => 'EXECUTION_FAILED',
                    'message' => 'Bridge call failed',
                    'recoverable' => true,
                ],
            ];
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return [
                'ok' => false,
                'data' => null,
                'error' => [
                    'code' => 'INVALID_BRIDGE_RESPONSE',
                    'message' => 'Bridge response was not valid JSON',
                    'recoverable' => true,
                ],
            ];
        }

        $isError = ($decoded['status'] ?? null) === 'error' || isset($decoded['error']);

        if ($isError) {
            $code = (string) ($decoded['code'] ?? ($decoded['error']['code'] ?? 'EXECUTION_FAILED'));
            $message = (string) ($decoded['message'] ?? ($decoded['error']['message'] ?? 'Bridge call failed'));

            return [
                'ok' => false,
                'data' => null,
                'error' => [
                    'code' => $code,
                    'message' => $message,
                    'recoverable' => true,
                ],
            ];
        }

        return [
            'ok' => true,
            'data' => $decoded['data'] ?? $decoded,
            'error' => null,
        ];
    }
}
