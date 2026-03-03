# Location Plugin for NativePHP Mobile

Foreground-first GPS tracking, geofence evaluation, and provider-backed navigation utilities for NativePHP Mobile apps on Android and iOS.

This plugin gives your app parity bridges for:

- PHP / Laravel facade (`Location`)
- JavaScript bridge (`@nativephp/mobile-location`)

Bridge functions:

- `Navigation.StartSession`
- `Navigation.StopSession`
- `Navigation.GetStatus`
- `Navigation.UpsertGeofences`
- `Navigation.ClearGeofences`
- `Navigation.SetTrackingProfile`

Parity methods:

- `startSession(...)`
- `stopSession(...)`
- `getStatus()`
- `upsertGeofences(...)`
- `clearGeofences(...)`
- `setTrackingProfile(...)`
- `calculateRoute(...)`
- `snapToRoad(...)`
- `getSpeedLimit(...)`
- `processPosition(...)`

## Requirements

- PHP: `^8.2`
- NativePHP Mobile runtime
- Android min SDK: `26`
- iOS min version: `16.0`
- Plugin package: `nativephp/mobile-location`

## Installation

Install with Composer:

```bash
composer require nativephp/mobile-location
```

## Activate in NativePHP Mobile

After install, rebuild/run your native targets so plugin hooks and assets are applied:

```bash
php artisan native:plugin:register nativephp/mobile-location

php artisan native:run android
php artisan native:run ios
```

If you use NativePHP Mobile plugin management, install/enable this plugin there and run the same build/run commands so local native projects pick up changes.

## Permissions

- Android:
    - `android.permission.ACCESS_FINE_LOCATION`
    - `android.permission.ACCESS_COARSE_LOCATION`
- iOS:
    - `NSLocationWhenInUseUsageDescription`

This plugin is foreground-first. It does not enable continuous background location tracking by default.

## Configuration

Add to `.env` (or your deployment secrets):

```dotenv
MOBILE_LOCATION_DEFAULT_PROFILE=balanced
MOBILE_LOCATION_ACTIVE_OS_GEOFENCE_WINDOW_SIZE=20

MOBILE_LOCATION_DEFAULT_PROVIDER=google
MOBILE_LOCATION_SPEED_LIMIT_UNIT=KPH

MOBILE_LOCATION_GOOGLE_API_KEY=
MOBILE_LOCATION_MAPBOX_ACCESS_TOKEN=
MOBILE_LOCATION_HERE_API_KEY=
MOBILE_LOCATION_TOMTOM_API_KEY=

MOBILE_LOCATION_MAPBOX_PROFILE=mapbox/driving-traffic
MOBILE_LOCATION_HERE_TRANSPORT_MODE=car
MOBILE_LOCATION_TOMTOM_TRAVEL_MODE=car

MOBILE_LOCATION_ENABLE_BACKGROUND_WORKERS=false
MOBILE_LOCATION_ENABLE_SCHEDULED_TASKS=false
MOBILE_LOCATION_REFRESH_INTERVAL_MINUTES=30
```

Notes:

- `MOBILE_LOCATION_ACTIVE_OS_GEOFENCE_WINDOW_SIZE` is clamped to `1..20`.
- `MOBILE_LOCATION_SPEED_LIMIT_UNIT` resolves to `KPH` or `MPH`.
- `MOBILE_LOCATION_REFRESH_INTERVAL_MINUTES` has a minimum of `15`.

## API: parameters and return payload

All bridges normalize responses into:

```json
{
    "ok": true,
    "data": {},
    "error": null
}
```

Or on failure:

```json
{
    "ok": false,
    "data": null,
    "error": {
        "code": "SOME_ERROR_CODE",
        "message": "Human-readable message",
        "recoverable": true
    }
}
```

### Native bridge methods

| Method                          | Main input                                                                                            | Return data (high level)                                                                                                                                         |
| ------------------------------- | ----------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `Navigation.StartSession`       | `{ id?, profile?, datasetVersion?, emit_inside_heartbeat?, lat?, lon?, accuracy?, speed?, heading? }` | `{ status: "active", id, profile, datasetVersion, geofenceCount }`                                                                                               |
| `Navigation.StopSession`        | `{ id? }`                                                                                             | `{ status: "stopped", id }`                                                                                                                                      |
| `Navigation.GetStatus`          | none                                                                                                  | Active snapshot (`active`, `id`, `profile`, `datasetVersion`, `geofenceCount`, permission/location/provider state, last coordinates/timestamp, scheduling flags) |
| `Navigation.UpsertGeofences`    | `{ geofences, replace?, datasetVersion?, revision?, active_os_geofence_window_size? }`                | `{ datasetVersion, totalGeofences, revision, activeOsWindowSize }`                                                                                               |
| `Navigation.ClearGeofences`     | `{ ids?, group? }`                                                                                    | `{ totalGeofences }`                                                                                                                                             |
| `Navigation.SetTrackingProfile` | `{ profile }`                                                                                         | `{ profile }`                                                                                                                                                    |

### `Navigation.StartSession`

Main args:

