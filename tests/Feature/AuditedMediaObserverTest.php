<?php

use App\Features\Events\Models\Event;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config()->set('audit.console', true);
    config()->set('media-library.disk_name', 'public');
    Storage::fake('public');
});

it('records audit when media is created on an event', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $event = Event::factory()->create();

    $media = $event->addMedia(UploadedFile::fake()->image('poster.jpg', 800, 1000))
        ->toMediaCollection('poster');

    $audit = $event->audits()
        ->where('event', 'media_created')
        ->latest('created_at')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit?->user_id)->toBe((string) $user->getKey())
        ->and($audit?->event)->toBe('media_created')
        ->and($audit?->old_values['poster_media'] ?? null)->toBe([])
        ->and($audit?->new_values['poster_media'][0]['id'] ?? null)->toBe((string) $media->getKey())
        ->and($audit?->new_values['poster_media'][0]['file_name'] ?? null)->toBe($media->file_name);
});

it('records audit when media is deleted from an event', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $event = Event::factory()->create();

    $media = $event->addMedia(UploadedFile::fake()->image('poster.jpg', 800, 1000))
        ->toMediaCollection('poster');

    $mediaId = $media->id;
    $media->delete();

    $audit = $event->audits()
        ->where('event', 'media_deleted')
        ->latest('created_at')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit?->event)->toBe('media_deleted')
        ->and($audit?->old_values['poster_media'][0]['id'] ?? null)->toBe((string) $mediaId)
        ->and($audit?->new_values['poster_media'] ?? null)->toBe([]);
});

it('does not allow in-place changes to a media storage identity', function () {
    $event = Event::factory()->create();
    $media = $event->addMedia(UploadedFile::fake()->image('poster.jpg', 800, 1000))->toMediaCollection('poster');
    $path = $media->getPathRelativeToRoot();

    expect(fn () => $media->update(['collection_name' => 'gallery']))->toThrow(RuntimeException::class)
        ->and($media->fresh()->collection_name)->toBe('poster');
    Storage::disk('public')->assertExists($path);
});

it('records each update of the same media instance independently', function () {
    $event = Event::factory()->create();
    $media = $event->addMedia(UploadedFile::fake()->image('poster.jpg', 800, 1000))->toMediaCollection('poster');
    $original = $media->name;

    $media->getConnection()->transaction(function () use ($media): void {
        $media->update(['name' => 'first']);
        $media->update(['name' => 'second']);
    });

    $audits = $event->audits()->where('event', 'media_updated')->get();
    expect($audits)->toHaveCount(2)
        ->and($audits->contains(fn ($audit) => $audit->old_values['poster_media'][0]['name'] === $original && $audit->new_values['poster_media'][0]['name'] === 'first'))->toBeTrue()
        ->and($audits->contains(fn ($audit) => $audit->old_values['poster_media'][0]['name'] === 'first' && $audit->new_values['poster_media'][0]['name'] === 'second'))->toBeTrue();
});

it('rolls back media audit rows and preserves original files when deletion is rolled back', function () {
    $event = Event::factory()->create();
    $media = $event->addMedia(UploadedFile::fake()->image('poster.jpg', 800, 1000))->toMediaCollection('poster');
    $path = $media->getPathRelativeToRoot();

    expect(function () use ($media): void {
        $media->getConnection()->transaction(function () use ($media): void {
            $media->delete();
            throw new RuntimeException('rollback');
        });
    })->toThrow(RuntimeException::class, 'rollback')
        ->and($event->audits()->where('event', 'media_deleted')->count())->toBe(0);
    Storage::disk('public')->assertExists($path);
});
