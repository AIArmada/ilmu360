<?php

declare(strict_types=1);

namespace Tests\Support\Database;

trait SeedsTestBaseline
{
    protected bool $seed = true;

    protected string $seeder = TestBaselineSeeder::class;
}
