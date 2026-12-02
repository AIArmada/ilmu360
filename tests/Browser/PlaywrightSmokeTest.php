<?php

declare(strict_types=1);

test('home page renders in a real browser', function () {
    $this->get('/')->assertOk();

    visit('/')
        ->assertSee('ilmu360');
});

test('public directory navigation retains Livewire after returning to the home page', function () {
    visit('/')
        ->click('header a[href="'.route('institutions.index').'"][wire\\:navigate]')
        ->assertPathIs('/institusi')
        ->click('header a[href="'.route('home').'"][wire\\:navigate]')
        ->assertPathIs('/')
        ->assertSee('ilmu360');
});
