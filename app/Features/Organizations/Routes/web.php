<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

Route::middleware(['web'])->group(function (): void {
    Route::livewire('/organisasi-awam/{organization:slug}', 'pages.organizations.show')
        ->name('organizations.show');
});

Route::middleware(['web', 'auth'])->group(function (): void {
    Route::livewire('/organisasi', 'pages.dashboard.organizations.index')
        ->name('dashboard.organizations.index');
    Route::livewire('/organisasi/cipta', 'pages.dashboard.organizations.create-organization')
        ->name('dashboard.organizations.create');
    Route::livewire('/organisasi/{organization}', 'pages.dashboard.organizations.workspace')
        ->name('dashboard.organizations.show');
    Route::livewire('/organisasi/{organization}/majlis/cipta', 'pages.dashboard.organizations.create-event')
        ->name('dashboard.organizations.events.create');
});
