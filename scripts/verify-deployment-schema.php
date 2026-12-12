<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Schema;

$root = dirname(__DIR__);

require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$table = config('inventory.database.tables.capacity_holds', 'inventory_capacity_holds');

if (! Schema::hasTable($table) && ($argv[1] ?? null) === '--before-migrate') {
    exit(0);
}

if (! Schema::hasColumn($table, 'status')) {
    fwrite(STDERR, "Canonical inventory capacity schema is required: {$table}.status is missing.\n");
    exit(1);
}

printf("Verified canonical inventory capacity schema: %s.status\n", $table);
