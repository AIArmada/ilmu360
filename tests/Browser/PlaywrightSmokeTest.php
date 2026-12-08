<?php

declare(strict_types=1);

use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;

beforeEach(function (): void {
    TrackedProperty::query()->where('slug', 'ilmu360')->update(['domain' => '127.0.0.1']);
});

test('home page renders in a real browser', function () {
    $this->get('/')->assertOk();

    visit('/')
        ->assertSee('ilmu360');
});

test('public directory navigation retains Livewire after returning to the home page', function () {
    visit('/')
        ->click('header a[href="'.route('institutions.index').'"][wire\\:navigate]:visible')
        ->assertPathIs('/institusi')
        ->click('header a[href="'.route('home').'"][wire\\:navigate]:visible')
        ->assertPathIs('/')
        ->assertSee('ilmu360');
});

test('public navigation loads the workspace filter assets and returns to the lightweight home shell', function () {
    visit('/')
        ->click('header a[href="'.route('events.index').'"][wire\\:navigate]:visible')
        ->assertPathIs('/majlis')
        ->click('button[aria-controls="majlis-filter-panel"]')
        ->assertSee('Cari atau pilih penceramah...')
        ->click('header a[href="'.route('home').'"][wire\\:navigate]:visible')
        ->assertPathIs('/')
        ->assertSee('ilmu360');
});
