<?php

namespace Native\Mobile\Events\Location;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class GeofenceEntered
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public string $id,
        public string $geofenceId,
        public string $name,
        public int $timestamp
    ) {}
}
