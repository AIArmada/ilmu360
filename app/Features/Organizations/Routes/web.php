<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

Route::middleware(['web'])->group(function (): void {
    Route::livewire('/organisasi-awam/{organization:slug}', 'pages.organizations.show')
        ->name('organizations.show');
});
