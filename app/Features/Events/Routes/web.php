<?php

declare(strict_types=1);

use App\Features\Events\EntryPoints\Http\EventFilterOptionsController;
use App\Features\Events\EntryPoints\Livewire\Pages\Dashboard\Events\Edit;
use App\Features\Events\EntryPoints\Livewire\Pages\Dashboard\Events\Schedule;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->group(function (): void {
    Route::livewire('/dashboard/majlis/{event}/sunting', Edit::class)
        ->name('dashboard.events.edit');
    Route::livewire('/dashboard/majlis/{event}/jadual', Schedule::class)
        ->name('dashboard.events.schedule');
});

Route::middleware(['web', 'throttle:search'])->get('/discovery/event-filter-options', EventFilterOptionsController::class)
    ->name('events.filter-options');
