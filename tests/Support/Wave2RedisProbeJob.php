<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

final class Wave2RedisProbeJob implements ShouldQueue
{
    use Queueable;
}
