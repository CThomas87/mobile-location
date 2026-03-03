<?php

namespace Nativephp\MobileLocation;

class Location
{
    public function __construct(
        protected LocationManager $manager
    ) {}

    public function startSession(array $options = []): array
    {
        return $this->manager->startSession($options);
    }

    public function stopSession(?string $id = null): array
    {
        return $this->manager->stopSession($id);
    }

    public function getStatus(): array
    {
        return $this->manager->getStatus();
    }

    public function status(): array
    {
        return $this->getStatus();
    }

    public function upsertGeofences(array $geofences, array $options = []): array
    {
        return $this->manager->upsertGeofences($geofences, $options);
    }

    public function clearGeofences(?array $ids = null, ?string $group = null): array
    {
        return $this->manager->clearGeofences($ids, $group);
    }

    public function setTrackingProfile(string $profile): array
    {
        return $this->manager->setTrackingProfile($profile);
    }

    public function envConfiguration(): array
    {
        return $this->manager->envConfiguration();
    }

    public function providerConfiguration(): array
    {
        return $this->manager->providerConfiguration();
    }

    public function calculateRoute(array $origin, array $destination, array $waypoints = [], array $options = []): array
    {
        return $this->manager->calculateRoute($origin, $destination, $waypoints, $options);
    }

    public function snapToRoad(array $points, array $options = []): array
    {
        return $this->manager->snapToRoad($points, $options);
    }

    public function getSpeedLimit(array $points, array $options = []): array
    {
        return $this->manager->getSpeedLimit($points, $options);
    }

    public function processPosition(array $position, array $options = []): array
    {
        return $this->manager->processPosition($position, $options);
    }
}