- `id` (string, optional)
- `profile` (`eco|balanced|navigation`, optional)
- `datasetVersion` (string, optional)
- `emit_inside_heartbeat` (bool, optional)
- Optional seed location fields: `lat`, `lon`, `accuracy`, `speed`, `heading`

Failure conditions include:

- `ALREADY_ACTIVE`
- `AUTHORIZATION_PENDING`
- `PERMISSION_DENIED`
- `LOCATION_DISABLED`
- `LOCATION_START_FAILED`

### `Navigation.StopSession`

Behavior:

- Stops native updates and current session
- Clears active id and inside-state cache
- Resets heartbeat flag and last known location snapshot

### `Navigation.GetStatus`

Return data includes:

- `active` (bool)
- `id` (string)
- `profile`
- `datasetVersion`
- `geofenceCount` (int)
- `provider` (`gps`)
- `permission`
- `locationEnabled` (bool)
- `lastLat`, `lastLon`, `lastTimestamp`
- `background_workers_enabled`
- `scheduled_tasks_enabled`
- `refresh_interval_minutes` (int, minimum `15`)

### `Navigation.UpsertGeofences`

`geofences` item contract:

| Key      | Type   | Restrictions                                          |
| -------- | ------ | ----------------------------------------------------- |
| `id`     | string | Required after normalization                          |
| `name`   | string | Optional                                              |
| `lat`    | number | Required                                              |
| `lon`    | number | Required                                              |
| `radius` | number | Meters, default `804.67`, minimum normalized to `1.0` |
| `group`  | string | Optional                                              |
| `meta`   | object | Optional (PHP normalization layer)                    |

Operational notes:

- `replace=true` clears current set before upsert.
- `active_os_geofence_window_size` is clamped to `1..20`.

### `Navigation.ClearGeofences`

Behavior:

- If both `ids` and `group` are omitted, all geofences are cleared.
- If `ids` is provided, matching ids are removed.
- If `group` is provided, matching group rows are removed.

### `Navigation.SetTrackingProfile`

- Input `profile` accepts `eco|balanced|navigation`.
- Invalid values normalize to `balanced`.
- If session is active, native updates restart with profile parameters.

### PHP facade API (`Nativephp\MobileLocation\Facades\Location`)

Session / geofence:

- `startSession(array $options = []): array`
- `stopSession(?string $id = null): array`
- `getStatus(): array`
- `upsertGeofences(array $geofences, array $options = []): array`
- `clearGeofences(?array $ids = null, ?string $group = null): array`
- `setTrackingProfile(string $profile): array`

Navigation utilities:

- `calculateRoute(array $origin, array $destination, array $waypoints = [], array $options = []): array`
- `snapToRoad(array $points, array $options = []): array`
- `getSpeedLimit(array $points, array $options = []): array`
- `processPosition(array $position, array $options = []): array`

Meta/config:

- `envConfiguration(): array`
- `providerConfiguration(): array`

Point format (PHP):

```php
['lat' => 51.5, 'lon' => -0.12]
```

### JavaScript API (`@nativephp/mobile-location`)

Exports include:

- Session/native wrappers: `startSession`, `stopSession`, `getStatus`, `upsertGeofences`, `clearGeofences`, `setTrackingProfile`
- Navigation helpers: `calculateRoute`, `snapToRoad`, `getSpeedLimit`, `processPosition`
- Map/render helpers: `createMapConfig`, `createRouteOverlay`
- Motion helper: `estimateMotion`
- Utility: `normalizeBridgeResult`

Point format (JS):

```js
{ lat: 51.5, lon: -0.12 }
```

### Utility contract details

#### `calculateRoute(origin, destination, waypoints?, options?)`

Required input:

- Valid `origin` and `destination` points

Options:

- Common: `mode`, `provider`, `api_key` (PHP) / `apiKey` (JS)
- Offline: `assumed_speed_kph` / `assumedSpeedKph` (default ~45)
- Provider-specific travel/routing options are supported per backend

Returns include:

- `distance_meters`
- `duration_seconds`
- `geometry` (polyline/line coordinates)
- `steps` (when provider supplies them)
- `provider`, `mode`

#### `snapToRoad(points, options?)`

Required input:

- `points` array with valid lat/lon points

Returns include:

- `snapped_points`
- `provider`, `mode`

#### `getSpeedLimit(points, options?)`

Required input:

- At least one valid point

Options include:

- `fallback_speed_limit` / `fallbackSpeedLimit`

Returns include:

- `speed_limit`
- `unit` (`KPH|MPH`)
- `provider`, `mode`, `source`

#### `processPosition(position, options?)`

Required position fields:

- `lat`, `lon`

Optional position fields:

- `speed` (m/s)
- `heading`
- `accuracy`
- `timestamp`

Options include:

- `previous_position` / `previousPosition`
- `overspeed_threshold_kph` / `overspeedThresholdKph`
- `fallback_speed_limit` / `fallbackSpeedLimit`

Returns include:

