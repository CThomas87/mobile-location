<?php

namespace Native\Mobile\Events\Location;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class RouteUpdated
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public array $payload
    ) {}
}
