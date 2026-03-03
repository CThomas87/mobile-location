<?php

namespace Native\Mobile\Events\Location;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PositionUpdated
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public string $id,
        public float $lat,
        public float $lon,
        public float $accuracy,
        public ?float $speed,
        public ?float $heading,
        public int $timestamp,
        public string $profile
    ) {}
}
