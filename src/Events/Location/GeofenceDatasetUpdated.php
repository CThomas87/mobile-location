<?php

namespace Native\Mobile\Events\Location;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class GeofenceDatasetUpdated
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public string $datasetVersion,
        public int $totalGeofences,
        public int $activeOsWindowSize,
        public ?int $revision = null
    ) {}
}
