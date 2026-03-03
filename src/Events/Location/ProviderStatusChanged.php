<?php

namespace Native\Mobile\Events\Location;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ProviderStatusChanged
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public string $provider,
        public string $status,
        public bool $locationEnabled
    ) {}
}
