<?php

declare(strict_types=1);

use App\Features\Identity\EntryPoints\Filament\Resources\Authz\UserResource;
use App\Models\User;
use App\Platform\Api\Resources\ResourceReadSupport;
use Illuminate\Support\Facades\DB;

it('derives generic titles without querying database schema for each record', function (): void {
    $records = User::factory()->count(10)->create();

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        expect($records->map(ResourceReadSupport::genericRecordTitle(...))->all())->toBe($records->pluck('name')->all())
            ->and(DB::getQueryLog())->toBeEmpty();
    } finally {
        DB::disableQueryLog();
    }
});

it('uses a unique key to break default ordering ties', function (): void {
    $records = User::factory()->count(3)->create(['name' => 'Same name', 'created_at' => now()]);
    $ids = $records->modelKeys();
    sort($ids);

    foreach ([true, false] as $generic) {
        $query = User::query()->whereKey($ids);

        if ($generic) {
            ResourceReadSupport::applyDefaultOrderingForModel($query, $query->getModel());
        } else {
            ResourceReadSupport::applyDefaultOrdering($query, UserResource::class);
        }

        expect($query->pluck('id')->all())->toBe($ids);
    }
});
