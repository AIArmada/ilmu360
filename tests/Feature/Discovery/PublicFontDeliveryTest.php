<?php

declare(strict_types=1);

use App\Features\Events\Models\Event;

it('serves self-hosted font preloads without Google Fonts stylesheets on public pages', function (): void {
    $this->get('/')
        ->assertSuccessful()
        ->assertSee('/fonts/figtree-latin-normal.woff2', false)
        ->assertSee('/fonts/fraunces-latin-normal.woff2', false)
        ->assertDontSee('fonts.googleapis.com', false)
        ->assertDontSee('fonts.gstatic.com', false);

    foreach ([
        'figtree-latin-normal.woff2',
        'figtree-latin-ext-normal.woff2',
        'figtree-latin-italic.woff2',
        'figtree-latin-ext-italic.woff2',
        'fraunces-latin-normal.woff2',
        'fraunces-latin-ext-normal.woff2',
        'fraunces-latin-italic.woff2',
        'fraunces-latin-ext-italic.woff2',
        'noto-naskh-arabic-arabic-normal.woff2',
        'noto-naskh-arabic-latin-normal.woff2',
    ] as $fontFile) {
        expect(file_exists(public_path('fonts/'.$fontFile)))->toBeTrue($fontFile);
    }
});

it('does not load the Manrope stylesheet on public event pages', function (): void {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);

    $this->get('/majlis/'.$event->slug)
        ->assertSuccessful()
        ->assertDontSee('Manrope', false)
        ->assertDontSee('fonts.googleapis.com', false);
});
