<?php

declare(strict_types=1);

use App\Features\Events\EntryPoints\Http\EventFilterOptionsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'throttle:search'])->get('/discovery/event-filter-options', EventFilterOptionsController::class)
    ->name('events.filter-options');
