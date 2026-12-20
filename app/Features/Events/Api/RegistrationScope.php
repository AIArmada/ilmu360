<?php

namespace App\Features\Events\Api;

enum RegistrationScope: string
{
    case Event = 'event';

    public function label(): string
    {
        return match ($this) {
            self::Event => __('Whole Event'),
        };
    }
}
