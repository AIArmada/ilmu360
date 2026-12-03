<?php

declare(strict_types=1);

namespace App\Host\Typesense;

use App\Shared\Contracts\SearchHealthProbe;
use Typesense\Client;

final readonly class TypesenseHealthProbe implements SearchHealthProbe
{
    public function isHealthy(array $settings): bool
    {
        $client = new Client(array_replace($settings, [
            'num_retries' => 0,
            'connection_timeout_seconds' => 1,
        ]));
        $client->health->retrieve();

        return true;
    }
}
