<?php

namespace Nativephp\MobileLocation\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static array startSession(array $options = [])
 * @method static array stopSession(?string $id = null)
 * @method static array getStatus()
 * @method static array status()
 * @method static array upsertGeofences(array $geofences, array $options = [])
 * @method static array clearGeofences(?array $ids = null, ?string $group = null)
 * @method static array setTrackingProfile(string $profile)
 * @method static array envConfiguration()
 * @method static array providerConfiguration()
 * @method static array calculateRoute(array $origin, array $destination, array $waypoints = [], array $options = [])
 * @method static array snapToRoad(array $points, array $options = [])
 * @method static array getSpeedLimit(array $points, array $options = [])
 * @method static array processPosition(array $position, array $options = [])
 *
 * @see \Nativephp\MobileLocation\Location
 */
class Location extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Nativephp\MobileLocation\Location::class;
    }
}