- `speedMps`, `speedKph`, `speedSource`
- `directionDegrees`, `direction`
- `speedLimit`, `speedLimitUnit`
- `isOverSpeedThreshold`
- `distanceFromPreviousMeters`, `secondsFromPrevious`

### Naming conventions

- PHP options use snake_case (for example `api_key`, `travel_mode`, `fallback_speed_limit`).
- JavaScript options use camelCase (for example `apiKey`, `travelMode`, `fallbackSpeedLimit`).

## Events and payloads

Native events emitted by the plugin include:

- `Native\Mobile\Events\LocationUpdated`
- `Native\Mobile\Events\GeofenceEntered`
- `Native\Mobile\Events\GeofenceInside`
- `Native\Mobile\Events\GeofenceExited`
- `Native\Mobile\Events\ProviderStatusChanged`

Geofence event payloads include parity fields:

- `id`, `name`, `group`
- `lat`, `lon`, `radius`
- `distanceMeters`
- `isInside`, `wasInside`
- `timestamp`

JavaScript navigation utilities may also emit app-level events:

- `Native\Mobile\Events\RouteUpdated`
- `Native\Mobile\Events\RoadSnapped`
- `Native\Mobile\Events\SpeedLimitObserved`
- `Native\Mobile\Events\SpeedLimitExceeded`

## Restrictions and behavior notes

- Foreground-first tracking model.
- Offline mode uses fallback calculations:
    - Route: haversine segments + assumed speed
    - Snap: pass-through points
    - Speed limit: fallback only
- Provider online calls require API credentials.
- Provider HTTP timeout is `20s` in PHP calls.
- Geofence active OS window is clamped to `1..20`.
- `refresh_interval_minutes` minimum is `15`.

## Usage examples

### Laravel / PHP facade

```php
use Nativephp\MobileLocation\Facades\Location;

$session = Location::startSession([
    'profile' => 'navigation',
    'emit_inside_heartbeat' => true,
]);

Location::upsertGeofences([
    [
        'id' => 'cardiff_centre',
        'name' => 'Cardiff Centre',
        'lat' => 51.4816,
        'lon' => -3.1791,
        'radius' => 150,
        'group' => 'uk-demo',
    ],
], ['replace' => true]);

$route = Location::calculateRoute(
    ['lat' => 51.4816, 'lon' => -3.1791],
    ['lat' => 51.5842, 'lon' => -2.9977],
    [],
    ['provider' => 'google', 'mode' => 'online', 'api_key' => env('MOBILE_LOCATION_GOOGLE_API_KEY')]
);

$processed = Location::processPosition([
    'lat' => 51.501,
    'lon' => -3.16,
    'speed' => 12.4,
    'heading' => 92,
    'timestamp' => now()->timestamp * 1000,
], [
    'overspeed_threshold_kph' => 50,
    'fallback_speed_limit' => 30,
]);

$status = Location::getStatus();
Location::stopSession($session['data']['id'] ?? null);
```

### Vue / JavaScript

```js
import {
    startSession,
    upsertGeofences,
    calculateRoute,
    processPosition,
    getStatus,
    stopSession,
} from '@nativephp/mobile-location';

const session = await startSession({
    profile: 'navigation',
    emit_inside_heartbeat: true,
});

await upsertGeofences(
    [
        {
            id: 'london_bridge',
            name: 'London Bridge',
            lat: 51.5079,
            lon: -0.0877,
            radius: 120,
            group: 'uk-demo',
        },
    ],
    { replace: true },
);

const route = await calculateRoute(
    { lat: 51.5074, lon: -0.1278 },
    { lat: 51.4816, lon: -3.1791 },
    [],
    { provider: 'mapbox', mode: 'online', apiKey: '...' },
);

const normalized = await processPosition(
    {
        lat: 51.5074,
        lon: -0.1278,
        speed: 10.1,
        heading: 146,
        timestamp: Date.now(),
    },
    {
        previousPosition: {
            lat: 51.5073,
            lon: -0.1279,
            timestamp: Date.now() - 3000,
        },
        overspeedThresholdKph: 50,
        fallbackSpeedLimit: 30,
    },
);

const status = await getStatus();
await stopSession(session?.data?.id);
```

## Background workers and scheduled tasks

The plugin exposes scheduling controls:

- `background_workers_enabled`
- `scheduled_tasks_enabled`
- `refresh_interval_minutes`

Cross-platform behavior:

- Android scheduling can be affected by OS battery/doze/process constraints.
- iOS does not provide equivalent unrestricted periodic worker behavior for this plugin.
- Enablement of these flags does not guarantee identical runtime behavior across platforms.

Recommended production default:

- Keep both scheduling flags disabled unless you have a measured operational need.

## Production checklist

- Validate location permissions and denial/recovery UX on both platforms.
- Confirm provider API keys exist for all enabled providers.
- Verify geofence enter/inside/exit payload handling in release builds.
- Confirm `processPosition(...)` overspeed and direction behavior with real movement traces.
- Re-run native build commands after plugin updates or native configuration changes.

## Support

If you find a bug, open an issue in the repository with reproduction steps and platform details.

Pull requests for fixes and improvements are welcome.

## License

MIT
